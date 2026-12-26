<?php

declare(strict_types=1);

namespace Everrond\Domain\Map;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;

/**
 * Generates and persists the static hex landmass (200x200 initial, expandable to 3000x3000+).
 *
 * Geography:
 * - Single connected landmass
 * - Sea along North and South borders
 * - Massive mountain ranges along West and East edges (dynamically shifted outward on expansion)
 * - Interior rivers, forests, fertile plains, hills, mountains, and rare ore veins
 */
final readonly class WorldMapGenerator
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
    ) {}

    /**
     * Initializes world_state and generates the initial persistent map (default 200x200, configurable for tests).
     */
    public function initializeWorld(
        int $seed = 20261226,
        ?int $width = null,
        ?int $height = null,
        ?int $epochAt = null,
    ): void {
        $mapCfg = $this->rules->section('map');
        $w = $width ?? (is_int($mapCfg['initial_width'] ?? null) ? $mapCfg['initial_width'] : 200);
        $h = $height ?? (is_int($mapCfg['initial_height'] ?? null) ? $mapCfg['initial_height'] : 200);
        $epoch = $epochAt ?? time();

        $this->db->transaction(function () use ($seed, $w, $h, $epoch): void {
            $existing = $this->db->fetchOne('SELECT wrst_id FROM world_state WHERE wrst_id = 1');
            if ($existing !== null) {
                return;
            }

            $this->db->execute(
                'INSERT INTO world_state (wrst_id, wrst_name, wrst_seed, wrst_epoch_at, wrst_min_q, wrst_max_q, wrst_min_r, wrst_max_r, wrst_last_cron_at, wrst_last_ranking_at)
                 VALUES (1, :name, :seed, :epoch, 0, :max_q, 0, :max_r, 0, 0)',
                [
                    ':name' => 'Everrond',
                    ':seed' => $seed,
                    ':epoch' => $epoch,
                    ':max_q' => $w - 1,
                    ':max_r' => $h - 1,
                ],
            );

            $this->generateRectangle(0, $w - 1, 0, $h - 1, $seed, 0, $w - 1, 0, $h - 1);
        });
    }

    /**
     * Dynamically expands the map East and West by shifting the massive border mountain walls outward.
     * Existing tiles remain completely static; former border mountains become passable rich mountain veins.
     *
     * @return array{min_q: int, max_q: int, min_r: int, max_r: int}
     */
    public function expandEastWest(?int $columnsPerSide = null): array
    {
        $world = $this->requireWorldState();
        $mapCfg = $this->rules->section('map');
        $step = $columnsPerSide ?? (is_int($mapCfg['expansion_step_cols'] ?? null) ? $mapCfg['expansion_step_cols'] : 20);
        $maxWidth = is_int($mapCfg['max_width'] ?? null) ? $mapCfg['max_width'] : 3000;

        $minQ = (int) $world['wrst_min_q'];
        $maxQ = (int) $world['wrst_max_q'];
        $minR = (int) $world['wrst_min_r'];
        $maxR = (int) $world['wrst_max_r'];
        $seed = (int) $world['wrst_seed'];

        $newMinQ = $minQ - $step;
        $newMaxQ = $maxQ + $step;
        if (($newMaxQ - $newMinQ + 1) > $maxWidth) {
            throw new DomainException('World has reached maximum configured width.', 'map_max_width', 400);
        }

        $this->db->transaction(function () use ($minQ, $maxQ, $minR, $maxR, $newMinQ, $newMaxQ, $seed): void {
            // Convert old border mountains into regular passable mineral-rich mountains
            $this->db->execute(
                "UPDATE map_tile
                 SET mpti_terrain = 'mountain',
                     mpti_ore_type = COALESCE(mpti_ore_type, 'chromium_ore'),
                     mpti_ore_richness = CASE WHEN mpti_ore_richness < 70 THEN 75 ELSE mpti_ore_richness END
                 WHERE mpti_terrain = 'border_mountain'",
            );

            // Generate West expansion strip
            $this->generateRectangle($newMinQ, $minQ - 1, $minR, $maxR, $seed, $newMinQ, $newMaxQ, $minR, $maxR);
            // Generate East expansion strip
            $this->generateRectangle($maxQ + 1, $newMaxQ, $minR, $maxR, $seed, $newMinQ, $newMaxQ, $minR, $maxR);

            $this->db->execute(
                'UPDATE world_state SET wrst_min_q = :min_q, wrst_max_q = :max_q WHERE wrst_id = 1',
                [':min_q' => $newMinQ, ':max_q' => $newMaxQ],
            );
        });

        return [
            'min_q' => $newMinQ,
            'max_q' => $newMaxQ,
            'min_r' => $minR,
            'max_r' => $maxR,
        ];
    }

    /**
     * Dynamically compacts unclaimed outermost East/West columns back inward when possible,
     * never touching any claimed city or outpost (including offline players).
     *
     * @return array{shrunk_west: int, shrunk_east: int, min_q: int, max_q: int}
     */
    public function shrinkUnclaimedEdges(int $minWidth = 60, int $padding = 6): array
    {
        $world = $this->requireWorldState();
        $minQ = (int) $world['wrst_min_q'];
        $maxQ = (int) $world['wrst_max_q'];
        $borderCols = $this->mountainBorderCols();

        $occupied = $this->db->fetchOne(
            'SELECT MIN(mpti_q) AS min_occ, MAX(mpti_q) AS max_occ FROM map_tile WHERE mpti_owner_user_id IS NOT NULL',
        );

        if ($occupied === null || $occupied['min_occ'] === null || $occupied['max_occ'] === null) {
            return ['shrunk_west' => 0, 'shrunk_east' => 0, 'min_q' => $minQ, 'max_q' => $maxQ];
        }

        $targetMinQ = max($minQ, (int) $occupied['min_occ'] - $padding - $borderCols);
        $targetMaxQ = min($maxQ, (int) $occupied['max_occ'] + $padding + $borderCols);

        if (($targetMaxQ - $targetMinQ + 1) < $minWidth) {
            $needed = $minWidth - ($targetMaxQ - $targetMinQ + 1);
            $targetMinQ = max($minQ, $targetMinQ - (int) floor($needed / 2));
            $targetMaxQ = min($maxQ, $targetMaxQ + (int) ceil($needed / 2));
        }

        $shrunkWest = max(0, $targetMinQ - $minQ);
        $shrunkEast = max(0, $maxQ - $targetMaxQ);
        if ($shrunkWest === 0 && $shrunkEast === 0) {
            return ['shrunk_west' => 0, 'shrunk_east' => 0, 'min_q' => $minQ, 'max_q' => $maxQ];
        }

        $this->db->transaction(function () use ($targetMinQ, $targetMaxQ, $borderCols): void {
            $this->db->execute(
                'DELETE FROM map_tile WHERE (mpti_q < :min_q OR mpti_q > :max_q) AND mpti_owner_user_id IS NULL',
                [':min_q' => $targetMinQ, ':max_q' => $targetMaxQ],
            );

            $this->db->execute(
                "UPDATE map_tile
                 SET mpti_terrain = 'border_mountain'
                 WHERE mpti_terrain <> 'sea'
                   AND mpti_owner_user_id IS NULL
                   AND (mpti_q < :west_end OR mpti_q > :east_start)",
                [
                    ':west_end' => $targetMinQ + $borderCols,
                    ':east_start' => $targetMaxQ - $borderCols,
                ],
            );

            $this->db->execute(
                'UPDATE world_state SET wrst_min_q = :min_q, wrst_max_q = :max_q WHERE wrst_id = 1',
                [':min_q' => $targetMinQ, ':max_q' => $targetMaxQ],
            );
        });

        return [
            'shrunk_west' => $shrunkWest,
            'shrunk_east' => $shrunkEast,
            'min_q' => $targetMinQ,
            'max_q' => $targetMaxQ,
        ];
    }

    /**
     * Finds a fair starting tile using concentric settlement rings from the map center,
     * maintaining a minimum hex distance (default 12 hexes) from all existing player capitals/cities.
     *
     * @return array<string, mixed>
     */
    public function findFairSpawnTile(): array
    {
        $world = $this->requireWorldState();
        $centerQ = (int) floor(((int) $world['wrst_min_q'] + (int) $world['wrst_max_q']) / 2);
        $centerR = (int) floor(((int) $world['wrst_min_r'] + (int) $world['wrst_max_r']) / 2);
        $mapCfg = $this->rules->section('map');
        $minSpacing = is_int($mapCfg['min_spawn_distance_hexes'] ?? null) ? $mapCfg['min_spawn_distance_hexes'] : 12;

        // Collect all existing settlement coordinates for distance spacing
        $existingRows = $this->db->fetchAll(
            'SELECT t.mpti_q, t.mpti_r
             FROM settlement s
             INNER JOIN map_tile t ON t.mpti_id = s.setl_tile_id',
        );
        $existingCoords = [];
        foreach ($existingRows as $er) {
            $existingCoords[] = new HexCoord((int) $er['mpti_q'], (int) $er['mpti_r']);
        }

        // First player spawns right near the fertile center; subsequent players maintain >= 12 hex spacing
        $candidates = $this->db->fetchAll(
            "SELECT *
             FROM map_tile
             WHERE mpti_owner_user_id IS NULL
               AND mpti_terrain IN ('plains', 'forest', 'hills')
               AND mpti_fertility >= 55
               AND mpti_water_access >= 45
             ORDER BY ((mpti_q - :cq1) * (mpti_q - :cq2) + (mpti_r - :cr1) * (mpti_r - :cr2)) ASC
             LIMIT 1200",
            [
                ':cq1' => $centerQ,
                ':cq2' => $centerQ,
                ':cr1' => $centerR,
                ':cr2' => $centerR,
            ],
        );

        if ($existingCoords === [] && $candidates !== []) {
            return $candidates[0];
        }

        // Try target spacing first (12 hexes), stepping down only if a small test map is crowded
        foreach ([$minSpacing, 8, 4, 1] as $requiredDist) {
            foreach ($candidates as $cand) {
                $candHex = new HexCoord((int) $cand['mpti_q'], (int) $cand['mpti_r']);
                $farEnough = true;
                foreach ($existingCoords as $occ) {
                    if ($candHex->distanceTo($occ) < $requiredDist) {
                        $farEnough = false;
                        break;
                    }
                }
                if ($farEnough) {
                    return $cand;
                }
            }
        }

        // Auto-expand East/West if map is full!
        $this->expandEastWest();
        $tile = $this->db->fetchOne(
            "SELECT *
             FROM map_tile
             WHERE mpti_owner_user_id IS NULL
               AND mpti_terrain IN ('plains', 'forest', 'hills')
             ORDER BY mpti_fertility DESC
             LIMIT 1",
        );

        if ($tile === null) {
            throw new DomainException('No spawnable map tile available.', 'no_spawn_tile', 500);
        }

        return $tile;
    }

    /**
     * @return array<string, mixed>
     */
    public function requireWorldState(): array
    {
        $world = $this->db->fetchOne('SELECT * FROM world_state WHERE wrst_id = 1');
        if ($world === null) {
            throw new DomainException('World has not been initialized.', 'world_not_initialized', 500);
        }
        return $world;
    }

    private function generateRectangle(
        int $fromQ,
        int $toQ,
        int $fromR,
        int $toR,
        int $seed,
        int $worldMinQ,
        int $worldMaxQ,
        int $worldMinR,
        int $worldMaxR,
    ): void {
        $mapCfg = $this->rules->section('map');
        $seaRows = is_int($mapCfg['sea_border_rows'] ?? null) ? $mapCfg['sea_border_rows'] : 6;
        $seaRows = min($seaRows, max(1, (int) floor(($worldMaxR - $worldMinR + 1) / 8)));
        $mountainCols = min($this->mountainBorderCols(), max(1, (int) floor(($worldMaxQ - $worldMinQ + 1) / 10)));

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO map_tile (
                mpti_q, mpti_r, mpti_terrain, mpti_fertility, mpti_forest_density,
                mpti_water_access, mpti_has_river, mpti_is_coastal, mpti_ore_type,
                mpti_ore_richness, mpti_tile_role
             ) VALUES (
                :q, :r, :terrain, :fert, :forest,
                :water, :river, :coastal, :ore,
                :richness, :role
             )',
        );

        for ($r = $fromR; $r <= $toR; $r++) {
            for ($q = $fromQ; $q <= $toQ; $q++) {
                $tile = $this->synthesizeTile($q, $r, $seed, $worldMinQ, $worldMaxQ, $worldMinR, $worldMaxR, $seaRows, $mountainCols);
                $stmt->execute($tile);
            }
        }
    }

    /**
     * @return array<string, int|string|null>
     */
    private function synthesizeTile(
        int $q,
        int $r,
        int $seed,
        int $minQ,
        int $maxQ,
        int $minR,
        int $maxR,
        int $seaRows,
        int $mountainCols,
    ): array {
        $coastWaveNorth = $seaRows + (int) round(sin(($q + $seed) * 0.13) * 1.5);
        $coastWaveSouth = $seaRows + (int) round(cos(($q - $seed) * 0.11) * 1.5);

        $isNorthSea = ($r - $minR) < max(1, $coastWaveNorth);
        $isSouthSea = ($maxR - $r) < max(1, $coastWaveSouth);

        if ($isNorthSea || $isSouthSea) {
            return [
                ':q' => $q,
                ':r' => $r,
                ':terrain' => 'sea',
                ':fert' => 0,
                ':forest' => 0,
                ':water' => 100,
                ':river' => 0,
                ':coastal' => 0,
                ':ore' => null,
                ':richness' => 0,
                ':role' => 'wild',
            ];
        }

        $isCoastal = (($r - $minR) === max(1, $coastWaveNorth) || ($maxR - $r) === max(1, $coastWaveSouth)) ? 1 : 0;

        // Massive impassable West/East mountain chains
        if (($q - $minQ) < $mountainCols || ($maxQ - $q) < $mountainCols) {
            return [
                ':q' => $q,
                ':r' => $r,
                ':terrain' => 'border_mountain',
                ':fert' => 5,
                ':forest' => 10,
                ':water' => 30,
                ':river' => 0,
                ':coastal' => $isCoastal,
                ':ore' => 'chromium_ore',
                ':richness' => 85,
                ':role' => 'wild',
            ];
        }

        $noiseA = $this->valueNoise($q, $r, $seed, 0.14);
        $noiseB = $this->valueNoise($q + 313, $r - 197, $seed ^ 0x55AA55, 0.21);
        $hash = crc32($seed . ':' . $q . ':' . $r) & 0x7fffffff;

        // Winding North-to-South rivers every ~26 hex columns
        $riverPeriod = 26;
        $riverOffset = (int) round(sin($r * 0.18 + ($seed % 17)) * 3.0);
        $hasRiver = ((($q + $riverOffset) % $riverPeriod + $riverPeriod) % $riverPeriod === 12) ? 1 : 0;

        $terrain = 'plains';
        if ($noiseA > 0.78 && $hasRiver === 0) {
            $terrain = 'mountain';
        } elseif ($noiseA > 0.62) {
            $terrain = 'hills';
        } elseif ($noiseB > 0.56) {
            $terrain = 'forest';
        }

        $fertility = match ($terrain) {
            'plains' => 70 + ($hash % 30),
            'forest' => 55 + ($hash % 25),
            'hills' => 38 + ($hash % 22),
            default => 15 + ($hash % 15),
        };
        if ($hasRiver === 1) {
            $fertility = min(100, $fertility + 18);
        }

        $forestDensity = match ($terrain) {
            'forest' => 75 + ($hash % 25),
            'plains' => 30 + ($hash % 25),
            'hills' => 40 + ($hash % 25),
            default => 15 + ($hash % 20),
        };

        $waterAccess = 40 + ($hash % 25);
        if ($hasRiver === 1) {
            $waterAccess = 95;
        } elseif ($isCoastal === 1) {
            $waterAccess = max($waterAccess, 70);
        }

        $oreType = null;
        $oreRichness = 0;
        if ($terrain === 'mountain' || $terrain === 'hills') {
            $oreRoll = $hash % 100;
            if ($terrain === 'mountain') {
                $oreType = match (true) {
                    $oreRoll < 38 => 'iron_ore',
                    $oreRoll < 62 => 'copper_ore',
                    $oreRoll < 78 => 'gold',
                    $oreRoll < 90 => 'chromium_ore',
                    default => 'gems',
                };
                $oreRichness = 60 + ($hash % 40);
            } elseif ($oreRoll < 55) {
                $oreType = $oreRoll < 40 ? 'iron_ore' : 'copper_ore';
                $oreRichness = 35 + ($hash % 35);
            }
        }

        return [
            ':q' => $q,
            ':r' => $r,
            ':terrain' => $terrain,
            ':fert' => $fertility,
            ':forest' => $forestDensity,
            ':water' => $waterAccess,
            ':river' => $hasRiver,
            ':coastal' => $isCoastal,
            ':ore' => $oreType,
            ':richness' => $oreRichness,
            ':role' => 'wild',
        ];
    }

    private function valueNoise(int $q, int $r, int $seed, float $freq): float
    {
        $v = sin($q * $freq + ($seed % 97)) * cos($r * $freq - ($seed % 53))
            + 0.5 * sin(($q + $r) * $freq * 0.7 + ($seed % 31));
        return max(0.0, min(1.0, ($v + 1.5) / 3.0));
    }

    private function mountainBorderCols(): int
    {
        $mapCfg = $this->rules->section('map');
        return is_int($mapCfg['mountain_border_cols'] ?? null) ? $mapCfg['mountain_border_cols'] : 4;
    }
}
