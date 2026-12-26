<?php

declare(strict_types=1);

namespace Everrond\Domain\Military;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\DomainException;
use Everrond\Domain\Economy\EconomySimulator;
use Everrond\Domain\Economy\ResourceLedger;
use Everrond\Domain\Map\HexCoord;
use Everrond\Domain\Map\TerritoryService;
use Everrond\Domain\Time\WorldClock;

/**
 * Handles troop training (7 unit types), settlement/outpost defenses (8 structures including
 * permanently garrisoned castle walls & watch towers), march scheduling ordered by arrival time,
 * and deterministic combat with full protection rules (no permanent destruction, 24-48h infirmary,
 * 1:2.5 power ratio, daily/faction caps, 14d former-faction non-aggression, surrounded capital
 * immunity, and outermost-only outpost conquest).
 */
final readonly class MilitaryService
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
        private ResourceLedger $ledger,
        private TerritoryService $territory,
        private EconomySimulator $economy,
    ) {}

    /**
     * Trains troops at the Barracks, consuming gold, equipment (swords, shields, armor, horses), and population.
     *
     * @return array{unit_key: string, trained: int, total_available: int}
     */
    public function trainTroops(int $userId, int $settlementId, string $unitKey, int $count): array
    {
        if ($count <= 0) {
            throw new DomainException('Training count must be positive.', 'invalid_count', 400);
        }

        $troopDefs = $this->rules->mapSection('troops');
        $def = $troopDefs[$unitKey] ?? null;
        if ($def === null) {
            throw new DomainException('Unknown unit type: ' . $unitKey, 'unknown_unit', 400);
        }

        return $this->db->transaction(function () use ($userId, $settlementId, $unitKey, $count, $def): array {
            $settlement = $this->db->fetchOne(
                'SELECT * FROM settlement WHERE setl_id = :sid AND setl_user_id = :uid' . $this->db->forUpdateSuffix(),
                [':sid' => $settlementId, ':uid' => $userId],
            );
            if ($settlement === null) {
                throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
            }

            $barracks = $this->db->fetchOne(
                "SELECT sbdg_level FROM settlement_building WHERE sbdg_settlement_id = :sid AND sbdg_building_key = 'barracks'",
                [':sid' => $settlementId],
            );
            if ($barracks === null || (int) $barracks['sbdg_level'] < 1) {
                throw new DomainException('Barracks level 1 is required to train troops.', 'barracks_required', 400);
            }

            $popPerUnit = is_int($def['population'] ?? null) ? $def['population'] : 1;
            $popNeededScaled = $this->ledger->toScaled($popPerUnit * $count);
            $popCfg = $this->rules->section('population');
            $floorScaled = $this->ledger->toScaled(is_numeric($popCfg['depopulation_floor'] ?? null) ? (float) $popCfg['depopulation_floor'] : 30.0);

            if (((int) $settlement['setl_population'] - $popNeededScaled) < $floorScaled) {
                throw new DomainException('Insufficient available population to recruit troops.', 'insufficient_population', 400);
            }

            $rawCost = is_array($def['cost'] ?? null) ? $def['cost'] : [];
            $totalCosts = [];
            foreach ($rawCost as $res => $amt) {
                if (is_string($res) && is_numeric($amt)) {
                    $totalCosts[$res] = ((float) $amt) * $count;
                }
            }
            $this->ledger->deductCosts($settlementId, $totalCosts);

            $this->db->execute(
                'UPDATE settlement SET setl_population = setl_population - :pop WHERE setl_id = :sid',
                [':pop' => $popNeededScaled, ':sid' => $settlementId],
            );

            $existing = $this->db->fetchOne(
                'SELECT strp_id, strp_available FROM settlement_troop WHERE strp_settlement_id = :sid AND strp_unit_key = :ukey',
                [':sid' => $settlementId, ':ukey' => $unitKey],
            );
            if ($existing === null) {
                $this->db->execute(
                    'INSERT INTO settlement_troop (strp_settlement_id, strp_unit_key, strp_available, strp_garrisoned) VALUES (:sid, :ukey, :cnt, 0)',
                    [':sid' => $settlementId, ':ukey' => $unitKey, ':cnt' => $count],
                );
                $totalAvailable = $count;
            } else {
                $totalAvailable = (int) $existing['strp_available'] + $count;
                $this->db->execute(
                    'UPDATE settlement_troop SET strp_available = :cnt WHERE strp_id = :id',
                    [':cnt' => $totalAvailable, ':id' => (int) $existing['strp_id']],
                );
            }

            return [
                'unit_key' => $unitKey,
                'trained' => $count,
                'total_available' => $totalAvailable,
            ];
        });
    }

    /**
     * Builds or upgrades a defensive structure on a City or Outpost tile.
     * Structures like castle_wall and watch_tower permanently assign garrison troops from the paying settlement.
     *
     * @return array{tile_id: int, defense_key: string, level: int, garrison_troops: int}
     */
    public function buildDefense(int $userId, int $payingSettlementId, int $targetTileId, string $defenseKey): array
    {
        $defs = $this->rules->mapSection('defenses');
        $def = $defs[$defenseKey] ?? null;
        if ($def === null) {
            throw new DomainException('Unknown defense structure: ' . $defenseKey, 'unknown_defense', 400);
        }

        return $this->db->transaction(function () use ($userId, $payingSettlementId, $targetTileId, $defenseKey, $def): array {
            $tile = $this->db->fetchOne(
                'SELECT * FROM map_tile WHERE mpti_id = :tid AND mpti_owner_user_id = :uid' . $this->db->forUpdateSuffix(),
                [':tid' => $targetTileId, ':uid' => $userId],
            );
            if ($tile === null || !in_array((string) $tile['mpti_tile_role'], ['city', 'outpost'], true)) {
                throw new DomainException('Defenses can only be built on your cities or outposts.', 'invalid_defense_tile', 400);
            }

            $existing = $this->db->fetchOne(
                'SELECT * FROM settlement_defense WHERE sdef_tile_id = :tid AND sdef_defense_key = :dkey',
                [':tid' => $targetTileId, ':dkey' => $defenseKey],
            );
            $nextLevel = $existing !== null ? ((int) $existing['sdef_level'] + 1) : 1;

            $rawCost = is_array($def['cost'] ?? null) ? $def['cost'] : [];
            $factor = 1.35 ** ($nextLevel - 1);
            $costs = [];
            foreach ($rawCost as $res => $amt) {
                if (is_string($res) && is_numeric($amt)) {
                    $costs[$res] = round(((float) $amt) * $factor, 2);
                }
            }

            $garrisonReq = is_int($def['garrison_required'] ?? null) ? $def['garrison_required'] : 0;
            if ($garrisonReq > 0) {
                $this->permanentlyAssignGarrison($payingSettlementId, $garrisonReq);
            }

            $this->ledger->deductCosts($payingSettlementId, $costs);

            if ($existing === null) {
                $this->db->execute(
                    'INSERT INTO settlement_defense (sdef_tile_id, sdef_defense_key, sdef_level, sdef_garrison_troops) VALUES (:tid, :dkey, 1, :garr)',
                    [':tid' => $targetTileId, ':dkey' => $defenseKey, ':garr' => $garrisonReq],
                );
                $totalGarr = $garrisonReq;
            } else {
                $totalGarr = (int) $existing['sdef_garrison_troops'] + $garrisonReq;
                $this->db->execute(
                    'UPDATE settlement_defense SET sdef_level = :lvl, sdef_garrison_troops = :garr WHERE sdef_id = :id',
                    [':lvl' => $nextLevel, ':garr' => $totalGarr, ':id' => (int) $existing['sdef_id']],
                );
            }

            return [
                'tile_id' => $targetTileId,
                'defense_key' => $defenseKey,
                'level' => $nextLevel,
                'garrison_troops' => $totalGarr,
            ];
        });
    }

    /**
     * Dispatches a military attack march, enforcing all fairness & protection rules up-front
     * and scheduling arrival based on hex distance and slowest unit speed.
     *
     * @param array<string, int> $units
     * @return array{march_id: int, departed_at: int, arrive_at: int, distance: int}
     */
    public function dispatchAttack(
        int $attackerUserId,
        int $originSettlementId,
        int $targetTileId,
        array $units,
        WorldClock $clock,
        ?int $now = null,
    ): array {
        $now ??= time();
        $units = array_filter($units, static fn(int $n): bool => $n > 0);
        if ($units === []) {
            throw new DomainException('At least one troop must be sent.', 'no_troops_selected', 400);
        }

        return $this->db->transaction(function () use ($attackerUserId, $originSettlementId, $targetTileId, $units, $clock, $now): array {
            $origin = $this->db->fetchOne(
                'SELECT s.*, t.mpti_q, t.mpti_r
                 FROM settlement s
                 INNER JOIN map_tile t ON t.mpti_id = s.setl_tile_id
                 WHERE s.setl_id = :sid AND s.setl_user_id = :uid',
                [':sid' => $originSettlementId, ':uid' => $attackerUserId],
            );
            if ($origin === null) {
                throw new DomainException('Origin settlement not found.', 'settlement_not_found', 404);
            }

            $targetTile = $this->db->fetchOne('SELECT * FROM map_tile WHERE mpti_id = :tid', [':tid' => $targetTileId]);
            if ($targetTile === null || $targetTile['mpti_owner_user_id'] === null) {
                throw new DomainException('Target tile has no owner to attack.', 'invalid_target', 400);
            }

            $defenderUserId = (int) $targetTile['mpti_owner_user_id'];
            if ($defenderUserId === $attackerUserId) {
                throw new DomainException('You cannot attack your own territory.', 'self_attack_forbidden', 400);
            }

            // 1. Offline >= 7 days military protection (must use Offline Trader instead)
            $defenderAcc = $this->db->fetchOne('SELECT usac_last_active_at FROM user_account WHERE usac_id = :uid', [':uid' => $defenderUserId]);
            $marketCfg = $this->rules->section('market');
            $offlineDays = is_int($marketCfg['offline_days_threshold'] ?? null) ? $marketCfg['offline_days_threshold'] : 7;
            if ($defenderAcc !== null && ($now - (int) $defenderAcc['usac_last_active_at']) >= ($offlineDays * 86400)) {
                throw new DomainException('Inactive players (7+ days offline) cannot be attacked militarily. Send a trader instead.', 'target_offline_protected', 403);
            }

            // 2. Active faction & 14-day former-faction non-aggression rule (one-way!)
            $this->assertFactionCombatAllowed($attackerUserId, $defenderUserId, $now);

            // 3. Surrounded Capital immunity & Outermost-only Outpost conquest rule
            $tileRole = (string) $targetTile['mpti_tile_role'];
            if ($tileRole === 'city') {
                $targetSettlement = $this->db->fetchOne('SELECT setl_is_capital FROM settlement WHERE setl_tile_id = :tid', [':tid' => $targetTileId]);
                if ($targetSettlement !== null && ((int) $targetSettlement['setl_is_capital']) === 1) {
                    if ($this->territory->isCapitalSurrounded($defenderUserId, (int) $targetTile['mpti_q'], (int) $targetTile['mpti_r'])) {
                        throw new DomainException('Target capital is completely surrounded by outposts. Breach an outer outpost first.', 'capital_surrounded', 403);
                    }
                }
            } elseif ($tileRole === 'outpost') {
                if (!$this->territory->isOutermostOutpost($targetTileId)) {
                    throw new DomainException('Only outermost outposts can be attacked and conquered.', 'outpost_not_outermost', 403);
                }
            }

            // 4. Power ratio protection (1:2.5 default)
            $this->assertPowerRatioAllowed($attackerUserId, $defenderUserId);

            // 5. Daily attacker, defender, and faction attack limits
            $this->assertAndIncrementDailyLimits($attackerUserId, $defenderUserId, $now);

            // 6. Reserve & deduct departing troops from origin settlement
            $troopDefs = $this->rules->mapSection('troops');
            $slowestSpeed = 100.0;
            foreach ($units as $uKey => $qty) {
                $def = $troopDefs[$uKey] ?? null;
                if ($def === null) {
                    throw new DomainException('Unknown unit key: ' . $uKey, 'unknown_unit', 400);
                }
                $row = $this->db->fetchOne(
                    'SELECT strp_id, strp_available FROM settlement_troop WHERE strp_settlement_id = :sid AND strp_unit_key = :ukey' . $this->db->forUpdateSuffix(),
                    [':sid' => $originSettlementId, ':ukey' => $uKey],
                );
                if ($row === null || (int) $row['strp_available'] < $qty) {
                    throw new DomainException('Insufficient available troops for unit: ' . $uKey, 'insufficient_troops', 400);
                }
                $this->db->execute(
                    'UPDATE settlement_troop SET strp_available = strp_available - :qty WHERE strp_id = :id',
                    [':qty' => $qty, ':id' => (int) $row['strp_id']],
                );

                $spd = is_numeric($def['speed_hex_per_hour'] ?? null) ? (float) $def['speed_hex_per_hour'] : 4.0;
                $slowestSpeed = min($slowestSpeed, $spd);
            }

            // 7. Compute hex distance & travel duration (incl. season/weather + logistics research)
            $fromHex = new HexCoord((int) $origin['mpti_q'], (int) $origin['mpti_r']);
            $toHex = new HexCoord((int) $targetTile['mpti_q'], (int) $targetTile['mpti_r']);
            $distance = max(1, $fromHex->distanceTo($toHex));

            $mods = $clock->modifiersAt($now);
            $logRow = $this->db->fetchOne(
                "SELECT rspr_level FROM research_progress WHERE rspr_user_id = :uid AND rspr_tech_key = 'logistics'",
                [':uid' => $attackerUserId],
            );
            $logBonus = 1.0 + max(0, ($logRow !== null ? (int) $logRow['rspr_level'] : 1) - 1) * 0.07;
            $effectiveSpeed = max(0.5, $slowestSpeed * $mods['march_mult'] * $logBonus);
            $travelSeconds = max(60, (int) round(($distance / $effectiveSpeed) * 3600.0));
            $arriveAt = $now + $travelSeconds;

            $this->db->execute(
                "INSERT INTO march_order (
                    mrch_order_type, mrch_sender_user_id, mrch_origin_settlement_id,
                    mrch_target_user_id, mrch_target_tile_id, mrch_payload_json,
                    mrch_departed_at, mrch_arrive_at, mrch_status
                 ) VALUES (
                    'attack', :sender, :origin,
                    :target_user, :target_tile, :payload,
                    :dep, :arr, 'in_transit'
                 )",
                [
                    ':sender' => $attackerUserId,
                    ':origin' => $originSettlementId,
                    ':target_user' => $defenderUserId,
                    ':target_tile' => $targetTileId,
                    ':payload' => json_encode(['units' => $units], JSON_THROW_ON_ERROR),
                    ':dep' => $now,
                    ':arr' => $arriveAt,
                ],
            );

            return [
                'march_id' => $this->db->lastInsertId(),
                'departed_at' => $now,
                'arrive_at' => $arriveAt,
                'distance' => $distance,
            ];
        });
    }

    /**
     * Cancels an active outgoing attack march before arrival and safely returns troops to origin settlement.
     *
     * @return array{march_id: int, returned_units: array<string, int>}
     */
    public function cancelAttackMarch(int $userId, int $marchId): array
    {
        return $this->db->transaction(function () use ($userId, $marchId): array {
            $march = $this->db->fetchOne(
                "SELECT * FROM march_order WHERE mrch_id = :id AND mrch_sender_user_id = :uid AND mrch_status = 'in_transit'" . $this->db->forUpdateSuffix(),
                [':id' => $marchId, ':uid' => $userId],
            );
            if ($march === null) {
                throw new DomainException('Active outgoing march not found.', 'march_not_found', 404);
            }

            $payload = json_decode((string) $march['mrch_payload_json'], true);
            $rawUnits = is_array($payload['units'] ?? null) ? $payload['units'] : [];
            $originId = (int) $march['mrch_origin_settlement_id'];

            $returned = [];
            foreach ($rawUnits as $uKey => $qty) {
                if (!is_string($uKey) || !is_int($qty) || $qty <= 0) {
                    continue;
                }
                $this->db->execute(
                    'UPDATE settlement_troop SET strp_available = strp_available + :qty WHERE strp_settlement_id = :sid AND strp_unit_key = :ukey',
                    [':qty' => $qty, ':sid' => $originId, ':ukey' => $uKey],
                );
                $returned[$uKey] = $qty;
            }

            $this->db->execute("UPDATE march_order SET mrch_status = 'cancelled' WHERE mrch_id = :id", [':id' => $marchId]);

            return ['march_id' => $marchId, 'returned_units' => $returned];
        });
    }

    /**
     * Lists active outgoing marches for a player (shown in the Ruler & Activity HUD).
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveMarches(int $userId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT m.*, t.mpti_q, t.mpti_r, u.usac_username AS target_username
             FROM march_order m
             LEFT JOIN map_tile t ON t.mpti_id = m.mrch_target_tile_id
             LEFT JOIN user_account u ON u.usac_id = m.mrch_target_user_id
             WHERE m.mrch_sender_user_id = :uid AND m.mrch_status = 'in_transit'
             ORDER BY m.mrch_arrive_at ASC",
            [':uid' => $userId],
        );

        $out = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['mrch_payload_json'], true);
            $out[] = [
                'id' => (int) $row['mrch_id'],
                'order_type' => (string) $row['mrch_order_type'],
                'target_tile_id' => (int) $row['mrch_target_tile_id'],
                'target_q' => $row['mpti_q'] !== null ? (int) $row['mpti_q'] : null,
                'target_r' => $row['mpti_r'] !== null ? (int) $row['mpti_r'] : null,
                'target_username' => $row['target_username'],
                'units' => is_array($payload['units'] ?? null) ? $payload['units'] : [],
                'departed_at' => (int) $row['mrch_departed_at'],
                'arrive_at' => (int) $row['mrch_arrive_at'],
            ];
        }
        return $out;
    }

    /**
     * Resolves all arrived attack marches strictly ordered by (mrch_arrive_at ASC, mrch_id ASC).
     * Recalculates both attacker and defender economies immediately prior to combat.
     *
     * @return list<array<string, mixed>>
     */
    public function resolveDueAttacks(WorldClock $clock, ?int $upTo = null): array
    {
        $now = $upTo ?? time();
        $due = $this->db->fetchAll(
            "SELECT * FROM march_order
             WHERE mrch_order_type = 'attack' AND mrch_status = 'in_transit' AND mrch_arrive_at <= :ts
             ORDER BY mrch_arrive_at ASC, mrch_id ASC",
            [':ts' => $now],
        );

        $reports = [];
        foreach ($due as $march) {
            $reports[] = $this->resolveSingleAttack($march, $clock);
        }
        return $reports;
    }

    /**
     * @param array<string, mixed> $march
     * @return array<string, mixed>
     */
    private function resolveSingleAttack(array $march, WorldClock $clock): array
    {
        $marchId = (int) $march['mrch_id'];
        $arriveAt = (int) $march['mrch_arrive_at'];
        $attackerId = (int) $march['mrch_sender_user_id'];
        $defenderId = (int) $march['mrch_target_user_id'];
        $originSettlementId = (int) $march['mrch_origin_settlement_id'];
        $targetTileId = (int) $march['mrch_target_tile_id'];

        // Synchronize both economies up to exact arrival timestamp before combat
        $this->economy->simulateSettlement($originSettlementId, $clock, $arriveAt);
        $defenderSettlement = $this->db->fetchOne(
            'SELECT * FROM settlement WHERE setl_user_id = :uid ORDER BY CASE WHEN setl_tile_id = :tid THEN 0 ELSE 1 END, setl_is_capital DESC LIMIT 1',
            [':uid' => $defenderId, ':tid' => $targetTileId],
        );
        if ($defenderSettlement !== null) {
            $this->economy->simulateSettlement((int) $defenderSettlement['setl_id'], $clock, $arriveAt);
        }

        return $this->db->transaction(function () use ($march, $marchId, $arriveAt, $attackerId, $defenderId, $originSettlementId, $targetTileId, $defenderSettlement): array {
            $locked = $this->db->fetchOne(
                'SELECT mrch_status FROM march_order WHERE mrch_id = :id' . $this->db->forUpdateSuffix(),
                [':id' => $marchId],
            );
            if ($locked === null || (string) $locked['mrch_status'] !== 'in_transit') {
                return ['march_id' => $marchId, 'skipped' => true];
            }

            $payload = json_decode((string) $march['mrch_payload_json'], true);
            $attUnits = is_array($payload['units'] ?? null) ? $payload['units'] : [];

            $defUnits = [];
            $defSettlementId = $defenderSettlement !== null ? (int) $defenderSettlement['setl_id'] : null;
            if ($defSettlementId !== null) {
                $rows = $this->db->fetchAll(
                    'SELECT strp_unit_key, strp_available FROM settlement_troop WHERE strp_settlement_id = :sid AND strp_available > 0',
                    [':sid' => $defSettlementId],
                );
                foreach ($rows as $r) {
                    $defUnits[(string) $r['strp_unit_key']] = (int) $r['strp_available'];
                }
            }

            // Evaluate defenses on target tile
            $defStructures = $this->db->fetchAll(
                'SELECT sdef_defense_key, sdef_level, sdef_garrison_troops FROM settlement_defense WHERE sdef_tile_id = :tid',
                [':tid' => $targetTileId],
            );

            $seed = ($marchId * 2654435761 + $arriveAt) & 0x7fffffff;
            $outcome = $this->computeDeterministicBattle($attUnits, $defUnits, $defStructures, $seed);

            $combatCfg = $this->rules->section('combat');
            $minH = is_int($combatCfg['infirmary_min_hours'] ?? null) ? $combatCfg['infirmary_min_hours'] : 24;
            $maxH = is_int($combatCfg['infirmary_max_hours'] ?? null) ? $combatCfg['infirmary_max_hours'] : 48;
            $wearGold = is_numeric($combatCfg['equipment_wear_gold_per_wounded'] ?? null) ? (float) $combatCfg['equipment_wear_gold_per_wounded'] : 4.0;
            $recoverHours = $minH + ($seed % max(1, ($maxH - $minH + 1)));
            $recoverAt = $arriveAt + ($recoverHours * 3600);

            // Return surviving attacker troops & send incapacitated attacker troops to 24-48h infirmary (NEVER destroyed!)
            foreach ($attUnits as $uKey => $sentQty) {
                if (!is_string($uKey) || !is_int($sentQty)) {
                    continue;
                }
                $wounded = (int) round($sentQty * $outcome['attacker_wounded_ratio']);
                $survivors = max(0, $sentQty - $wounded);
                if ($survivors > 0) {
                    $this->db->execute(
                        'UPDATE settlement_troop SET strp_available = strp_available + :s WHERE strp_settlement_id = :sid AND strp_unit_key = :ukey',
                        [':s' => $survivors, ':sid' => $originSettlementId, ':ukey' => $uKey],
                    );
                }
                if ($wounded > 0) {
                    $this->db->execute(
                        'INSERT INTO troop_infirmary (trinf_settlement_id, trinf_unit_key, trinf_count, trinf_repair_gold, trinf_recover_at)
                         VALUES (:sid, :ukey, :cnt, :rep, :rec)',
                        [
                            ':sid' => $originSettlementId,
                            ':ukey' => $uKey,
                            ':cnt' => $wounded,
                            ':rep' => $this->ledger->toScaled($wounded * $wearGold),
                            ':rec' => $recoverAt,
                        ],
                    );
                }
            }

            // Move incapacitated defender troops to 24-48h infirmary (NEVER destroyed!)
            if ($defSettlementId !== null) {
                foreach ($defUnits as $uKey => $defQty) {
                    $wounded = (int) round($defQty * $outcome['defender_wounded_ratio']);
                    if ($wounded > 0) {
                        $this->db->execute(
                            'UPDATE settlement_troop SET strp_available = strp_available - :w WHERE strp_settlement_id = :sid AND strp_unit_key = :ukey',
                            [':w' => $wounded, ':sid' => $defSettlementId, ':ukey' => $uKey],
                        );
                        $this->db->execute(
                            'INSERT INTO troop_infirmary (trinf_settlement_id, trinf_unit_key, trinf_count, trinf_repair_gold, trinf_recover_at)
                             VALUES (:sid, :ukey, :cnt, :rep, :rec)',
                            [
                                ':sid' => $defSettlementId,
                                ':ukey' => $uKey,
                                ':cnt' => $wounded,
                                ':rep' => $this->ledger->toScaled($wounded * $wearGold),
                                ':rec' => $recoverAt,
                            ],
                        );
                    }
                }
            }

            // Loot 50% of defender's pocket gold on attacker victory (Vault gold is untouched!)
            $lootedGoldScaled = 0;
            $outpostCaptured = 0;
            if ($outcome['winner'] === 'attacker') {
                if ($defSettlementId !== null) {
                    $defFresh = $this->db->fetchOne('SELECT setl_gold_pocket FROM settlement WHERE setl_id = :sid', [':sid' => $defSettlementId]);
                    $pocket = $defFresh !== null ? (int) $defFresh['setl_gold_pocket'] : 0;
                    $lootRatio = is_numeric($combatCfg['pocket_gold_loot_ratio'] ?? null) ? (float) $combatCfg['pocket_gold_loot_ratio'] : 0.50;
                    $lootedGoldScaled = (int) floor($pocket * $lootRatio);
                    if ($lootedGoldScaled > 0) {
                        $this->db->execute(
                            'UPDATE settlement SET setl_gold_pocket = setl_gold_pocket - :loot WHERE setl_id = :sid',
                            [':loot' => $lootedGoldScaled, ':sid' => $defSettlementId],
                        );
                        $this->db->execute(
                            'UPDATE settlement SET setl_gold_pocket = setl_gold_pocket + :loot WHERE setl_id = :sid',
                            [':loot' => $lootedGoldScaled, ':sid' => $originSettlementId],
                        );
                    }
                }

                // Outermost Outpost capture (Capitals can NEVER be captured!)
                $tile = $this->db->fetchOne('SELECT mpti_tile_role FROM map_tile WHERE mpti_id = :tid', [':tid' => $targetTileId]);
                if ($tile !== null && (string) $tile['mpti_tile_role'] === 'outpost' && $this->territory->isOutermostOutpost($targetTileId)) {
                    $this->db->execute(
                        'UPDATE map_tile SET mpti_owner_user_id = :new_owner, mpti_claimed_at = :ts WHERE mpti_id = :tid',
                        [':new_owner' => $attackerId, ':ts' => $arriveAt, ':tid' => $targetTileId],
                    );
                    $outpostCaptured = 1;
                }
            }

            $this->db->execute(
                "UPDATE march_order SET mrch_status = 'resolved' WHERE mrch_id = :id",
                [':id' => $marchId],
            );

            $summary = [
                'attacker_power' => $outcome['attacker_power'],
                'defender_power' => $outcome['defender_power'],
                'attacker_wounded_ratio' => $outcome['attacker_wounded_ratio'],
                'defender_wounded_ratio' => $outcome['defender_wounded_ratio'],
                'recovery_hours' => $recoverHours,
            ];

            $this->db->execute(
                'INSERT INTO battle_report (
                    btlr_march_id, btlr_attacker_user_id, btlr_defender_user_id,
                    btlr_target_tile_id, btlr_winner, btlr_looted_gold,
                    btlr_outpost_captured, btlr_seed, btlr_summary_json, btlr_occurred_at
                 ) VALUES (
                    :mid, :att, :def,
                    :tid, :win, :loot,
                    :cap, :seed, :sum, :ts
                 )',
                [
                    ':mid' => $marchId,
                    ':att' => $attackerId,
                    ':def' => $defenderId,
                    ':tid' => $targetTileId,
                    ':win' => $outcome['winner'],
                    ':loot' => $lootedGoldScaled,
                    ':cap' => $outpostCaptured,
                    ':seed' => $seed,
                    ':sum' => json_encode($summary, JSON_THROW_ON_ERROR),
                    ':ts' => $arriveAt,
                ],
            );

            return [
                'report_id' => $this->db->lastInsertId(),
                'march_id' => $marchId,
                'winner' => $outcome['winner'],
                'looted_gold' => $this->ledger->fromScaled($lootedGoldScaled),
                'outpost_captured' => $outpostCaptured === 1,
                'summary' => $summary,
            ];
        });
    }

    /**
     * Pure deterministic seeded combat math with unit counters, wall bonuses, siege reduction, and minimal ±5% variance.
     *
     * @param array<string, mixed> $attUnits
     * @param array<string, int> $defUnits
     * @param list<array<string, mixed>> $defStructures
     * @return array{winner: string, attacker_power: float, defender_power: float, attacker_wounded_ratio: float, defender_wounded_ratio: float}
     */
    public function computeDeterministicBattle(array $attUnits, array $defUnits, array $defStructures, int $seed): array
    {
        $troopDefs = $this->rules->mapSection('troops');
        $defenseDefs = $this->rules->mapSection('defenses');

        $attPower = 0.0;
        $attSiege = 0.0;
        $attCavShare = 0.0;
        $attTotal = 0;

        foreach ($attUnits as $uKey => $qty) {
            if (!is_int($qty) || $qty <= 0) {
                continue;
            }
            $def = $troopDefs[$uKey] ?? [];
            $atk = is_numeric($def['attack'] ?? null) ? (float) $def['attack'] : 10.0;
            $siege = is_numeric($def['siege_power'] ?? null) ? (float) $def['siege_power'] : 1.0;
            $attPower += $qty * $atk;
            $attSiege += $qty * $siege;
            $attTotal += $qty;
            if (in_array($uKey, ['cavalry', 'knights'], true)) {
                $attCavShare += $qty;
            }
        }
        $cavRatio = $attTotal > 0 ? ($attCavShare / $attTotal) : 0.0;

        // Calculate defense structure bonuses (reduced by attacker siege power)
        $wallMultBonus = 0.0;
        $flatDefense = 0.0;
        foreach ($defStructures as $s) {
            $dKey = (string) $s['sdef_defense_key'];
            $lvl = (int) $s['sdef_level'];
            $garr = (int) $s['sdef_garrison_troops'];
            $dDef = $defenseDefs[$dKey] ?? [];
            $wallMultBonus += $lvl * (is_numeric($dDef['defense_bonus'] ?? null) ? (float) $dDef['defense_bonus'] : 0.05);
            $flatDefense += $lvl * (is_numeric($dDef['flat_defense'] ?? null) ? (float) $dDef['flat_defense'] : 30.0);
            $flatDefense += $garr * 14.0; // Permanent garrisoned troops fight on walls & towers
        }

        // Siege troops suppress fortification bonus up to 65%
        $siegeSuppression = $flatDefense > 0.0 ? min(0.65, $attSiege / ($flatDefense + 50.0)) : 0.0;
        $effectiveWallBonus = $wallMultBonus * (1.0 - $siegeSuppression);
        $effectiveFlatDef = $flatDefense * (1.0 - $siegeSuppression);

        $defPower = $effectiveFlatDef;
        foreach ($defUnits as $uKey => $qty) {
            if ($qty <= 0) {
                continue;
            }
            $def = $troopDefs[$uKey] ?? [];
            $baseDef = is_numeric($def['defense'] ?? null) ? (float) $def['defense'] : 10.0;
            $antiCav = is_numeric($def['anti_cavalry'] ?? null) ? (float) $def['anti_cavalry'] : 1.0;
            $wallUnitBonus = is_numeric($def['wall_bonus'] ?? null) ? (float) $def['wall_bonus'] : 1.0;

            $counterMult = 1.0 + ($cavRatio * ($antiCav - 1.0));
            $fortMult = 1.0 + ($effectiveWallBonus * $wallUnitBonus);
            $defPower += $qty * $baseDef * $counterMult * $fortMult;
        }

        // Minimal controlled deterministic variance (±5%)
        $combatCfg = $this->rules->section('combat');
        $varPct = is_numeric($combatCfg['variance_percent'] ?? null) ? (float) $combatCfg['variance_percent'] : 0.05;
        $jitter = ((($seed % 201) - 100) / 100.0) * $varPct; // -0.05 .. +0.05
        $finalAtt = max(1.0, $attPower * (1.0 + $jitter));
        $finalDef = max(1.0, $defPower);

        $winner = $finalAtt > $finalDef ? 'attacker' : 'defender';
        $ratio = $winner === 'attacker' ? ($finalDef / $finalAtt) : ($finalAtt / $finalDef);

        // Winner takes lighter temporary infirmary casualties; loser takes heavier (up to 75% incapacitated)
        $winnerWounded = round(min(0.45, 0.12 + ($ratio * 0.30)), 3);
        $loserWounded = round(min(0.75, 0.45 + ((1.0 - $ratio) * 0.30)), 3);

        return [
            'winner' => $winner,
            'attacker_power' => round($finalAtt, 2),
            'defender_power' => round($finalDef, 2),
            'attacker_wounded_ratio' => $winner === 'attacker' ? $winnerWounded : $loserWounded,
            'defender_wounded_ratio' => $winner === 'defender' ? $winnerWounded : $loserWounded,
        ];
    }

    public function playerMilitaryScore(int $userId): float
    {
        $rows = $this->db->fetchAll(
            'SELECT t.strp_unit_key, t.strp_available, t.strp_garrisoned
             FROM settlement_troop t
             INNER JOIN settlement s ON s.setl_id = t.strp_settlement_id
             WHERE s.setl_user_id = :uid',
            [':uid' => $userId],
        );
        $defs = $this->rules->mapSection('troops');
        $power = 100.0; // Baseline floor so brand-new players aren't 0
        foreach ($rows as $r) {
            $def = $defs[(string) $r['strp_unit_key']] ?? [];
            $avg = ((is_numeric($def['attack'] ?? null) ? (float) $def['attack'] : 10.0) + (is_numeric($def['defense'] ?? null) ? (float) $def['defense'] : 10.0)) / 2.0;
            $power += ((int) $r['strp_available'] + (int) $r['strp_garrisoned']) * $avg;
        }
        return $power;
    }

    private function permanentlyAssignGarrison(int $settlementId, int $requiredCount): void
    {
        $rows = $this->db->fetchAll(
            'SELECT strp_id, strp_available FROM settlement_troop WHERE strp_settlement_id = :sid AND strp_available > 0 ORDER BY strp_available DESC' . $this->db->forUpdateSuffix(),
            [':sid' => $settlementId],
        );
        $totalAvail = 0;
        foreach ($rows as $r) {
            $totalAvail += (int) $r['strp_available'];
        }
        if ($totalAvail < $requiredCount) {
            throw new DomainException('This fortification requires ' . $requiredCount . ' permanent garrison troops.', 'insufficient_garrison_troops', 400);
        }

        $remaining = $requiredCount;
        foreach ($rows as $r) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (int) $r['strp_available']);
            $this->db->execute(
                'UPDATE settlement_troop SET strp_available = strp_available - :t1, strp_garrisoned = strp_garrisoned + :t2 WHERE strp_id = :id',
                [':t1' => $take, ':t2' => $take, ':id' => (int) $r['strp_id']],
            );
            $remaining -= $take;
        }
    }

    private function assertPowerRatioAllowed(int $attackerId, int $defenderId): void
    {
        $combatCfg = $this->rules->section('combat');
        $limit = is_numeric($combatCfg['power_ratio_limit'] ?? null) ? (float) $combatCfg['power_ratio_limit'] : 2.5;

        $attScore = max(100.0, $this->playerMilitaryScore($attackerId));
        $defScore = max(100.0, $this->playerMilitaryScore($defenderId));

        if (($attScore / $defScore) > $limit) {
            throw new DomainException('Target player is too weak relative to your power (ratio protection).', 'power_ratio_protected', 403);
        }
    }

    private function assertFactionCombatAllowed(int $attackerId, int $defenderId, int $now): void
    {
        // Cannot attack current faction members
        $sameFaction = $this->db->fetchOne(
            "SELECT a.fcmb_faction_id
             FROM faction_member a
             INNER JOIN faction_member b ON a.fcmb_faction_id = b.fcmb_faction_id
             WHERE a.fcmb_user_id = :ua AND b.fcmb_user_id = :ub
               AND a.fcmb_status = 'active' AND b.fcmb_status = 'active'
             LIMIT 1",
            [':ua' => $attackerId, ':ub' => $defenderId],
        );
        if ($sameFaction !== null) {
            throw new DomainException('You cannot attack members of your own faction.', 'same_faction_attack', 403);
        }

        // Former member cannot attack old faction members for 14 days (one-way: old faction CAN attack them immediately!)
        $blocked = $this->db->fetchOne(
            "SELECT fm.fcmb_id
             FROM faction_member fm
             INNER JOIN faction_member def_fm ON def_fm.fcmb_faction_id = fm.fcmb_faction_id
             WHERE fm.fcmb_user_id = :att
               AND fm.fcmb_status = 'left'
               AND fm.fcmb_non_aggression_until IS NOT NULL
               AND fm.fcmb_non_aggression_until > :now
               AND def_fm.fcmb_user_id = :def
               AND def_fm.fcmb_status = 'active'
             LIMIT 1",
            [':att' => $attackerId, ':now' => $now, ':def' => $defenderId],
        );
        if ($blocked !== null) {
            throw new DomainException('Former faction members cannot attack their old faction for 14 days.', 'former_faction_non_aggression', 403);
        }
    }

    private function assertAndIncrementDailyLimits(int $attackerId, int $defenderId, int $now): void
    {
        $dayKey = gmdate('Y-m-d', $now);
        $combatCfg = $this->rules->section('combat');
        $maxAttDay = is_int($combatCfg['max_attacks_per_attacker_day'] ?? null) ? $combatCfg['max_attacks_per_attacker_day'] : 5;
        $maxDefDay = is_int($combatCfg['max_attacks_per_defender_day'] ?? null) ? $combatCfg['max_attacks_per_defender_day'] : 3;
        $maxFacDay = is_int($combatCfg['max_attacks_per_faction_day'] ?? null) ? $combatCfg['max_attacks_per_faction_day'] : 15;

        $attProf = $this->db->fetchOne('SELECT uspr_attacks_sent_today, uspr_attack_day_key FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $attackerId]);
        $attCount = ($attProf !== null && (string) $attProf['uspr_attack_day_key'] === $dayKey) ? (int) $attProf['uspr_attacks_sent_today'] : 0;
        if ($attCount >= $maxAttDay) {
            throw new DomainException('Daily attack limit reached.', 'attacker_daily_limit', 429);
        }

        $defProf = $this->db->fetchOne('SELECT uspr_attacks_received_today, uspr_attack_day_key FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $defenderId]);
        $defCount = ($defProf !== null && (string) $defProf['uspr_attack_day_key'] === $dayKey) ? (int) $defProf['uspr_attacks_received_today'] : 0;
        if ($defCount >= $maxDefDay) {
            throw new DomainException('Target player has reached maximum daily attacks received.', 'defender_daily_limit', 429);
        }

        // Check attacker's faction daily limit if in a faction
        $facRow = $this->db->fetchOne(
            "SELECT f.fact_id, f.fact_attacks_today, f.fact_attack_day_key
             FROM faction f
             INNER JOIN faction_member m ON m.fcmb_faction_id = f.fact_id
             WHERE m.fcmb_user_id = :uid AND m.fcmb_status = 'active' AND f.fact_status = 'active'
             LIMIT 1",
            [':uid' => $attackerId],
        );
        if ($facRow !== null) {
            $facCount = (string) $facRow['fact_attack_day_key'] === $dayKey ? (int) $facRow['fact_attacks_today'] : 0;
            if ($facCount >= $maxFacDay) {
                throw new DomainException('Your faction has reached its daily attack limit.', 'faction_daily_limit', 429);
            }
            $this->db->execute(
                'UPDATE faction SET fact_attacks_today = :cnt, fact_attack_day_key = :day WHERE fact_id = :fid',
                [':cnt' => $facCount + 1, ':day' => $dayKey, ':fid' => (int) $facRow['fact_id']],
            );
        }

        $this->db->execute(
            'UPDATE user_profile
             SET uspr_attacks_sent_today = CASE WHEN uspr_attack_day_key = :d1 THEN uspr_attacks_sent_today + 1 ELSE 1 END,
                 uspr_attacks_received_today = CASE WHEN uspr_attack_day_key = :d2 THEN uspr_attacks_received_today ELSE 0 END,
                 uspr_attack_day_key = :d3
             WHERE uspr_user_id = :uid',
            [':d1' => $dayKey, ':d2' => $dayKey, ':d3' => $dayKey, ':uid' => $attackerId],
        );

        $this->db->execute(
            'UPDATE user_profile
             SET uspr_attacks_received_today = CASE WHEN uspr_attack_day_key = :d1 THEN uspr_attacks_received_today + 1 ELSE 1 END,
                 uspr_attacks_sent_today = CASE WHEN uspr_attack_day_key = :d2 THEN uspr_attacks_sent_today ELSE 0 END,
                 uspr_attack_day_key = :d3
             WHERE uspr_user_id = :uid',
            [':d1' => $dayKey, ':d2' => $dayKey, ':d3' => $dayKey, ':uid' => $defenderId],
        );
    }
}
