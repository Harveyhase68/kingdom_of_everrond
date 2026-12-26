<?php

declare(strict_types=1);

namespace Everrond\Domain\Economy;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Manages Pocket Gold vs. Castle Vault deposits & withdrawals.
 *
 * Rules:
 * - Castle Vault requires Vault building level >= 1 and respects level capacity.
 * - Deposit on own territory: 0% fee (into own vault).
 * - Deposit on faction member territory: small fee (5%) into own vault.
 * - Deposit on foreign player territory: 50% fee paid to the foreign player,
 *   STRICTLY from pocket gold (never allowed via vault withdrawal).
 */
final readonly class VaultService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
        private ResourceLedger $ledger,
    ) {}

    public function vaultCapacityScaled(int $vaultLevel): int
    {
        if ($vaultLevel <= 0) {
            return 0;
        }
        $buildings = $this->rules->mapSection('buildings');
        $perLvl = is_numeric($buildings['vault']['vault_capacity_per_level'] ?? null)
            ? (float) $buildings['vault']['vault_capacity_per_level']
            : 1500.0;

        return $this->ledger->toScaled($vaultLevel * $perLvl);
    }

    /**
     * Deposits gold from pocket into the settlement's own vault, applying territorial deposit rules.
     *
     * @return array{deposited: float, fee_paid: float, pocket_remaining: float, vault_balance: float}
     */
    public function depositFromPocket(
        int $userId,
        int $settlementId,
        float $amountGold,
        ?int $locationTileId = null,
    ): array {
        $amountScaled = $this->ledger->toScaled($amountGold);
        if ($amountScaled <= 0) {
            throw new DomainException('Deposit amount must be positive.', 'invalid_amount', 400);
        }

        return $this->db->transaction(function () use ($userId, $settlementId, $amountScaled, $locationTileId): array {
            $settlement = $this->db->fetchOne(
                'SELECT * FROM settlement WHERE setl_id = :sid AND setl_user_id = :uid' . $this->db->forUpdateSuffix(),
                [':sid' => $settlementId, ':uid' => $userId],
            );
            if ($settlement === null) {
                throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
            }

            $vaultRow = $this->db->fetchOne(
                "SELECT sbdg_level FROM settlement_building WHERE sbdg_settlement_id = :sid AND sbdg_building_key = 'vault'",
                [':sid' => $settlementId],
            );
            $vaultLevel = $vaultRow !== null ? (int) $vaultRow['sbdg_level'] : 0;
            if ($vaultLevel < 1) {
                throw new DomainException('Vault must be built to at least level 1 before depositing gold.', 'vault_required', 400);
            }

            $pocket = (int) $settlement['setl_gold_pocket'];
            $vault = (int) $settlement['setl_gold_vault'];
            if ($pocket < $amountScaled) {
                throw new DomainException('Insufficient pocket gold for deposit.', 'insufficient_pocket_gold', 400);
            }

            $vaultCfg = $this->rules->section('vault');
            $ownFee = is_numeric($vaultCfg['own_fee_ratio'] ?? null) ? (float) $vaultCfg['own_fee_ratio'] : 0.0;
            $factionFee = is_numeric($vaultCfg['faction_fee_ratio'] ?? null) ? (float) $vaultCfg['faction_fee_ratio'] : 0.05;
            $foreignFee = is_numeric($vaultCfg['foreign_fee_ratio'] ?? null) ? (float) $vaultCfg['foreign_fee_ratio'] : 0.50;

            $feeRatio = $ownFee;
            $foreignRecipientUserId = null;

            $tileId = $locationTileId ?? (int) $settlement['setl_tile_id'];
            $tile = $this->db->fetchOne('SELECT mpti_owner_user_id FROM map_tile WHERE mpti_id = :tid', [':tid' => $tileId]);
            $tileOwnerId = $tile !== null && $tile['mpti_owner_user_id'] !== null ? (int) $tile['mpti_owner_user_id'] : $userId;

            if ($tileOwnerId !== $userId) {
                if ($this->shareActiveFaction($userId, $tileOwnerId)) {
                    $feeRatio = $factionFee;
                } else {
                    $feeRatio = $foreignFee;
                    $foreignRecipientUserId = $tileOwnerId;
                }
            }

            $feeScaled = (int) round($amountScaled * $feeRatio);
            $netDepositScaled = $amountScaled - $feeScaled;

            $capScaled = $this->vaultCapacityScaled($vaultLevel);
            if (($vault + $netDepositScaled) > $capScaled) {
                throw new DomainException('Castle Vault capacity exceeded. Upgrade Vault first.', 'vault_full', 400);
            }

            $newPocket = $pocket - $amountScaled;
            $newVault = $vault + $netDepositScaled;

            $this->db->execute(
                'UPDATE settlement SET setl_gold_pocket = :p, setl_gold_vault = :v WHERE setl_id = :sid',
                [':p' => $newPocket, ':v' => $newVault, ':sid' => $settlementId],
            );

            // On foreign territory, the 50% fee goes to the foreign player's capital pocket
            if ($foreignRecipientUserId !== null && $feeScaled > 0) {
                $foreignCap = $this->db->fetchOne(
                    'SELECT setl_id FROM settlement WHERE setl_user_id = :uid ORDER BY setl_is_capital DESC, setl_id ASC LIMIT 1',
                    [':uid' => $foreignRecipientUserId],
                );
                if ($foreignCap !== null) {
                    $this->db->execute(
                        'UPDATE settlement SET setl_gold_pocket = setl_gold_pocket + :fee WHERE setl_id = :sid',
                        [':fee' => $feeScaled, ':sid' => (int) $foreignCap['setl_id']],
                    );
                }
            }

            return [
                'deposited' => $this->ledger->fromScaled($netDepositScaled),
                'fee_paid' => $this->ledger->fromScaled($feeScaled),
                'pocket_remaining' => $this->ledger->fromScaled($newPocket),
                'vault_balance' => $this->ledger->fromScaled($newVault),
            ];
        });
    }

    /**
     * Withdraws gold from Castle Vault to Pocket (ONLY permitted when ruler is on own territory
     * to prevent foreign-fee transfer abuse).
     *
     * @return array{withdrawn: float, pocket_balance: float, vault_remaining: float}
     */
    public function withdrawToPocket(int $userId, int $settlementId, float $amountGold, ?int $locationTileId = null): array
    {
        $amountScaled = $this->ledger->toScaled($amountGold);
        if ($amountScaled <= 0) {
            throw new DomainException('Withdrawal amount must be positive.', 'invalid_amount', 400);
        }

        return $this->db->transaction(function () use ($userId, $settlementId, $amountScaled, $locationTileId): array {
            $settlement = $this->db->fetchOne(
                'SELECT * FROM settlement WHERE setl_id = :sid AND setl_user_id = :uid' . $this->db->forUpdateSuffix(),
                [':sid' => $settlementId, ':uid' => $userId],
            );
            if ($settlement === null) {
                throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
            }

            if ($locationTileId !== null) {
                $tile = $this->db->fetchOne('SELECT mpti_owner_user_id FROM map_tile WHERE mpti_id = :tid', [':tid' => $locationTileId]);
                if ($tile === null || (int) $tile['mpti_owner_user_id'] !== $userId) {
                    throw new DomainException('Vault withdrawals are only allowed on your own territory.', 'vault_withdraw_own_territory_only', 403);
                }
            }

            $vault = (int) $settlement['setl_gold_vault'];
            if ($vault < $amountScaled) {
                throw new DomainException('Insufficient vault gold.', 'insufficient_vault_gold', 400);
            }

            $newVault = $vault - $amountScaled;
            $newPocket = (int) $settlement['setl_gold_pocket'] + $amountScaled;

            $this->db->execute(
                'UPDATE settlement SET setl_gold_pocket = :p, setl_gold_vault = :v WHERE setl_id = :sid',
                [':p' => $newPocket, ':v' => $newVault, ':sid' => $settlementId],
            );

            return [
                'withdrawn' => $this->ledger->fromScaled($amountScaled),
                'pocket_balance' => $this->ledger->fromScaled($newPocket),
                'vault_remaining' => $this->ledger->fromScaled($newVault),
            ];
        });
    }

    private function shareActiveFaction(int $userA, int $userB): bool
    {
        $row = $this->db->fetchOne(
            "SELECT a.fcmb_faction_id
             FROM faction_member a
             INNER JOIN faction_member b ON a.fcmb_faction_id = b.fcmb_faction_id
             WHERE a.fcmb_user_id = :ua AND b.fcmb_user_id = :ub
               AND a.fcmb_status = 'active' AND b.fcmb_status = 'active'
             LIMIT 1",
            [':ua' => $userA, ':ub' => $userB],
        );
        return $row !== null;
    }
}
