<?php

declare(strict_types=1);

namespace Everrond\Domain\Economy;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Deterministic fixed-point BIGINT (scaled by 1000) resource ledger for settlements.
 * Eliminates floating-point drift across multi-year simulations.
 */
final readonly class ResourceLedger
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
    ) {}

    public function scale(): int
    {
        return $this->rules->scaleFactor();
    }

    public function toScaled(float|int $units): int
    {
        return (int) round($units * $this->scale());
    }

    public function fromScaled(int $scaled): float
    {
        return round($scaled / $this->scale(), 3);
    }

    /**
     * Loads all resource stocks and caps for a settlement (keyed by resource key, scaled integers).
     *
     * @return array<string, array{amount: int, cap: int, paused: bool}>
     */
    public function getSettlementStocks(int $settlementId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT sres_resource_key, sres_amount, sres_storage_cap, sres_is_full_paused
             FROM settlement_resource
             WHERE sres_settlement_id = :sid',
            [':sid' => $settlementId],
        );

        $stocks = [];
        foreach ($rows as $row) {
            $key = (string) $row['sres_resource_key'];
            $stocks[$key] = [
                'amount' => (int) $row['sres_amount'],
                'cap' => (int) $row['sres_storage_cap'],
                'paused' => ((int) $row['sres_is_full_paused']) === 1,
            ];
        }

        return $stocks;
    }

    /**
     * Initializes default resource rows for a newly created settlement.
     */
    public function initializeSettlementResources(int $settlementId): void
    {
        $resources = $this->rules->mapSection('resources');
        foreach ($resources as $key => $cfg) {
            $initial = is_numeric($cfg['initial_stock'] ?? null) ? (float) $cfg['initial_stock'] : 0.0;
            $baseCap = is_numeric($cfg['base_storage'] ?? null) ? (float) $cfg['base_storage'] : 1000.0;
            $this->db->execute(
                'INSERT INTO settlement_resource (sres_settlement_id, sres_resource_key, sres_amount, sres_storage_cap, sres_is_full_paused)
                 VALUES (:sid, :res, :amt, :cap, 0)',
                [
                    ':sid' => $settlementId,
                    ':res' => $key,
                    ':amt' => $this->toScaled($initial),
                    ':cap' => $this->toScaled($baseCap),
                ],
            );
        }
    }

    /**
     * Updates storage caps according to current Warehouse level.
     */
    public function refreshStorageCaps(int $settlementId, int $warehouseLevel): void
    {
        $buildings = $this->rules->mapSection('buildings');
        $whCfg = $buildings['warehouse'] ?? [];
        $bonusPerLevel = is_numeric($whCfg['storage_bonus_per_level'] ?? null) ? (float) $whCfg['storage_bonus_per_level'] : 900.0;

        $resources = $this->rules->mapSection('resources');
        foreach ($resources as $key => $cfg) {
            $baseCap = is_numeric($cfg['base_storage'] ?? null) ? (float) $cfg['base_storage'] : 1000.0;
            $scaledCap = $this->toScaled($baseCap + ($warehouseLevel * $bonusPerLevel));
            $this->db->execute(
                'UPDATE settlement_resource
                 SET sres_storage_cap = :cap,
                     sres_is_full_paused = CASE WHEN sres_amount >= :cap2 THEN 1 ELSE 0 END
                 WHERE sres_settlement_id = :sid AND sres_resource_key = :res',
                [':cap' => $scaledCap, ':cap2' => $scaledCap, ':sid' => $settlementId, ':res' => $key],
            );
        }
    }

    /**
     * Checks and deducts a resource + gold cost dictionary (in unscaled game units).
     * Gold is spent from pocket first, then vault if needed when on own settlement.
     *
     * @param array<string, float|int> $costs
     */
    public function deductCosts(int $settlementId, array $costs): void
    {
        $this->db->transaction(function () use ($settlementId, $costs): void {
            $settlement = $this->db->fetchOne(
                'SELECT setl_gold_pocket, setl_gold_vault FROM settlement WHERE setl_id = :sid' . $this->db->forUpdateSuffix(),
                [':sid' => $settlementId],
            );
            if ($settlement === null) {
                throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
            }

            $stocks = $this->getSettlementStocks($settlementId);
            $pocket = (int) $settlement['setl_gold_pocket'];
            $vault = (int) $settlement['setl_gold_vault'];

            foreach ($costs as $res => $qty) {
                $needed = $this->toScaled($qty);
                if ($needed <= 0) {
                    continue;
                }
                if ($res === 'gold') {
                    if (($pocket + $vault) < $needed) {
                        throw new DomainException('Insufficient gold.', 'insufficient_gold', 400);
                    }
                    continue;
                }
                $available = $stocks[$res]['amount'] ?? 0;
                if ($available < $needed) {
                    throw new DomainException('Insufficient resource: ' . $res, 'insufficient_resource', 400);
                }
            }

            foreach ($costs as $res => $qty) {
                $needed = $this->toScaled($qty);
                if ($needed <= 0) {
                    continue;
                }
                if ($res === 'gold') {
                    $fromPocket = min($pocket, $needed);
                    $pocket -= $fromPocket;
                    $fromVault = $needed - $fromPocket;
                    $vault -= $fromVault;
                    $this->db->execute(
                        'UPDATE settlement SET setl_gold_pocket = :p, setl_gold_vault = :v WHERE setl_id = :sid',
                        [':p' => $pocket, ':v' => $vault, ':sid' => $settlementId],
                    );
                    continue;
                }

                $this->db->execute(
                    'UPDATE settlement_resource
                     SET sres_amount = sres_amount - :amt, sres_is_full_paused = 0
                     WHERE sres_settlement_id = :sid AND sres_resource_key = :res',
                    [':amt' => $needed, ':sid' => $settlementId, ':res' => $res],
                );
            }
        });
    }

    /**
     * Credits resources (clamped to storage cap) and gold (into pocket).
     *
     * @param array<string, float|int> $grants
     */
    public function creditResources(int $settlementId, array $grants, bool $ignoreCap = false): void
    {
        $this->db->transaction(function () use ($settlementId, $grants, $ignoreCap): void {
            foreach ($grants as $res => $qty) {
                $add = $this->toScaled($qty);
                if ($add <= 0) {
                    continue;
                }
                if ($res === 'gold') {
                    $this->db->execute(
                        'UPDATE settlement SET setl_gold_pocket = setl_gold_pocket + :add WHERE setl_id = :sid',
                        [':add' => $add, ':sid' => $settlementId],
                    );
                    continue;
                }

                if ($ignoreCap) {
                    $this->db->execute(
                        'UPDATE settlement_resource SET sres_amount = sres_amount + :add WHERE sres_settlement_id = :sid AND sres_resource_key = :res',
                        [':add' => $add, ':sid' => $settlementId, ':res' => $res],
                    );
                } else {
                    $this->db->execute(
                        'UPDATE settlement_resource
                         SET sres_amount = CASE WHEN sres_amount + :add1 >= sres_storage_cap THEN sres_storage_cap ELSE sres_amount + :add2 END,
                             sres_is_full_paused = CASE WHEN sres_amount + :add3 >= sres_storage_cap THEN 1 ELSE 0 END
                         WHERE sres_settlement_id = :sid AND sres_resource_key = :res',
                        [':add1' => $add, ':add2' => $add, ':add3' => $add, ':sid' => $settlementId, ':res' => $res],
                    );
                }
            }
        });
    }
}
