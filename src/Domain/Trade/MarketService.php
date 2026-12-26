<?php

declare(strict_types=1);

namespace Everrond\Domain\Trade;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;
use Everrond\Domain\Economy\ResourceLedger;

/**
 * Manages the bounded player market (30-day rolling average ±30%), anti-push gifting
 * (resources only to weaker players, NEVER gold), and Faction "Sparsocken" safety-escrow
 * offers so active players can safely park pocket gold/resources while away.
 */
final readonly class MarketService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
        private ResourceLedger $ledger,
    ) {}

    /**
     * Computes valid [min_price, avg_price, max_price] for a tradable resource over the last 30 days (±30%).
     *
     * @return array{min: float, avg: float, max: float}
     */
    public function priceBounds(string $resourceKey, ?int $now = null): array
    {
        $now ??= time();
        $resDefs = $this->rules->mapSection('resources');
        $def = $resDefs[$resourceKey] ?? null;
        if ($def === null || !((bool) ($def['tradable'] ?? false))) {
            throw new DomainException('Resource is not tradable: ' . $resourceKey, 'resource_not_tradable', 400);
        }

        $basePrice = is_numeric($def['base_price'] ?? null) ? (float) $def['base_price'] : 10.0;
        $marketCfg = $this->rules->section('market');
        $windowDays = is_int($marketCfg['price_window_days'] ?? null) ? $marketCfg['price_window_days'] : 30;
        $devLimit = is_numeric($marketCfg['price_deviation_limit'] ?? null) ? (float) $marketCfg['price_deviation_limit'] : 0.30;

        $cutoff = $now - ($windowDays * 86400);
        $agg = $this->db->fetchOne(
            'SELECT SUM(mkph_unit_price_gold * mkph_quantity) AS weighted_sum, SUM(mkph_quantity) AS total_qty
             FROM market_price_history
             WHERE mkph_resource_key = :res AND mkph_traded_at >= :cutoff',
            [':res' => $resourceKey, ':cutoff' => $cutoff],
        );

        $avg = $basePrice;
        if ($agg !== null && (int) ($agg['total_qty'] ?? 0) > 0) {
            $avg = ((float) $agg['weighted_sum'] / (float) $agg['total_qty']) / $this->ledger->scale();
        }

        return [
            'min' => round(max(0.5, $avg * (1.0 - $devLimit)), 2),
            'avg' => round($avg, 2),
            'max' => round($avg * (1.0 + $devLimit), 2),
        ];
    }

    /**
     * Posts a standard trade offer (strictly within ±30% of 30-day average) or a Faction Sparsocken escrow offer.
     *
     * @return array<string, mixed>
     */
    public function createOffer(
        int $sellerUserId,
        int $settlementId,
        string $resourceKey,
        float $quantity,
        float $unitPriceGold,
        string $offerType = 'trade',
        ?int $now = null,
    ): array {
        $now ??= time();
        if ($quantity <= 0.0) {
            throw new DomainException('Quantity must be positive.', 'invalid_quantity', 400);
        }
        if (!in_array($offerType, ['trade', 'sparsocken'], true)) {
            throw new DomainException('Invalid offer type.', 'invalid_offer_type', 400);
        }

        $bounds = $this->priceBounds($resourceKey, $now);
        if ($unitPriceGold < $bounds['min'] || $unitPriceGold > $bounds['max']) {
            throw new DomainException(
                sprintf('Unit price %.2f out of allowed 30-day market corridor [%.2f .. %.2f].', $unitPriceGold, $bounds['min'], $bounds['max']),
                'price_out_of_bounds',
                400,
            );
        }

        return $this->db->transaction(function () use ($sellerUserId, $settlementId, $resourceKey, $quantity, $unitPriceGold, $offerType, $now): array {
            $factionId = null;
            if ($offerType === 'sparsocken') {
                $fm = $this->db->fetchOne(
                    "SELECT fcmb_faction_id FROM faction_member WHERE fcmb_user_id = :uid AND fcmb_status = 'active' LIMIT 1",
                    [':uid' => $sellerUserId],
                );
                if ($fm === null) {
                    throw new DomainException('Sparsocken savings offers require active faction membership.', 'faction_required', 403);
                }
                $factionId = (int) $fm['fcmb_faction_id'];
            }

            $this->ledger->deductCosts($settlementId, [$resourceKey => $quantity]);

            $qtyScaled = $this->ledger->toScaled($quantity);
            $priceScaled = $this->ledger->toScaled($unitPriceGold);

            $this->db->execute(
                "INSERT INTO market_offer (
                    mkof_seller_user_id, mkof_settlement_id, mkof_faction_id, mkof_offer_type,
                    mkof_resource_key, mkof_quantity, mkof_unit_price_gold, mkof_status, mkof_created_at
                 ) VALUES (
                    :seller, :sid, :fid, :otype,
                    :res, :qty, :price, 'open', :now
                 )",
                [
                    ':seller' => $sellerUserId,
                    ':sid' => $settlementId,
                    ':fid' => $factionId,
                    ':otype' => $offerType,
                    ':res' => $resourceKey,
                    ':qty' => $qtyScaled,
                    ':price' => $priceScaled,
                    ':now' => $now,
                ],
            );

            return [
                'offer_id' => $this->db->lastInsertId(),
                'offer_type' => $offerType,
                'resource_key' => $resourceKey,
                'quantity' => $quantity,
                'unit_price_gold' => $unitPriceGold,
                'faction_id' => $factionId,
            ];
        });
    }

    /**
     * Buys an open standard market offer, applying trade tax sink and recording price history.
     *
     * @return array{offer_id: int, total_gold: float, tax_gold: float}
     */
    public function acceptOffer(int $buyerUserId, int $buyerSettlementId, int $offerId, ?int $now = null): array
    {
        $now ??= time();
        $marketCfg = $this->rules->section('market');
        $taxRatio = is_numeric($marketCfg['trade_tax_ratio'] ?? null) ? (float) $marketCfg['trade_tax_ratio'] : 0.05;

        return $this->db->transaction(function () use ($buyerUserId, $buyerSettlementId, $offerId, $now, $taxRatio): array {
            $offer = $this->db->fetchOne(
                "SELECT * FROM market_offer WHERE mkof_id = :oid AND mkof_status = 'open'" . $this->db->forUpdateSuffix(),
                [':oid' => $offerId],
            );
            if ($offer === null) {
                throw new DomainException('Market offer is no longer open.', 'offer_not_found', 404);
            }
            if ((int) $offer['mkof_seller_user_id'] === $buyerUserId) {
                throw new DomainException('You cannot buy your own offer.', 'self_trade_forbidden', 400);
            }
            if ((string) $offer['mkof_offer_type'] !== 'trade') {
                throw new DomainException('Use the Sparsocken escrow endpoint for faction savings offers.', 'wrong_offer_type', 400);
            }

            $qtyUnits = $this->ledger->fromScaled((int) $offer['mkof_quantity']);
            $unitPrice = $this->ledger->fromScaled((int) $offer['mkof_unit_price_gold']);
            $totalGold = round($qtyUnits * $unitPrice, 2);
            $taxGold = round($totalGold * $taxRatio, 2);
            $sellerProceeds = max(0.0, $totalGold - $taxGold);

            $this->ledger->deductCosts($buyerSettlementId, ['gold' => $totalGold]);
            $this->ledger->creditResources($buyerSettlementId, [(string) $offer['mkof_resource_key'] => $qtyUnits]);
            $this->ledger->creditResources((int) $offer['mkof_settlement_id'], ['gold' => $sellerProceeds]);

            $this->db->execute("UPDATE market_offer SET mkof_status = 'completed' WHERE mkof_id = :oid", [':oid' => $offerId]);
            $this->db->execute(
                'INSERT INTO market_price_history (mkph_resource_key, mkph_unit_price_gold, mkph_quantity, mkph_traded_at)
                 VALUES (:res, :price, :qty, :now)',
                [
                    ':res' => (string) $offer['mkof_resource_key'],
                    ':price' => (int) $offer['mkof_unit_price_gold'],
                    ':qty' => (int) $offer['mkof_quantity'],
                    ':now' => $now,
                ],
            );

            return [
                'offer_id' => $offerId,
                'total_gold' => $totalGold,
                'tax_gold' => $taxGold,
            ];
        });
    }

    /**
     * Parks a faction member's pocket gold into a Faction "Sparsocken" escrow bid to keep it safe during raids.
     * Gold can later be reclaimed cleanly via reclaimSparsockenEscrow().
     *
     * @return array{offer_id: int, parked_gold: float}
     */
    public function parkGoldInSparsocken(int $memberUserId, int $memberSettlementId, int $offerId): array
    {
        return $this->db->transaction(function () use ($memberUserId, $memberSettlementId, $offerId): array {
            $offer = $this->db->fetchOne(
                "SELECT * FROM market_offer WHERE mkof_id = :oid AND mkof_offer_type = 'sparsocken' AND mkof_status = 'open'" . $this->db->forUpdateSuffix(),
                [':oid' => $offerId],
            );
            if ($offer === null) {
                throw new DomainException('Faction Sparsocken offer not available.', 'sparsocken_not_found', 404);
            }

            $isMember = $this->db->fetchOne(
                "SELECT fcmb_id FROM faction_member WHERE fcmb_faction_id = :fid AND fcmb_user_id = :uid AND fcmb_status = 'active'",
                [':fid' => (int) $offer['mkof_faction_id'], ':uid' => $memberUserId],
            );
            if ($isMember === null) {
                throw new DomainException('Only members of the same faction can use this Sparsocken offer.', 'faction_mismatch', 403);
            }

            $qtyUnits = $this->ledger->fromScaled((int) $offer['mkof_quantity']);
            $unitPrice = $this->ledger->fromScaled((int) $offer['mkof_unit_price_gold']);
            $escrowGold = round($qtyUnits * $unitPrice, 2);

            $this->ledger->deductCosts($memberSettlementId, ['gold' => $escrowGold]);

            $this->db->execute(
                "UPDATE market_offer
                 SET mkof_escrow_buyer_user_id = :uid,
                     mkof_escrow_gold = :gold,
                     mkof_status = 'escrowed'
                 WHERE mkof_id = :oid",
                [
                    ':uid' => $memberUserId,
                    ':gold' => $this->ledger->toScaled($escrowGold),
                    ':oid' => $offerId,
                ],
            );

            return ['offer_id' => $offerId, 'parked_gold' => $escrowGold];
        });
    }

    /**
     * Reclaims parked gold from a Faction Sparsocken escrow back to the player's settlement pocket.
     *
     * @return array{offer_id: int, returned_gold: float}
     */
    public function reclaimSparsockenEscrow(int $memberUserId, int $memberSettlementId, int $offerId): array
    {
        return $this->db->transaction(function () use ($memberUserId, $memberSettlementId, $offerId): array {
            $offer = $this->db->fetchOne(
                "SELECT * FROM market_offer WHERE mkof_id = :oid AND mkof_offer_type = 'sparsocken' AND mkof_status = 'escrowed' AND mkof_escrow_buyer_user_id = :uid" . $this->db->forUpdateSuffix(),
                [':oid' => $offerId, ':uid' => $memberUserId],
            );
            if ($offer === null) {
                throw new DomainException('No active Sparsocken escrow found for this user.', 'escrow_not_found', 404);
            }

            $returnedGold = $this->ledger->fromScaled((int) $offer['mkof_escrow_gold']);
            $this->ledger->creditResources($memberSettlementId, ['gold' => $returnedGold]);

            $this->db->execute(
                "UPDATE market_offer
                 SET mkof_escrow_buyer_user_id = NULL,
                     mkof_escrow_gold = 0,
                     mkof_status = 'open'
                 WHERE mkof_id = :oid",
                [':oid' => $offerId],
            );

            return ['offer_id' => $offerId, 'returned_gold' => $returnedGold];
        });
    }

    /**
     * Anti-Push Gifting Rule:
     * - Gold can NEVER be gifted.
     * - Resources may ONLY be gifted to strictly weaker players (lower score).
     */
    public function giftResourcesToWeakerPlayer(
        int $senderUserId,
        int $senderSettlementId,
        int $recipientUserId,
        string $resourceKey,
        float $quantity,
    ): void {
        if ($resourceKey === 'gold') {
            throw new DomainException('Gold can never be gifted directly.', 'gold_gift_forbidden', 403);
        }
        if ($quantity <= 0.0) {
            throw new DomainException('Gift quantity must be positive.', 'invalid_quantity', 400);
        }
        if ($senderUserId === $recipientUserId) {
            throw new DomainException('Cannot gift resources to yourself.', 'self_gift_forbidden', 400);
        }

        $senderProf = $this->db->fetchOne('SELECT uspr_score FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $senderUserId]);
        $recipProf = $this->db->fetchOne('SELECT uspr_score FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $recipientUserId]);
        $senderScore = $senderProf !== null ? (int) $senderProf['uspr_score'] : 0;
        $recipScore = $recipProf !== null ? (int) $recipProf['uspr_score'] : 0;

        if ($recipScore >= $senderScore) {
            throw new DomainException('Anti-push rule: resources may only be gifted to weaker players.', 'anti_push_recipient_too_strong', 403);
        }

        $recipSettlement = $this->db->fetchOne(
            'SELECT setl_id FROM settlement WHERE setl_user_id = :uid ORDER BY setl_is_capital DESC, setl_id ASC LIMIT 1',
            [':uid' => $recipientUserId],
        );
        if ($recipSettlement === null) {
            throw new DomainException('Recipient has no settlement.', 'recipient_settlement_not_found', 404);
        }

        $this->db->transaction(function () use ($senderSettlementId, $recipSettlement, $resourceKey, $quantity): void {
            $this->ledger->deductCosts($senderSettlementId, [$resourceKey => $quantity]);
            $this->ledger->creditResources((int) $recipSettlement['setl_id'], [$resourceKey => $quantity]);
        });
    }
}
