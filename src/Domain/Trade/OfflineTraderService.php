<?php

declare(strict_types=1);

namespace Everrond\Domain\Trade;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;
use Everrond\Domain\Economy\EconomySimulator;
use Everrond\Domain\Economy\ResourceLedger;
use Everrond\Domain\Time\WorldClock;

/**
 * Handles peaceful daily trader expeditions to players who have been offline >= 7 days.
 *
 * Rules:
 * - Target must have been inactive for >= 7 days.
 * - Active player sends max 1 trader per day to a specific offline player (plus daily sender & target caps).
 * - Collects 5-10% of the offline player's stored resources (NEVER gold, NEVER troops).
 */
final readonly class OfflineTraderService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
        private ResourceLedger $ledger,
        private EconomySimulator $economy,
    ) {}

    /**
     * @return array{target_user_id: int, ratio_percent: float, collected: array<string, float>}
     */
    public function sendTraderToOfflinePlayer(
        int $senderUserId,
        int $senderSettlementId,
        int $targetUserId,
        WorldClock $clock,
        ?int $now = null,
    ): array {
        $now ??= time();
        if ($senderUserId === $targetUserId) {
            throw new DomainException('Cannot send an offline trader to yourself.', 'self_trader_forbidden', 400);
        }

        $marketCfg = $this->rules->section('market');
        $offlineDays = is_int($marketCfg['offline_days_threshold'] ?? null) ? $marketCfg['offline_days_threshold'] : 7;
        $minRatio = is_numeric($marketCfg['offline_trader_min_ratio'] ?? null) ? (float) $marketCfg['offline_trader_min_ratio'] : 0.05;
        $maxRatio = is_numeric($marketCfg['offline_trader_max_ratio'] ?? null) ? (float) $marketCfg['offline_trader_max_ratio'] : 0.10;
        $maxSentDay = is_int($marketCfg['offline_trader_max_sent_per_day'] ?? null) ? $marketCfg['offline_trader_max_sent_per_day'] : 5;
        $maxRecvDay = is_int($marketCfg['offline_trader_max_received_per_day'] ?? null) ? $marketCfg['offline_trader_max_received_per_day'] : 2;
        $dayKey = gmdate('Y-m-d', $now);

        $targetAcc = $this->db->fetchOne('SELECT usac_last_active_at FROM user_account WHERE usac_id = :uid', [':uid' => $targetUserId]);
        if ($targetAcc === null) {
            throw new DomainException('Target player not found.', 'target_not_found', 404);
        }
        if (($now - (int) $targetAcc['usac_last_active_at']) < ($offlineDays * 86400)) {
            throw new DomainException('Target player must be offline for at least 7 days.', 'target_not_offline', 400);
        }

        $targetSettlement = $this->db->fetchOne(
            'SELECT setl_id FROM settlement WHERE setl_user_id = :uid ORDER BY setl_is_capital DESC, setl_id ASC LIMIT 1',
            [':uid' => $targetUserId],
        );
        if ($targetSettlement === null) {
            throw new DomainException('Target player has no settlement.', 'target_settlement_not_found', 404);
        }
        $targetSettlementId = (int) $targetSettlement['setl_id'];

        // Bring target's offline production up to date cleanly before skimming 5-10%
        $this->economy->simulateSettlement($targetSettlementId, $clock, $now);

        return $this->db->transaction(function () use (
            $senderUserId,
            $senderSettlementId,
            $targetUserId,
            $targetSettlementId,
            $dayKey,
            $now,
            $minRatio,
            $maxRatio,
            $maxSentDay,
            $maxRecvDay,
        ): array {
            $already = $this->db->fetchOne(
                'SELECT trvl_id FROM trader_visit_log WHERE trvl_sender_user_id = :s AND trvl_target_user_id = :t AND trvl_day_key = :d',
                [':s' => $senderUserId, ':t' => $targetUserId, ':d' => $dayKey],
            );
            if ($already !== null) {
                throw new DomainException('You already sent a trader to this offline player today.', 'trader_already_sent_today', 429);
            }

            $sentCount = $this->db->fetchOne(
                'SELECT COUNT(*) AS cnt FROM trader_visit_log WHERE trvl_sender_user_id = :s AND trvl_day_key = :d',
                [':s' => $senderUserId, ':d' => $dayKey],
            );
            if ($sentCount !== null && (int) $sentCount['cnt'] >= $maxSentDay) {
                throw new DomainException('Daily offline trader sending limit reached.', 'trader_sender_daily_cap', 429);
            }

            $recvCount = $this->db->fetchOne(
                'SELECT COUNT(*) AS cnt FROM trader_visit_log WHERE trvl_target_user_id = :t AND trvl_day_key = :d',
                [':t' => $targetUserId, ':d' => $dayKey],
            );
            if ($recvCount !== null && (int) $recvCount['cnt'] >= $maxRecvDay) {
                throw new DomainException('This offline player has already been visited by the maximum daily traders.', 'trader_target_daily_cap', 429);
            }

            // Deterministic 5%..10% ratio per (sender, target, day)
            $hash = crc32($senderUserId . ':' . $targetUserId . ':' . $dayKey) & 0x7fffffff;
            $ratio = $minRatio + (($hash % 51) / 50.0) * ($maxRatio - $minRatio);

            $stocks = $this->ledger->getSettlementStocks($targetSettlementId);
            $resDefs = $this->rules->mapSection('resources');
            $collected = [];

            foreach ($stocks as $resKey => $info) {
                if ($resKey === 'water' || !((bool) ($resDefs[$resKey]['tradable'] ?? false))) {
                    continue;
                }
                $amountUnits = $this->ledger->fromScaled($info['amount']);
                $take = round($amountUnits * $ratio, 2);
                if ($take < 0.5) {
                    continue;
                }
                $takeScaled = $this->ledger->toScaled($take);
                $this->db->execute(
                    'UPDATE settlement_resource SET sres_amount = sres_amount - :amt, sres_is_full_paused = 0
                     WHERE sres_settlement_id = :sid AND sres_resource_key = :res',
                    [':amt' => $takeScaled, ':sid' => $targetSettlementId, ':res' => $resKey],
                );
                $collected[$resKey] = $take;
            }

            if ($collected !== []) {
                $this->ledger->creditResources($senderSettlementId, $collected);
            }

            $this->db->execute(
                'INSERT INTO trader_visit_log (trvl_sender_user_id, trvl_target_user_id, trvl_day_key, trvl_loot_json, trvl_visited_at)
                 VALUES (:s, :t, :d, :loot, :ts)',
                [
                    ':s' => $senderUserId,
                    ':t' => $targetUserId,
                    ':d' => $dayKey,
                    ':loot' => json_encode($collected, JSON_THROW_ON_ERROR),
                    ':ts' => $now,
                ],
            );

            return [
                'target_user_id' => $targetUserId,
                'ratio_percent' => round($ratio * 100.0, 2),
                'collected' => $collected,
            ];
        });
    }
}
