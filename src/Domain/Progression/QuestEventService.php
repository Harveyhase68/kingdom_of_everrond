<?php

declare(strict_types=1);

namespace Everrond\Domain\Progression;

use Everrond\Database\Connection;
use Everrond\Domain\DomainException;
use Everrond\Domain\Economy\ResourceLedger;

/**
 * Manages GM-configured Events, Achievements, Multi-Step Quests (supporting both date ranges
 * and recurring weekday + time-of-day windows), ruler activities (Legendary Smith, 15m Church),
 * and never-expiring one-time atomic Reward Links ("Already claimed" upon claim).
 */
final readonly class QuestEventService
{
    public function __construct(
        private Connection $db,
        private ResourceLedger $ledger,
    ) {}

    /**
     * Issues a never-expiring one-time reward link and delivers an in-game message containing the claim token.
     *
     * @param array<string, float|int> $reward
     * @return array{claim_id: int, token: string, message_id: int}
     */
    public function issueNeverExpiringRewardLink(
        int $userId,
        string $sourceType,
        string $sourceRef,
        array $reward,
        string $subject,
        string $body,
        ?int $now = null,
    ): array {
        $now ??= time();
        $token = bin2hex(random_bytes(20));

        return $this->db->transaction(function () use ($userId, $sourceType, $sourceRef, $reward, $subject, $body, $token, $now): array {
            $this->db->execute(
                'INSERT INTO reward_claim (rwcl_user_id, rwcl_token, rwcl_source_type, rwcl_source_ref, rwcl_reward_json, rwcl_created_at)
                 VALUES (:uid, :tok, :stype, :sref, :rjson, :now)',
                [
                    ':uid' => $userId,
                    ':tok' => $token,
                    ':stype' => $sourceType,
                    ':sref' => $sourceRef,
                    ':rjson' => json_encode($reward, JSON_THROW_ON_ERROR),
                    ':now' => $now,
                ],
            );
            $claimId = $this->db->lastInsertId();

            $this->db->execute(
                "INSERT INTO player_message (pmsg_sender_user_id, pmsg_recipient_user_id, pmsg_subject, pmsg_body, pmsg_source_lang, pmsg_reward_token, pmsg_created_at)
                 VALUES (NULL, :uid, :subj, :body, 'en', :tok, :now)",
                [
                    ':uid' => $userId,
                    ':subj' => $subject,
                    ':body' => $body,
                    ':tok' => $token,
                    ':now' => $now,
                ],
            );
            $messageId = $this->db->lastInsertId();

            return [
                'claim_id' => $claimId,
                'token' => $token,
                'message_id' => $messageId,
            ];
        });
    }

    /**
     * Atomically claims a never-expiring reward link exactly once and marks its message "Already claimed".
     *
     * @return array{claimed: bool, reward: array<string, float|int>}
     */
    public function claimRewardLink(int $userId, string $token, ?int $now = null): array
    {
        $now ??= time();

        return $this->db->transaction(function () use ($userId, $token, $now): array {
            $claim = $this->db->fetchOne(
                'SELECT * FROM reward_claim WHERE rwcl_token = :tok AND rwcl_user_id = :uid' . $this->db->forUpdateSuffix(),
                [':tok' => $token, ':uid' => $userId],
            );
            if ($claim === null) {
                throw new DomainException('Reward link not found.', 'reward_not_found', 404);
            }
            if ($claim['rwcl_claimed_at'] !== null) {
                throw new DomainException('Reward has already been claimed.', 'reward_already_claimed', 409);
            }

            $stmt = $this->db->execute(
                'UPDATE reward_claim SET rwcl_claimed_at = :now WHERE rwcl_id = :id AND rwcl_claimed_at IS NULL',
                [':now' => $now, ':id' => (int) $claim['rwcl_id']],
            );
            if ($stmt->rowCount() === 0) {
                throw new DomainException('Reward has already been claimed.', 'reward_already_claimed', 409);
            }

            $decoded = json_decode((string) $claim['rwcl_reward_json'], true);
            $reward = is_array($decoded) ? $decoded : [];

            $capital = $this->db->fetchOne(
                'SELECT setl_id FROM settlement WHERE setl_user_id = :uid ORDER BY setl_is_capital DESC, setl_id ASC LIMIT 1',
                [':uid' => $userId],
            );
            if ($capital !== null) {
                $resourceGrants = [];
                foreach ($reward as $key => $val) {
                    if (!is_string($key) || !is_numeric($val)) {
                        continue;
                    }
                    if ($key === 'tick_minutes') {
                        $this->db->execute(
                            'UPDATE user_profile SET uspr_tick_minutes = uspr_tick_minutes + :m WHERE uspr_user_id = :uid',
                            [':m' => (int) $val, ':uid' => $userId],
                        );
                    } else {
                        $resourceGrants[$key] = (float) $val;
                    }
                }
                if ($resourceGrants !== []) {
                    $this->ledger->creditResources((int) $capital['setl_id'], $resourceGrants, true);
                }
            }

            // Update the notification message body portably across MySQL, PostgreSQL, and SQLite
            $msgs = $this->db->fetchAll(
                'SELECT pmsg_id, pmsg_body FROM player_message WHERE pmsg_reward_token = :tok AND pmsg_recipient_user_id = :uid',
                [':tok' => $token, ':uid' => $userId],
            );
            foreach ($msgs as $msg) {
                $updatedBody = (string) $msg['pmsg_body'] . "\n\n[Already claimed]";
                $this->db->execute(
                    'UPDATE player_message SET pmsg_body = :body WHERE pmsg_id = :id',
                    [':body' => $updatedBody, ':id' => (int) $msg['pmsg_id']],
                );
            }

            /** @var array<string, float|int> $typedReward */
            $typedReward = [];
            foreach ($reward as $k => $v) {
                if (is_string($k) && (is_int($v) || is_float($v))) {
                    $typedReward[$k] = $v;
                }
            }

            return ['claimed' => true, 'reward' => $typedReward];
        });
    }

    /**
     * Checks whether a GM Quest is open at $timestamp (supports both date_range and weekday_time windows).
     *
     * @param array<string, mixed> $questDef
     */
    public function isQuestWindowOpen(array $questDef, int $timestamp): bool
    {
        if (((int) ($questDef['qdef_is_active'] ?? 0)) !== 1) {
            return false;
        }

        $type = (string) ($questDef['qdef_schedule_type'] ?? 'date_range');
        if ($type === 'date_range') {
            $start = $questDef['qdef_start_at'] !== null ? (int) $questDef['qdef_start_at'] : 0;
            $end = $questDef['qdef_end_at'] !== null ? (int) $questDef['qdef_end_at'] : PHP_INT_MAX;
            return $timestamp >= $start && $timestamp <= $end;
        }

        if ($type === 'weekday_time') {
            $weekday = gmdate('N', $timestamp); // 1 (Mon) .. 7 (Sun)
            $mask = (string) ($questDef['qdef_weekday_mask'] ?? '1,2,3,4,5,6,7');
            $allowedDays = array_map('trim', explode(',', $mask));
            if (!in_array($weekday, $allowedDays, true)) {
                return false;
            }
            $hm = gmdate('H:i', $timestamp);
            $from = (string) ($questDef['qdef_time_from'] ?? '00:00');
            $to = (string) ($questDef['qdef_time_to'] ?? '23:59');
            return $hm >= $from && $hm <= $to;
        }

        return true;
    }

    /**
     * Starts a ruler activity such as visiting the Church (15 minutes), Legendary Smith (10m), or Diplomacy.
     *
     * @return array{task_id: int, activity: string, started_at: int, complete_at: int}
     */
    public function startRulerActivity(int $userId, string $activity, ?int $now = null): array
    {
        $now ??= time();
        $durations = [
            'visit_church' => 900,          // 15 minutes per church visit
            'visit_legendary_smith' => 600, // 10 minutes journey to Legendary Smith
            'diplomacy_mission' => 1200,    // 20 minutes diplomatic envoy
        ];
        if (!isset($durations[$activity])) {
            throw new DomainException('Unknown ruler activity: ' . $activity, 'unknown_activity', 400);
        }

        return $this->db->transaction(function () use ($userId, $activity, $durations, $now): array {
            $activeTasks = $this->db->fetchAll(
                "SELECT rtask_id, rtask_travel_until FROM ruler_task WHERE rtask_user_id = :uid AND rtask_status = 'active' ORDER BY rtask_travel_until ASC",
                [':uid' => $userId],
            );
            if (count($activeTasks) >= 10) {
                throw new DomainException('Ruler task queue is full (maximum 10 tasks).', 'ruler_queue_full', 400);
            }

            $rulerFreeAt = $now;
            foreach ($activeTasks as $t) {
                $rulerFreeAt = max($rulerFreeAt, (int) $t['rtask_travel_until']);
            }

            $startedAt = $rulerFreeAt;
            $completeAt = $startedAt + $durations[$activity];

            $this->db->execute(
                "INSERT INTO ruler_task (
                    rtask_user_id, rtask_task_type, rtask_target_tile_id, rtask_payload_json,
                    rtask_started_at, rtask_travel_until, rtask_finish_at, rtask_status
                 ) VALUES (:uid, :act, NULL, '{}', :start, :fin1, :fin2, 'active')",
                [':uid' => $userId, ':act' => $activity, ':start' => $startedAt, ':fin1' => $completeAt, ':fin2' => $completeAt],
            );
            $taskId = $this->db->lastInsertId();

            $this->db->execute(
                'UPDATE user_profile SET uspr_ruler_activity = :act, uspr_ruler_activity_until = :until, uspr_updated_at = :now WHERE uspr_user_id = :uid',
                [':act' => $activity, ':until' => $completeAt, ':now' => $now, ':uid' => $userId],
            );

            return ['task_id' => $taskId, 'activity' => $activity, 'started_at' => $startedAt, 'complete_at' => $completeAt];
        });
    }

    /**
     * Evaluates and advances a player's active quest step (e.g. Wall level >= 2 auto-completes if already built,
     * Legendary Smith or 15-min Church completes once activity timer finishes) and issues reward on completion.
     *
     * @return array<string, mixed>
     */
    public function advanceQuest(int $userId, int $questId, ?int $now = null): array
    {
        $now ??= time();

        return $this->db->transaction(function () use ($userId, $questId, $now): array {
            $quest = $this->db->fetchOne('SELECT * FROM quest_definition WHERE qdef_id = :qid', [':qid' => $questId]);
            if ($quest === null) {
                throw new DomainException('Quest not found.', 'quest_not_found', 404);
            }
            if (!$this->isQuestWindowOpen($quest, $now)) {
                throw new DomainException('Quest is outside its active schedule window.', 'quest_window_closed', 400);
            }

            $steps = json_decode((string) $quest['qdef_steps_json'], true);
            if (!is_array($steps) || $steps === []) {
                throw new DomainException('Quest has no valid steps.', 'invalid_quest', 500);
            }

            $prog = $this->db->fetchOne(
                'SELECT * FROM quest_progress WHERE qprg_user_id = :uid AND qprg_quest_id = :qid' . $this->db->forUpdateSuffix(),
                [':uid' => $userId, ':qid' => $questId],
            );
            if ($prog === null) {
                $this->db->execute(
                    "INSERT INTO quest_progress (qprg_user_id, qprg_quest_id, qprg_current_step, qprg_steps_state_json, qprg_status, qprg_started_at)
                     VALUES (:uid, :qid, 0, '[]', 'active', :now)",
                    [':uid' => $userId, ':qid' => $questId, ':now' => $now],
                );
                $progId = $this->db->lastInsertId();
                $stepIdx = 0;
                $completedSteps = [];
            } else {
                if ((string) $prog['qprg_status'] === 'completed') {
                    return ['quest_id' => $questId, 'status' => 'completed', 'current_step' => count($steps)];
                }
                $progId = (int) $prog['qprg_id'];
                $stepIdx = (int) $prog['qprg_current_step'];
                $decodedState = json_decode((string) $prog['qprg_steps_state_json'], true);
                $completedSteps = is_array($decodedState) ? $decodedState : [];
            }

            $currentStep = $steps[$stepIdx] ?? null;
            if (!is_array($currentStep)) {
                throw new DomainException('Invalid quest step index.', 'invalid_quest_step', 500);
            }

            if (!$this->isStepSatisfied($userId, $currentStep, $now)) {
                throw new DomainException('Current quest step requirement is not yet fulfilled.', 'quest_step_incomplete', 400);
            }

            $completedSteps[] = ['step' => $stepIdx, 'completed_at' => $now];
            $nextStep = $stepIdx + 1;
            $finished = $nextStep >= count($steps);

            $this->db->execute(
                'UPDATE quest_progress
                 SET qprg_current_step = :step,
                     qprg_steps_state_json = :state,
                     qprg_status = :status,
                     qprg_completed_at = :cat
                 WHERE qprg_id = :id',
                [
                    ':step' => $nextStep,
                    ':state' => json_encode($completedSteps, JSON_THROW_ON_ERROR),
                    ':status' => $finished ? 'completed' : 'active',
                    ':cat' => $finished ? $now : null,
                    ':id' => $progId,
                ],
            );

            $claimToken = null;
            if ($finished) {
                $rewardDecoded = json_decode((string) $quest['qdef_reward_json'], true);
                $reward = is_array($rewardDecoded) ? $rewardDecoded : [];
                $issued = $this->issueNeverExpiringRewardLink(
                    $userId,
                    'quest',
                    (string) $quest['qdef_code'],
                    $reward,
                    'Quest Completed: ' . (string) $quest['qdef_title_key'],
                    'Congratulations! Click the reward link to claim your quest reward.',
                    $now,
                );
                $claimToken = $issued['token'];
            }

            return [
                'quest_id' => $questId,
                'status' => $finished ? 'completed' : 'active',
                'current_step' => $nextStep,
                'total_steps' => count($steps),
                'reward_token' => $claimToken,
            ];
        });
    }

    /**
     * @param array<string, mixed> $step
     */
    private function isStepSatisfied(int $userId, array $step, int $now): bool
    {
        $type = (string) ($step['type'] ?? '');

        if ($type === 'ruler_activity') {
            $reqAct = (string) ($step['activity'] ?? '');
            $prof = $this->db->fetchOne('SELECT uspr_ruler_activity, uspr_ruler_activity_until FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $userId]);
            return $prof !== null
                && (string) $prof['uspr_ruler_activity'] === $reqAct
                && $prof['uspr_ruler_activity_until'] !== null
                && (int) $prof['uspr_ruler_activity_until'] <= $now;
        }

        if ($type === 'defense_level') {
            $dKey = (string) ($step['defense_key'] ?? 'stone_wall');
            $minLvl = is_int($step['min_level'] ?? null) ? $step['min_level'] : 2;
            $row = $this->db->fetchOne(
                'SELECT MAX(d.sdef_level) AS max_lvl
                 FROM settlement_defense d
                 INNER JOIN map_tile t ON t.mpti_id = d.sdef_tile_id
                 WHERE t.mpti_owner_user_id = :uid AND d.sdef_defense_key = :dk',
                [':uid' => $userId, ':dk' => $dKey],
            );
            return $row !== null && (int) ($row['max_lvl'] ?? 0) >= $minLvl;
        }

        if ($type === 'building_level') {
            $bKey = (string) ($step['building_key'] ?? 'iron_mine');
            $minLvl = is_int($step['min_level'] ?? null) ? $step['min_level'] : 2;
            $row = $this->db->fetchOne(
                'SELECT MAX(b.sbdg_level) AS max_lvl
                 FROM settlement_building b
                 INNER JOIN settlement s ON s.setl_id = b.sbdg_settlement_id
                 WHERE s.setl_user_id = :uid AND b.sbdg_building_key = :bk',
                [':uid' => $userId, ':bk' => $bKey],
            );
            return $row !== null && (int) ($row['max_lvl'] ?? 0) >= $minLvl;
        }

        if ($type === 'complete_quest') {
            return true;
        }

        return false;
    }
}
