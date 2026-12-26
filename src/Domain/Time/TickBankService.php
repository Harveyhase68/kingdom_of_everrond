<?php

declare(strict_types=1);

namespace Everrond\Domain\Time;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Manages the Time-Jump / Tick-Bank catch-up currency.
 *
 * - New players receive a starter reserve plus a bounded late-starter catch-up allowance.
 * - Players continuously accrue tick minutes passively over real time (~9 hours/day = 22.5 min/hour, capped),
 *   credited lazily on API interaction and login so the tick bank visibly counts up without relogging.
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
        $starter = is_int($cfg['starter_minutes'] ?? null) ? $cfg['starter_minutes'] : 60;
        $worldDays = max(0, (int) floor(($now - $worldEpochAt) / 86400));
        $perDay = is_int($cfg['late_starter_minutes_per_world_day'] ?? null) ? $cfg['late_starter_minutes_per_world_day'] : 240;
        $cap = is_int($cfg['late_starter_max_minutes'] ?? null) ? $cfg['late_starter_max_minutes'] : 10080;

        return min($cap, $starter + ($worldDays * $perDay));
    }

    /**
     * Continuously accrues tick minutes based on real elapsed time since uspr_last_tick_accrual_at.
     * Credits at offline_earn_minutes_per_day (default 540 min / 86400s = 1 tick minute per 160 real seconds).
     */
    public function accrueContinuousTicks(int $userId, int $now): int
    {
        $cfg = $this->tickBankConfig();
        $perDay = is_int($cfg['offline_earn_minutes_per_day'] ?? null) ? $cfg['offline_earn_minutes_per_day'] : 540;
        $maxStored = is_int($cfg['max_stored_minutes'] ?? null) ? $cfg['max_stored_minutes'] : 14400;
        $secondsPerTickMinute = max(1, (int) floor(86400 / max(1, $perDay))); // 160s = 1 tick min

        $profile = $this->db->fetchOne(
            'SELECT uspr_tick_minutes, uspr_last_tick_accrual_at, uspr_updated_at FROM user_profile WHERE uspr_user_id = :uid',
            [':uid' => $userId],
        );
        if ($profile === null) {
            return 0;
        }

        $lastAccrual = (int) $profile['uspr_last_tick_accrual_at'];
        if ($lastAccrual <= 0) {
            $lastAccrual = (int) $profile['uspr_updated_at'];
            if ($lastAccrual <= 0 || $lastAccrual > $now) {
                $this->db->execute(
                    'UPDATE user_profile SET uspr_last_tick_accrual_at = :now WHERE uspr_user_id = :uid',
                    [':now' => $now, ':uid' => $userId],
                );
                return 0;
            }
        }

        $elapsed = $now - $lastAccrual;
        if ($elapsed < $secondsPerTickMinute) {
            return 0;
        }

        $earned = (int) floor($elapsed / $secondsPerTickMinute);
        $consumedSeconds = $earned * $secondsPerTickMinute;
        $newAnchor = $lastAccrual + $consumedSeconds;

        $current = (int) $profile['uspr_tick_minutes'];
        $updated = min($maxStored, $current + $earned);
        $actualAdded = $updated - $current;

        $this->db->execute(
            'UPDATE user_profile
             SET uspr_tick_minutes = :mins, uspr_last_tick_accrual_at = :anchor, uspr_updated_at = :now
             WHERE uspr_user_id = :uid',
            [':mins' => $updated, ':anchor' => $newAnchor, ':now' => $now, ':uid' => $userId],
        );

        return $actualAdded;
    }

    /**
     * Backward-compatible wrapper called on login / absence return.
     */
    public function creditOfflineAbsence(int $userId, int $lastActiveAt, int $now): int
    {
        return $this->accrueContinuousTicks($userId, $now);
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

        $this->accrueContinuousTicks($userId, $now);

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
