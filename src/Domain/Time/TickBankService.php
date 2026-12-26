<?php

declare(strict_types=1);

namespace Everrond\Domain\Time;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Manages the Time-Jump / Tick-Bank catch-up currency.
 *
 * - Late starters receive a bounded catch-up tick allowance relative to world age
 *   (allows meaningful catch-up on mature servers without instantly jumping into top 100).
 * - Returning players earn offline catch-up minutes (e.g., 9h per 24h absent, capped)
 *   spendable on construction acceleration or production bursts.
 */
final readonly class TickBankService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
    ) {}

    public function calculateInitialLateStarterMinutes(int $worldEpochAt, int $now): int
    {
        $cfg = $this->tickBankConfig();
        $worldDays = max(0, (int) floor(($now - $worldEpochAt) / 86400));
        $perDay = is_int($cfg['late_starter_minutes_per_world_day'] ?? null) ? $cfg['late_starter_minutes_per_world_day'] : 240;
        $cap = is_int($cfg['late_starter_max_minutes'] ?? null) ? $cfg['late_starter_max_minutes'] : 10080;

        return min($cap, $worldDays * $perDay);
    }

    /**
     * Grants offline catch-up minutes when a player returns after absence (>= 2 hours).
     */
    public function creditOfflineAbsence(int $userId, int $lastActiveAt, int $now): int
    {
        $absentSeconds = $now - $lastActiveAt;
        if ($absentSeconds < 7200) {
            return 0;
        }

        $cfg = $this->tickBankConfig();
        $perDay = is_int($cfg['offline_earn_minutes_per_day'] ?? null) ? $cfg['offline_earn_minutes_per_day'] : 540;
        $maxStored = is_int($cfg['max_stored_minutes'] ?? null) ? $cfg['max_stored_minutes'] : 14400;

        $earned = (int) floor(($absentSeconds / 86400.0) * $perDay);
        if ($earned <= 0) {
            return 0;
        }

        $profile = $this->db->fetchOne('SELECT uspr_tick_minutes FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $userId]);
        $current = $profile !== null ? (int) $profile['uspr_tick_minutes'] : 0;
        $updated = min($maxStored, $current + $earned);
        $actualAdded = $updated - $current;

        if ($actualAdded > 0) {
            $this->db->execute(
                'UPDATE user_profile SET uspr_tick_minutes = :mins, uspr_updated_at = :now WHERE uspr_user_id = :uid',
                [':mins' => $updated, ':now' => $now, ':uid' => $userId],
            );
        }

        return $actualAdded;
    }

    /**
     * Atomically consumes tick minutes from a player's bank (incorporating active double-tick GM events).
     *
     * @return int Effective accelerated minutes after active event multiplier
     */
    public function consumeMinutes(int $userId, int $minutesToSpend, int $now): int
    {
        if ($minutesToSpend <= 0) {
            throw new DomainException('Tick minutes to spend must be positive.', 'invalid_tick_minutes', 400);
        }

        return $this->db->transaction(function () use ($userId, $minutesToSpend, $now): int {
            $profile = $this->db->fetchOne(
                'SELECT uspr_tick_minutes FROM user_profile WHERE uspr_user_id = :uid' . $this->db->forUpdateSuffix(),
                [':uid' => $userId],
            );
            $available = $profile !== null ? (int) $profile['uspr_tick_minutes'] : 0;
            if ($available < $minutesToSpend) {
                throw new DomainException('Insufficient tick minutes in bank.', 'insufficient_ticks', 400);
            }

            $this->db->execute(
                'UPDATE user_profile SET uspr_tick_minutes = uspr_tick_minutes - :spend, uspr_updated_at = :now WHERE uspr_user_id = :uid',
                [':spend' => $minutesToSpend, ':now' => $now, ':uid' => $userId],
            );

            $multiplier = $this->activeTickEventMultiplier($now);
            return (int) round($minutesToSpend * $multiplier);
        });
    }

    public function activeTickEventMultiplier(int $now): float
    {
        $events = $this->db->fetchAll(
            "SELECT gmev_config_json FROM game_event
             WHERE gmev_is_active = 1
               AND gmev_event_type = 'tick_multiplier'
               AND gmev_start_at <= :now1
               AND gmev_end_at >= :now2",
            [':now1' => $now, ':now2' => $now],
        );

        $mult = 1.0;
        foreach ($events as $event) {
            $cfg = json_decode((string) $event['gmev_config_json'], true);
            if (is_array($cfg) && is_numeric($cfg['multiplier'] ?? null)) {
                $mult *= max(1.0, (float) $cfg['multiplier']);
            }
        }

        return min(4.0, $mult);
    }

    /**
     * @return array<string, mixed>
     */
    private function tickBankConfig(): array
    {
        $time = $this->rules->section('time');
        return is_array($time['tick_bank'] ?? null) ? $time['tick_bank'] : [];
    }
}
