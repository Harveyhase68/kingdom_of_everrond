<?php

declare(strict_types=1);

namespace Everrond\Domain\Map;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Manages hex territory ownership, adjacent expansion, research-gated tile caps,
 * outermost-only outpost conquest, surrounded-capital immunity, and map stealth visibility.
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
     * Claims an adjacent unoccupied passable hex tile as an Outpost (or secondary City).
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
     * An outpost is outermost iff it has at least one non-friendly passable neighbor AND does NOT
     * sit between any opposite pair of the defender's own tiles (so a chain A - B - C protects B).
     */
    public function isOutermostOutpost(int $tileId): bool
    {
        $tile = $this->db->fetchOne('SELECT * FROM map_tile WHERE mpti_id = :tid', [':tid' => $tileId]);
        if ($tile === null || (string) $tile['mpti_tile_role'] !== 'outpost' || $tile['mpti_owner_user_id'] === null) {
            return false;
        }

        $ownerId = (int) $tile['mpti_owner_user_id'];
        $coord = new HexCoord((int) $tile['mpti_q'], (int) $tile['mpti_r']);
        $neighbors = $coord->neighbors(); // 6 directions; opposite of i is (i + 3) % 6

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

        // Check opposite pairs: if sandwiched between 2 owned tiles on opposite hex axes, it is an interior outpost
        for ($i = 0; $i < 3; $i++) {
            if (($ownedMask[$i] ?? false) && ($ownedMask[$i + 3] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns public viewport hexes for the interactive map.
     * Enforces stealth: mines, farms, fisheries, and forestry are never exposed to other players.
     *
     * @return list<array<string, mixed>>
     */
    public function getViewport(int $viewerUserId, int $minQ, int $maxQ, int $minR, int $maxR): array
    {
        $maxSpan = 45;
        if (($maxQ - $minQ) > $maxSpan) {
            $maxQ = $minQ + $maxSpan;
        }
        if (($maxR - $minR) > $maxSpan) {
            $maxR = $minR + $maxSpan;
        }

        $rows = $this->db->fetchAll(
            'SELECT t.*, u.usac_username, s.setl_name, s.setl_is_capital
             FROM map_tile t
             LEFT JOIN user_account u ON u.usac_id = t.mpti_owner_user_id
             LEFT JOIN settlement s ON s.setl_id = t.mpti_settlement_id
             WHERE t.mpti_q BETWEEN :min_q AND :max_q
               AND t.mpti_r BETWEEN :min_r AND :max_r
             ORDER BY t.mpti_r ASC, t.mpti_q ASC',
            [
                ':min_q' => $minQ,
                ':max_q' => $maxQ,
                ':min_r' => $minR,
                ':max_r' => $maxR,
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            $ownerId = $row['mpti_owner_user_id'] !== null ? (int) $row['mpti_owner_user_id'] : null;
            $isOwn = $ownerId === $viewerUserId;
            $role = (string) $row['mpti_tile_role'];

            $result[] = [
                'id' => (int) $row['mpti_id'],
                'q' => (int) $row['mpti_q'],
                'r' => (int) $row['mpti_r'],
                'terrain' => (string) $row['mpti_terrain'],
                'has_river' => ((int) $row['mpti_has_river']) === 1,
                'is_coastal' => ((int) $row['mpti_is_coastal']) === 1,
                'fertility' => (int) $row['mpti_fertility'],
                'forest_density' => (int) $row['mpti_forest_density'],
                'water_access' => (int) $row['mpti_water_access'],
                // Rare ore visibility: players see ore on wild or own tiles; enemy extraction structures stay hidden
                'ore_type' => $row['mpti_ore_type'],
                'ore_richness' => (int) $row['mpti_ore_richness'],
                'owner_user_id' => $ownerId,
                'owner_username' => $row['usac_username'],
                'tile_role' => $role, // 'wild', 'city', 'outpost' (never exposes mines/fields/fisheries)
                'settlement_name' => $role === 'city' ? $row['setl_name'] : null,
                'is_capital' => ((int) ($row['setl_is_capital'] ?? 0)) === 1,
                'is_own' => $isOwn,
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
            $weight = $idx === 0 ? 1.0 : 0.25; // Each conquered/claimed outpost meaningfully expands resource output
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
