<?php

declare(strict_types=1);

namespace Everrond\Domain\Map;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Manages hex territory ownership, timed adjacent outpost expansion (ruler travel + build time),
 * research-gated tile caps, outermost-only outpost conquest, surrounded-capital immunity,
 * cancelable ruler tasks, and enriched map viewport data with tooltip metadata & stealth.
 */
final readonly class TerritoryService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
    ) {}

    /**
     * Maximum number of tiles a player can hold based on their Expansion Charter research level.
     */
    public function maxAllowedTiles(int $userId): int
    {
        $row = $this->db->fetchOne(
            "SELECT rspr_level FROM research_progress WHERE rspr_user_id = :uid AND rspr_tech_key = 'expansion_charter'",
            [':uid' => $userId],
        );
        $level = $row !== null ? max(1, (int) $row['rspr_level']) : 1;

        $resCfg = $this->rules->mapSection('research');
        $exp = $resCfg['expansion_charter'] ?? [];
        $base = is_int($exp['base_tiles_level_1'] ?? null) ? $exp['base_tiles_level_1'] : 2;
        $perLvl = is_int($exp['tiles_per_level'] ?? null) ? $exp['tiles_per_level'] : 1;

        // Capital (1) + expansion allowance
        return 1 + $base + (($level - 1) * $perLvl);
    }

    public function ownedTileCount(int $userId): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS cnt FROM map_tile WHERE mpti_owner_user_id = :uid',
            [':uid' => $userId],
        );
        return $row !== null ? (int) $row['cnt'] : 0;
    }

    /**
     * Computes travel duration (10 min default) and progressive outpost build duration
     * (4 hours for 1st outpost, growing progressively for 2nd, 3rd, ...).
     *
     * @return array{travel_seconds: int, build_seconds: int, total_seconds: int}
     */
    public function expansionDurations(int $userId): array
    {
        $expCfg = $this->rules->section('expansion');
        $travelSec = is_int($expCfg['travel_seconds'] ?? null) ? $expCfg['travel_seconds'] : 600;
        $baseBuildSec = is_int($expCfg['base_build_seconds'] ?? null) ? $expCfg['base_build_seconds'] : 14400;
        $growth = is_numeric($expCfg['build_time_growth'] ?? null) ? (float) $expCfg['build_time_growth'] : 1.65;

        // Existing outposts count (excluding capital) determines progressive build duration
        $existingOutposts = max(0, $this->ownedTileCount($userId) - 1);
        $buildSec = (int) round($baseBuildSec * ($growth ** $existingOutposts));

        return [
            'travel_seconds' => $travelSec,
            'build_seconds' => $buildSec,
            'total_seconds' => $travelSec + $buildSec,
        ];
    }

    private const int MAX_RULER_QUEUE = 10;

    /**
     * Queues a timed adjacent Outpost expansion into the 10-slot sequential Ruler Queue:
     * 1. Ruler travels to the adjacent hex (~10 minutes) sequentially after any earlier Ruler tasks.
     * 2. Once the Ruler arrives (rtask_travel_until), the Ruler is immediately FREE for the next queued task
     *    (e.g., returning to pray in Church or visiting the Legendary Smith).
     * 3. Outpost construction finishes independently after build_seconds (4h for 1st outpost, scaling longer).
     *
     * @return array{task_id: int, tile_id: int, role: string, started_at: int, travel_until: int, finish_at: int, travel_seconds: int, build_seconds: int}
     */
    public function startOutpostExpansion(int $userId, int $tileId, string $role = 'outpost', ?int $now = null): array
    {
        if (!in_array($role, ['outpost', 'city'], true)) {
            throw new DomainException('Invalid tile role requested.', 'invalid_tile_role', 400);
        }

        $now ??= time();
        $this->completeDueRulerTasks($now);

        return $this->db->transaction(function () use ($userId, $tileId, $role, $now): array {
            $activeTasks = $this->db->fetchAll(
                "SELECT rtask_id, rtask_task_type, rtask_travel_until FROM ruler_task WHERE rtask_user_id = :uid AND rtask_status = 'active' ORDER BY rtask_travel_until ASC, rtask_id ASC",
                [':uid' => $userId],
            );
            if (count($activeTasks) >= self::MAX_RULER_QUEUE) {
                throw new DomainException('Ruler task queue is full (maximum 10 tasks).', 'ruler_queue_full', 400);
            }

            $tile = $this->db->fetchOne(
                'SELECT * FROM map_tile WHERE mpti_id = :tid' . $this->db->forUpdateSuffix(),
                [':tid' => $tileId],
            );
            if ($tile === null) {
                throw new DomainException('Tile not found.', 'tile_not_found', 404);
            }
            if ($tile['mpti_owner_user_id'] !== null) {
                throw new DomainException('Tile is already owned.', 'tile_already_owned', 409);
            }
            if (in_array((string) $tile['mpti_terrain'], ['sea', 'border_mountain'], true)) {
                throw new DomainException('This terrain cannot be settled.', 'terrain_impassable', 400);
            }

            // Ensure no other active expansion task already targets this exact tile
            $contested = $this->db->fetchOne(
                "SELECT rtask_id FROM ruler_task WHERE rtask_target_tile_id = :tid AND rtask_task_type = 'expand_outpost' AND rtask_status = 'active' LIMIT 1",
                [':tid' => $tileId],
            );
            if ($contested !== null) {
                throw new DomainException('Another expedition is already establishing an outpost on this tile.', 'tile_expansion_pending', 409);
            }

            $pendingExpansions = 0;
            $rulerFreeAt = $now;
            foreach ($activeTasks as $at) {
                if ((string) $at['rtask_task_type'] === 'expand_outpost') {
                    $pendingExpansions++;
                }
                $rulerFreeAt = max($rulerFreeAt, (int) $at['rtask_travel_until']);
            }

            if (($this->ownedTileCount($userId) + $pendingExpansions) >= $this->maxAllowedTiles($userId)) {
                throw new DomainException('Expansion limit reached. Upgrade Expansion Charter research first.', 'expansion_cap_reached', 400);
            }

            if (!$this->isAdjacentToOwner($userId, (int) $tile['mpti_q'], (int) $tile['mpti_r'])) {
                throw new DomainException('Outposts must be directly connected to your empire.', 'tile_not_adjacent', 400);
            }

            $durations = $this->expansionDurations($userId);
            $startedAt = $rulerFreeAt;
            $travelUntil = $startedAt + $durations['travel_seconds'];
            $finishAt = $travelUntil + $durations['build_seconds'];

            $this->db->execute(
                "INSERT INTO ruler_task (
                    rtask_user_id, rtask_task_type, rtask_target_tile_id, rtask_payload_json,
                    rtask_started_at, rtask_travel_until, rtask_finish_at, rtask_status
                 ) VALUES (
                    :uid, 'expand_outpost', :tid, :payload,
                    :start, :travel, :finish, 'active'
                 )",
                [
                    ':uid' => $userId,
                    ':tid' => $tileId,
                    ':payload' => json_encode([
                        'role' => $role,
                        'q' => (int) $tile['mpti_q'],
                        'r' => (int) $tile['mpti_r'],
                    ], JSON_THROW_ON_ERROR),
                    ':start' => $startedAt,
                    ':travel' => $travelUntil,
                    ':finish' => $finishAt,
                ],
            );
            $taskId = $this->db->lastInsertId();

            $this->db->execute(
                "UPDATE user_profile
                 SET uspr_ruler_activity = 'expand_outpost', uspr_ruler_activity_until = :until, uspr_updated_at = :now
                 WHERE uspr_user_id = :uid",
                [':until' => $travelUntil, ':now' => $now, ':uid' => $userId],
            );

            return [
                'task_id' => $taskId,
                'tile_id' => $tileId,
                'role' => $role,
                'started_at' => $startedAt,
                'travel_until' => $travelUntil,
                'finish_at' => $finishAt,
                'travel_seconds' => $durations['travel_seconds'],
                'build_seconds' => $durations['build_seconds'],
            ];
        });
    }

    /**
     * Completes all due ruler tasks (outpost claims, church visits, legendary smith visits, diplomacy, travel)
     * and updates ruler coordinates when arrival timestamps pass.
     */
    public function completeDueRulerTasks(?int $upTo = null): int
    {
        $now = $upTo ?? time();

        // Update ruler position for tasks where ruler has already arrived (even if outpost is still building!)
        $arrived = $this->db->fetchAll(
            "SELECT rtask_user_id, rtask_target_tile_id FROM ruler_task
             WHERE rtask_status = 'active' AND rtask_target_tile_id IS NOT NULL AND rtask_travel_until <= :ts
             ORDER BY rtask_travel_until ASC",
            [':ts' => $now],
        );
        foreach ($arrived as $arr) {
            $this->db->execute(
                'UPDATE user_profile SET uspr_ruler_tile_id = :tid WHERE uspr_user_id = :uid',
                [':tid' => (int) $arr['rtask_target_tile_id'], ':uid' => (int) $arr['rtask_user_id']],
            );
        }

        $due = $this->db->fetchAll(
            "SELECT * FROM ruler_task WHERE rtask_status = 'active' AND rtask_finish_at <= :ts ORDER BY rtask_finish_at ASC, rtask_id ASC",
            [':ts' => $now],
        );

        $completed = 0;
        foreach ($due as $task) {
            $this->db->transaction(function () use ($task, $now, &$completed): void {
                $taskId = (int) $task['rtask_id'];
                $userId = (int) $task['rtask_user_id'];
                $type = (string) $task['rtask_task_type'];

                $fresh = $this->db->fetchOne(
                    'SELECT rtask_status FROM ruler_task WHERE rtask_id = :id' . $this->db->forUpdateSuffix(),
                    [':id' => $taskId],
                );
                if ($fresh === null || (string) $fresh['rtask_status'] !== 'active') {
                    return;
                }

                if ($type === 'expand_outpost' && $task['rtask_target_tile_id'] !== null) {
                    $tileId = (int) $task['rtask_target_tile_id'];
                    $payload = json_decode((string) $task['rtask_payload_json'], true);
                    $role = is_array($payload) && is_string($payload['role'] ?? null) ? $payload['role'] : 'outpost';

                    $tile = $this->db->fetchOne('SELECT mpti_owner_user_id FROM map_tile WHERE mpti_id = :tid', [':tid' => $tileId]);
                    if ($tile !== null && $tile['mpti_owner_user_id'] === null && $this->ownedTileCount($userId) < $this->maxAllowedTiles($userId)) {
                        $this->db->execute(
                            'UPDATE map_tile SET mpti_owner_user_id = :uid, mpti_tile_role = :role, mpti_claimed_at = :now WHERE mpti_id = :tid',
                            [':uid' => $userId, ':role' => $role, ':now' => (int) $task['rtask_finish_at'], ':tid' => $tileId],
                        );
                    }
                } elseif (in_array($type, ['visit_church', 'visit_legendary_smith', 'diplomacy_mission'], true)) {
                    // Return ruler location to Capital after town/realm activities
                    $cap = $this->db->fetchOne(
                        'SELECT setl_tile_id FROM settlement WHERE setl_user_id = :uid ORDER BY setl_is_capital DESC, setl_id ASC LIMIT 1',
                        [':uid' => $userId],
                    );
                    if ($cap !== null) {
                        $this->db->execute(
                            'UPDATE user_profile SET uspr_ruler_tile_id = :tid WHERE uspr_user_id = :uid',
                            [':tid' => (int) $cap['setl_tile_id'], ':uid' => $userId],
                        );
                    }
                }

                $this->db->execute("UPDATE ruler_task SET rtask_status = 'completed' WHERE rtask_id = :id", [':id' => $taskId]);
                $this->db->execute('UPDATE user_profile SET uspr_updated_at = :now WHERE uspr_user_id = :uid', [':now' => $now, ':uid' => $userId]);
                $completed++;
            });
        }

        return $completed;
    }

    /**
     * Cancels an active or queued ruler task immediately.
     */
    public function cancelRulerTask(int $userId, int $taskId, ?int $now = null): void
    {
        $now ??= time();
        $this->db->transaction(function () use ($userId, $taskId, $now): void {
            $task = $this->db->fetchOne(
                "SELECT rtask_id FROM ruler_task WHERE rtask_id = :id AND rtask_user_id = :uid AND rtask_status = 'active'" . $this->db->forUpdateSuffix(),
                [':id' => $taskId, ':uid' => $userId],
            );
            if ($task === null) {
                throw new DomainException('Active ruler task not found.', 'ruler_task_not_found', 404);
            }

            $this->db->execute("UPDATE ruler_task SET rtask_status = 'cancelled' WHERE rtask_id = :id", [':id' => $taskId]);
            $this->db->execute(
                'UPDATE user_profile SET uspr_ruler_activity = NULL, uspr_ruler_activity_until = NULL, uspr_updated_at = :now WHERE uspr_user_id = :uid',
                [':now' => $now, ':uid' => $userId],
            );
        });
    }

    /**
     * Returns active & queued ruler tasks for a player (for the 10-slot Ruler Queue HUD).
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveRulerTasks(int $userId, ?int $now = null): array
    {
        $now ??= time();
        $this->completeDueRulerTasks($now);

        $rows = $this->db->fetchAll(
            "SELECT * FROM ruler_task WHERE rtask_user_id = :uid AND rtask_status = 'active' ORDER BY rtask_started_at ASC, rtask_id ASC",
            [':uid' => $userId],
        );

        $out = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['rtask_payload_json'], true);
            $startedAt = (int) $row['rtask_started_at'];
            $travelUntil = (int) $row['rtask_travel_until'];
            $finishAt = (int) $row['rtask_finish_at'];

            $phase = 'queued';
            if ($now >= $startedAt && $now < $travelUntil) {
                $phase = (string) $row['rtask_task_type'] === 'expand_outpost' ? 'traveling' : 'active';
            } elseif ($now >= $travelUntil && $now < $finishAt) {
                $phase = 'building'; // Ruler already freed for next task; outpost construction finishing!
            }

            $out[] = [
                'id' => (int) $row['rtask_id'],
                'task_type' => (string) $row['rtask_task_type'],
                'target_tile_id' => $row['rtask_target_tile_id'] !== null ? (int) $row['rtask_target_tile_id'] : null,
                'payload' => is_array($payload) ? $payload : [],
                'started_at' => $startedAt,
                'travel_until' => $travelUntil,
                'finish_at' => $finishAt,
                'phase' => $phase,
            ];
        }
        return $out;
    }

    /**
     * Returns the Ruler's live coordinates on the world map (including movement destination if traveling).
     *
     * @return array{tile_id: ?int, q: int, r: int, is_moving: bool, target_q: ?int, target_r: ?int, current_task_type: ?string}
     */
    public function getRulerPosition(int $userId, ?int $now = null): array
    {
        $now ??= time();
        $this->completeDueRulerTasks($now);

        $prof = $this->db->fetchOne(
            'SELECT p.uspr_ruler_tile_id, t.mpti_q, t.mpti_r
             FROM user_profile p
             LEFT JOIN map_tile t ON t.mpti_id = p.uspr_ruler_tile_id
             WHERE p.uspr_user_id = :uid',
            [':uid' => $userId],
        );

        $tileId = $prof !== null && $prof['uspr_ruler_tile_id'] !== null ? (int) $prof['uspr_ruler_tile_id'] : null;
        $q = $prof !== null && $prof['mpti_q'] !== null ? (int) $prof['mpti_q'] : 100;
        $r = $prof !== null && $prof['mpti_r'] !== null ? (int) $prof['mpti_r'] : 100;

        $activeMove = $this->db->fetchOne(
            "SELECT rtask_task_type, rtask_payload_json
             FROM ruler_task
             WHERE rtask_user_id = :uid
               AND rtask_status = 'active'
               AND rtask_started_at <= :n1
               AND rtask_travel_until > :n2
             ORDER BY rtask_started_at ASC
             LIMIT 1",
            [':uid' => $userId, ':n1' => $now, ':n2' => $now],
        );

        $isMoving = false;
        $targetQ = null;
        $targetR = null;
        $taskType = null;

        if ($activeMove !== null) {
            $taskType = (string) $activeMove['rtask_task_type'];
            $payload = json_decode((string) $activeMove['rtask_payload_json'], true);
            if (is_array($payload) && is_int($payload['q'] ?? null) && is_int($payload['r'] ?? null)) {
                $isMoving = true;
                $targetQ = $payload['q'];
                $targetR = $payload['r'];
            }
        }

        return [
            'tile_id' => $tileId,
            'q' => $q,
            'r' => $r,
            'is_moving' => $isMoving,
            'target_q' => $targetQ,
            'target_r' => $targetR,
            'current_task_type' => $taskType,
        ];
    }

    /**
     * Instantly claims an adjacent unoccupied passable hex tile (used by tests & balance simulator).
     *
     * @return array<string, mixed>
     */
    public function claimAdjacentTile(int $userId, int $tileId, string $role = 'outpost', ?int $now = null): array
    {
        if (!in_array($role, ['outpost', 'city'], true)) {
            throw new DomainException('Invalid tile role requested.', 'invalid_tile_role', 400);
        }

        $now ??= time();

        return $this->db->transaction(function () use ($userId, $tileId, $role, $now): array {
            $tile = $this->db->fetchOne(
                'SELECT * FROM map_tile WHERE mpti_id = :tid' . $this->db->forUpdateSuffix(),
                [':tid' => $tileId],
            );
            if ($tile === null) {
                throw new DomainException('Tile not found.', 'tile_not_found', 404);
            }
            if ($tile['mpti_owner_user_id'] !== null) {
                throw new DomainException('Tile is already owned.', 'tile_already_owned', 409);
            }
            if (in_array((string) $tile['mpti_terrain'], ['sea', 'border_mountain'], true)) {
                throw new DomainException('This terrain cannot be settled.', 'terrain_impassable', 400);
            }

            if ($this->ownedTileCount($userId) >= $this->maxAllowedTiles($userId)) {
                throw new DomainException('Expansion limit reached. Upgrade Expansion Charter research first.', 'expansion_cap_reached', 400);
            }

            if (!$this->isAdjacentToOwner($userId, (int) $tile['mpti_q'], (int) $tile['mpti_r'])) {
                throw new DomainException('You may only expand onto tiles adjacent to your territory.', 'tile_not_adjacent', 400);
            }

            $this->db->execute(
                'UPDATE map_tile SET mpti_owner_user_id = :uid, mpti_tile_role = :role, mpti_claimed_at = :now WHERE mpti_id = :tid',
                [':uid' => $userId, ':role' => $role, ':now' => $now, ':tid' => $tileId],
            );

            $tile['mpti_owner_user_id'] = $userId;
            $tile['mpti_tile_role'] = $role;
            $tile['mpti_claimed_at'] = $now;
            return $tile;
        });
    }

    /**
     * Checks whether a tile is adjacent to at least one tile owned by $userId.
     */
    public function isAdjacentToOwner(int $userId, int $q, int $r): bool
    {
        $coord = new HexCoord($q, $r);
        foreach ($coord->neighbors() as $n) {
            $row = $this->db->fetchOne(
                'SELECT mpti_owner_user_id FROM map_tile WHERE mpti_q = :q AND mpti_r = :r',
                [':q' => $n->q, ':r' => $n->r],
            );
            if ($row !== null && (int) $row['mpti_owner_user_id'] === $userId) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks whether a player's Capital is completely surrounded by their own passable tiles.
     * If true, enemies cannot directly attack the Capital until they breach an outer outpost.
     */
    public function isCapitalSurrounded(int $ownerUserId, int $capitalQ, int $capitalR): bool
    {
        $coord = new HexCoord($capitalQ, $capitalR);
        $passableNeighbors = 0;
        foreach ($coord->neighbors() as $n) {
            $row = $this->db->fetchOne(
                'SELECT mpti_terrain, mpti_owner_user_id FROM map_tile WHERE mpti_q = :q AND mpti_r = :r',
                [':q' => $n->q, ':r' => $n->r],
            );
            if ($row === null || in_array((string) $row['mpti_terrain'], ['sea', 'border_mountain'], true)) {
                continue;
            }
            $passableNeighbors++;
            if ((int) $row['mpti_owner_user_id'] !== $ownerUserId) {
                return false;
            }
        }

        return $passableNeighbors > 0;
    }

    /**
     * Enforces the Outermost-Only Outpost Conquest Rule:
     * An enemy cannot conquer an inner outpost sandwiched between other owned tiles of the defender.
     */
    public function isOutermostOutpost(int $tileId): bool
    {
        $tile = $this->db->fetchOne('SELECT * FROM map_tile WHERE mpti_id = :tid', [':tid' => $tileId]);
        if ($tile === null || (string) $tile['mpti_tile_role'] !== 'outpost' || $tile['mpti_owner_user_id'] === null) {
            return false;
        }

        $ownerId = (int) $tile['mpti_owner_user_id'];
        $coord = new HexCoord((int) $tile['mpti_q'], (int) $tile['mpti_r']);
        $neighbors = $coord->neighbors();

        $ownedMask = [];
        $hasExposedSide = false;

        foreach ($neighbors as $idx => $n) {
            $row = $this->db->fetchOne(
                'SELECT mpti_terrain, mpti_owner_user_id FROM map_tile WHERE mpti_q = :q AND mpti_r = :r',
                [':q' => $n->q, ':r' => $n->r],
            );
            $isOwnedByDefender = $row !== null && (int) $row['mpti_owner_user_id'] === $ownerId;
            $ownedMask[$idx] = $isOwnedByDefender;

            $isPassable = $row !== null && !in_array((string) $row['mpti_terrain'], ['sea', 'border_mountain'], true);
            if ($isPassable && !$isOwnedByDefender) {
                $hasExposedSide = true;
            }
        }

        if (!$hasExposedSide) {
            return false;
        }

        for ($i = 0; $i < 3; $i++) {
            if (($ownedMask[$i] ?? false) && ($ownedMask[$i + 3] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns public viewport hexes for the interactive horizontal odd-r map.
     * Enforces stealth (hides mines/farms/fisheries), computes `can_claim_adjacent` per tile,
     * and includes rich hover tooltip metadata (username, score, rank, avatar media ID, capital coords, faction tag).
     *
     * @return list<array<string, mixed>>
     */
    public function getViewport(int $viewerUserId, int $minQ, int $maxQ, int $minR, int $maxR): array
    {
        $this->completeDueRulerTasks();

        $maxSpan = 75;
        if (($maxQ - $minQ) > $maxSpan) {
            $maxQ = $minQ + $maxSpan;
        }
        if (($maxR - $minR) > $maxSpan) {
            $maxR = $minR + $maxSpan;
        }

        // Precompute exact set of coordinates adjacent to viewer's territory for instant UI gating
        $viewerTiles = $this->db->fetchAll(
            'SELECT mpti_q, mpti_r FROM map_tile WHERE mpti_owner_user_id = :uid',
            [':uid' => $viewerUserId],
        );
        $adjacentKeys = [];
        foreach ($viewerTiles as $vt) {
            $c = new HexCoord((int) $vt['mpti_q'], (int) $vt['mpti_r']);
            foreach ($c->neighbors() as $n) {
                $adjacentKeys[$n->key()] = true;
            }
        }

        $rows = $this->db->fetchAll(
            "SELECT t.*,
                    u.usac_username,
                    p.uspr_score,
                    p.uspr_rank_key,
                    p.uspr_avatar_media_id,
                    s.setl_name,
                    s.setl_is_capital,
                    cap_t.mpti_q AS cap_q,
                    cap_t.mpti_r AS cap_r,
                    f.fact_tag
             FROM map_tile t
             LEFT JOIN user_account u ON u.usac_id = t.mpti_owner_user_id
             LEFT JOIN user_profile p ON p.uspr_user_id = t.mpti_owner_user_id
             LEFT JOIN settlement s ON s.setl_id = t.mpti_settlement_id
             LEFT JOIN settlement cap_s ON cap_s.setl_user_id = t.mpti_owner_user_id AND cap_s.setl_is_capital = 1
             LEFT JOIN map_tile cap_t ON cap_t.mpti_id = cap_s.setl_tile_id
             LEFT JOIN faction_member fm ON fm.fcmb_user_id = t.mpti_owner_user_id AND fm.fcmb_status = 'active'
             LEFT JOIN faction f ON f.fact_id = fm.fcmb_faction_id
             WHERE t.mpti_q BETWEEN :min_q AND :max_q
               AND t.mpti_r BETWEEN :min_r AND :max_r
             ORDER BY t.mpti_r ASC, t.mpti_q ASC",
            [
                ':min_q' => $minQ,
                ':max_q' => $maxQ,
                ':min_r' => $minR,
                ':max_r' => $maxR,
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            $q = (int) $row['mpti_q'];
            $r = (int) $row['mpti_r'];
            $terrain = (string) $row['mpti_terrain'];
            $ownerId = $row['mpti_owner_user_id'] !== null ? (int) $row['mpti_owner_user_id'] : null;
            $isOwn = $ownerId === $viewerUserId;
            $role = (string) $row['mpti_tile_role'];

            $canClaimAdjacent = $ownerId === null
                && !in_array($terrain, ['sea', 'border_mountain'], true)
                && isset($adjacentKeys[$q . ':' . $r]);

            $result[] = [
                'id' => (int) $row['mpti_id'],
                'q' => $q,
                'r' => $r,
                'terrain' => $terrain,
                'has_river' => ((int) $row['mpti_has_river']) === 1,
                'is_coastal' => ((int) $row['mpti_is_coastal']) === 1,
                'fertility' => (int) $row['mpti_fertility'],
                'forest_density' => (int) $row['mpti_forest_density'],
                'water_access' => (int) $row['mpti_water_access'],
                'ore_type' => $row['mpti_ore_type'],
                'ore_richness' => (int) $row['mpti_ore_richness'],
                'owner_user_id' => $ownerId,
                'owner_username' => $row['usac_username'],
                'owner_score' => $row['uspr_score'] !== null ? (int) $row['uspr_score'] : null,
                'owner_rank' => $row['uspr_rank_key'],
                'owner_avatar_media_id' => $row['uspr_avatar_media_id'] !== null ? (int) $row['uspr_avatar_media_id'] : null,
                'owner_capital_q' => $row['cap_q'] !== null ? (int) $row['cap_q'] : null,
                'owner_capital_r' => $row['cap_r'] !== null ? (int) $row['cap_r'] : null,
                'owner_faction_tag' => $row['fact_tag'],
                'tile_role' => $role,
                'settlement_name' => $role === 'city' ? $row['setl_name'] : null,
                'is_capital' => ((int) ($row['setl_is_capital'] ?? 0)) === 1,
                'is_own' => $isOwn,
                'can_claim_adjacent' => $canClaimAdjacent,
            ];
        }

        return $result;
    }

    /**
     * Aggregates geographic bonuses from all tiles owned by a player (Capital + Outposts).
     *
     * @return array{fertility_bonus: float, water_bonus: float, forest_bonus: float, ore_bonuses: array<string, float>, has_coast: bool, has_river: bool, tile_count: int}
     */
    public function aggregateTerritoryBonuses(int $userId): array
    {
        $tiles = $this->db->fetchAll(
            'SELECT mpti_fertility, mpti_forest_density, mpti_water_access, mpti_has_river, mpti_is_coastal, mpti_ore_type, mpti_ore_richness
             FROM map_tile
             WHERE mpti_owner_user_id = :uid',
            [':uid' => $userId],
        );

        $fert = 0.0;
        $water = 0.0;
        $forest = 0.0;
        $ores = [];
        $hasCoast = false;
        $hasRiver = false;

        foreach ($tiles as $idx => $t) {
            $weight = $idx === 0 ? 1.0 : 0.25;
            $fert += ((int) $t['mpti_fertility'] / 100.0) * $weight;
            $water += ((int) $t['mpti_water_access'] / 100.0) * $weight;
            $forest += ((int) $t['mpti_forest_density'] / 100.0) * $weight;
            if ((int) $t['mpti_is_coastal'] === 1) {
                $hasCoast = true;
            }
            if ((int) $t['mpti_has_river'] === 1) {
                $hasRiver = true;
            }
            if (is_string($t['mpti_ore_type']) && $t['mpti_ore_type'] !== '') {
                $oreKey = $t['mpti_ore_type'];
                $ores[$oreKey] = ($ores[$oreKey] ?? 0.0) + (((int) $t['mpti_ore_richness'] / 100.0) * 0.35);
            }
        }

        return [
            'fertility_bonus' => max(0.5, $fert),
            'water_bonus' => max(0.5, $water),
            'forest_bonus' => max(0.4, $forest),
            'ore_bonuses' => $ores,
            'has_coast' => $hasCoast,
            'has_river' => $hasRiver,
            'tile_count' => count($tiles),
        ];
    }
}
