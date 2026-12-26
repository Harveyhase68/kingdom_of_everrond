<?php

declare(strict_types=1);

namespace Everrond\Domain\Economy;

use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Domain\Building\BuildingQueueService;
use Everrond\Domain\DomainException;
use Everrond\Domain\Map\TerritoryService;
use Everrond\Domain\Population\PopulationService;
use Everrond\Domain\Time\TickBankService;
use Everrond\Domain\Time\WorldClock;

/**
 * Deterministic OGame-style piecewise timestamp simulation engine for a settlement.
 *
 * Processes in chronological segments:
 * 1. Construction queue completions & infirmary troop recoveries
 * 2. Water infrastructure & drought impact
 * 3. Extraction workforce (wage % slider + sector caps) & sustainable forestry
 * 4. Processing chains (Bakery, Blacksmith, Pottery, Goldsmith)
 * 5. Tier A sinks: Citizen food/water, Army bread/gold upkeep (bread shortage -> desertion),
 *    building maintenance, extraction wages
 * 6. Happiness & gradual population growth with depopulation protection floor
 */
final readonly class EconomySimulator
{
    public function __construct(
        private Connection $db,
        private GameRules $rules,
        private ResourceLedger $ledger,
        private WaterSystem $waterSystem,
        private WorkforceService $workforce,
        private PopulationService $population,
        private TerritoryService $territory,
        private BuildingQueueService $buildingQueue,
        private TickBankService $tickBank,
    ) {}

    /**
     * Simulates a settlement from its last_simulated_at timestamp up to $targetTime.
     *
     * @return array<string, mixed>
     */
    public function simulateSettlement(int $settlementId, WorldClock $clock, ?int $targetTime = null): array
    {
        $now = $targetTime ?? time();

        return $this->db->transaction(function () use ($settlementId, $clock, $now): array {
            $settlement = $this->db->fetchOne(
                'SELECT * FROM settlement WHERE setl_id = :sid' . $this->db->forUpdateSuffix(),
                [':sid' => $settlementId],
            );
            if ($settlement === null) {
                throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
            }

            $this->tickBank->accrueContinuousTicks((int) $settlement['setl_user_id'], $now);

            $lastSim = (int) $settlement['setl_last_simulated_at'];
            if ($now <= $lastSim) {
                return $this->buildSnapshot($settlementId, $clock, $now);
            }

            // Collect piecewise chronological boundaries (weather/season + building finish times)
            $boundaries = $clock->segmentBoundaries($lastSim, $now);
            $queueFinishes = $this->db->fetchAll(
                "SELECT bdqu_finish_at FROM building_queue
                 WHERE bdqu_settlement_id = :sid AND bdqu_status = 'queued' AND bdqu_finish_at > :from AND bdqu_finish_at < :to",
                [':sid' => $settlementId, ':from' => $lastSim, ':to' => $now],
            );
            foreach ($queueFinishes as $qf) {
                $boundaries[] = (int) $qf['bdqu_finish_at'];
            }
            $boundaries[] = $now;
            $boundaries = array_values(array_unique($boundaries));
            sort($boundaries);

            $cursor = $lastSim;
            foreach ($boundaries as $segEnd) {
                if ($segEnd <= $cursor) {
                    continue;
                }
                $this->simulateSegment($settlementId, $clock, $cursor, $segEnd, 1.0);
                $this->buildingQueue->completeDueConstructions($settlementId, $segEnd);
                $this->recoverInfirmaryTroops($settlementId, $segEnd);
                $cursor = $segEnd;
            }

            $this->db->execute(
                'UPDATE settlement SET setl_last_simulated_at = :ts WHERE setl_id = :sid',
                [':ts' => $now, ':sid' => $settlementId],
            );

            return $this->buildSnapshot($settlementId, $clock, $now);
        });
    }

    /**
     * Spends Tick-Bank minutes to run a targeted production burst on the settlement.
     * Note: If storage is already full or workers are under-staffed, bonus naturally caps/wastes!
     *
     * @return array<string, mixed>
     */
    public function applyProductionTickBurst(int $userId, int $settlementId, int $minutesToSpend, WorldClock $clock, ?int $now = null): array
    {
        $now ??= time();
        $this->simulateSettlement($settlementId, $clock, $now);

        $settlement = $this->db->fetchOne(
            'SELECT setl_id FROM settlement WHERE setl_id = :sid AND setl_user_id = :uid',
            [':sid' => $settlementId, ':uid' => $userId],
        );
        if ($settlement === null) {
            throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
        }

        $effectiveMinutes = $this->tickBank->consumeMinutes($userId, $minutesToSpend, $now);
        $burstSeconds = $effectiveMinutes * 60;

        $this->db->transaction(function () use ($settlementId, $clock, $now, $burstSeconds): void {
            $this->simulateSegment($settlementId, $clock, $now, $now + $burstSeconds, 1.0);
        });

        $snapshot = $this->buildSnapshot($settlementId, $clock, $now);
        $snapshot['tick_burst_effective_minutes'] = $effectiveMinutes;
        return $snapshot;
    }

    /**
     * Simulates one homogeneous time segment [$from, $to].
     */
    private function simulateSegment(int $settlementId, WorldClock $clock, int $from, int $to, float $rateMult): void
    {
        $hours = (($to - $from) / 3600.0) * $rateMult;
        if ($hours <= 0.0) {
            return;
        }

        $settlement = $this->db->fetchOne('SELECT * FROM settlement WHERE setl_id = :sid', [':sid' => $settlementId]);
        if ($settlement === null) {
            return;
        }
        $userId = (int) $settlement['setl_user_id'];
        $scale = $this->ledger->scale();

        $population = ((int) $settlement['setl_population']) / $scale;
        $taxRate = (int) $settlement['setl_tax_rate'];
        $pocketGold = ((int) $settlement['setl_gold_pocket']) / $scale;

        $stocks = $this->ledger->getSettlementStocks($settlementId);
        $stockUnits = [];
        $capUnits = [];
        foreach ($stocks as $res => $info) {
            $stockUnits[$res] = $info['amount'] / $scale;
            $capUnits[$res] = $info['cap'] / $scale;
        }

        $buildings = $this->loadBuildingStates($settlementId);
        $territory = $this->territory->aggregateTerritoryBonuses($userId);
        $mods = $clock->modifiersAt($from + (int) (($to - $from) / 2));

        // Research & Megaproject bonuses
        $research = $this->loadResearchLevels($userId);
        $irrigationLvl = $research['irrigation_engineering'] ?? 1;
        $metallurgyLvl = $research['metallurgy'] ?? 1;
        $totalTechLevels = array_sum($research);

        $hasGreatIrrigation = $this->hasCompletedMegaproject($userId, 'great_irrigation');

        // 1. Water System Evaluation
        $waterEval = $this->waterSystem->evaluate(
            $population,
            $buildings['well']['level'] ?? 0,
            $buildings['aqueduct']['level'] ?? 0,
            $buildings['farm']['level'] ?? 0,
            $irrigationLvl,
            $hasGreatIrrigation,
            $territory['water_bonus'],
            $territory['has_river'],
            $mods['water_mult'],
            $stockUnits['water'] ?? 0.0,
        );

        $netWaterDelta = ($waterEval['supply_per_hour'] - $waterEval['demand_per_hour']) * $hours;
        $stockUnits['water'] = max(0.0, min($capUnits['water'] ?? 1200.0, ($stockUnits['water'] ?? 0.0) + $netWaterDelta));

        // 2. Extraction Workforce Allocation (Wage % slider)
        $wf = $this->workforce->calculate($population, $buildings);
        $buildingDefs = $this->rules->mapSection('buildings');

        // Persist active worker counts for UI visibility
        foreach ($wf['per_building'] as $bKey => $info) {
            $this->db->execute(
                'UPDATE settlement_building SET sbdg_active_workers = :w WHERE sbdg_settlement_id = :sid AND sbdg_building_key = :bkey',
                [':w' => $info['workers'], ':sid' => $settlementId, ':bkey' => $bKey],
            );
        }

        // 3. Raw Resource Extraction
        $goldProduced = 0.0;
        foreach ($buildings as $bKey => $bState) {
            $def = $buildingDefs[$bKey] ?? null;
            if ($def === null || !((bool) ($def['is_extraction'] ?? false)) || $bState['level'] <= 0) {
                continue;
            }
            $resKey = is_string($def['resource'] ?? null) ? $def['resource'] : '';
            if ($resKey === '') {
                continue;
            }
            $fillRatio = $wf['per_building'][$bKey]['fill_ratio'] ?? 0.0;
            if ($fillRatio <= 0.0) {
                continue;
            }

            $basePerHour = is_numeric($def['base_output_per_hour'] ?? null) ? (float) $def['base_output_per_hour'] : 10.0;
            $outputPerHour = $basePerHour * $bState['level'] * $fillRatio;

            // Geographic, weather, water, sustainability, and tech modifiers
            if ($bKey === 'farm') {
                $outputPerHour *= $territory['fertility_bonus'] * $mods['crop_mult'] * $waterEval['crop_water_factor'];
            } elseif ($bKey === 'forestry') {
                // Sustainable forestry: heavy over-extraction throttles softly toward regeneration floor (never destroys forest)
                $sustainabilityFactor = $bState['wage_percent'] > 110 ? 0.78 : 1.0;
                $outputPerHour *= $territory['forest_bonus'] * $sustainabilityFactor;
            } elseif ($bKey === 'fishery') {
                $waterTileBonus = ($territory['has_river'] || $territory['has_coast']) ? 1.15 : 0.40;
                $outputPerHour *= $waterTileBonus;
            } elseif (in_array($bKey, ['iron_mine', 'gold_mine', 'rare_mine'], true)) {
                $oreBonus = 1.0 + ($territory['ore_bonuses'][$resKey] ?? 0.0);
                $techBonus = 1.0 + max(0, $metallurgyLvl - 1) * 0.08;
                $outputPerHour *= $oreBonus * $techBonus;
            }

            $produced = $outputPerHour * $hours;
            if ($resKey === 'gold') {
                $goldProduced += $produced;
            } else {
                $cap = $capUnits[$resKey] ?? 1000.0;
                // Smooth pause when storage is full (no punitive strike!)
                if (($stockUnits[$resKey] ?? 0.0) < $cap) {
                    $stockUnits[$resKey] = min($cap, ($stockUnits[$resKey] ?? 0.0) + $produced);
                }
            }
        }

        // 4. Processing Chains (Bakery, Blacksmith, Pottery, Goldsmith - always productive if inputs exist)
        foreach (['bakery', 'blacksmith', 'pottery', 'goldsmith'] as $procKey) {
            $bState = $buildings[$procKey] ?? null;
            if ($bState === null || $bState['level'] <= 0) {
                continue;
            }
            $def = $buildingDefs[$procKey] ?? [];
            $recipes = is_array($def['recipes'] ?? null) ? $def['recipes'] : [];
            $recipeKey = $bState['active_recipe'] ?? (is_string(array_key_first($recipes)) ? array_key_first($recipes) : null);
            if ($recipeKey === null || !isset($recipes[$recipeKey]) || !is_array($recipes[$recipeKey])) {
                continue;
            }

            $recipe = $recipes[$recipeKey];
            $inputs = is_array($recipe['inputs'] ?? null) ? $recipe['inputs'] : [];
            $outputs = is_array($recipe['outputs'] ?? null) ? $recipe['outputs'] : [];
            $cyclesRequested = $bState['level'] * $hours;

            // Compute maximum feasible cycles limited by available input stocks & output headroom
            $feasible = $cyclesRequested;
            foreach ($inputs as $inRes => $inAmt) {
                if (!is_string($inRes) || !is_numeric($inAmt) || (float) $inAmt <= 0.0) {
                    continue;
                }
                $avail = $inRes === 'gold' ? ($pocketGold + $goldProduced) : ($stockUnits[$inRes] ?? 0.0);
                $feasible = min($feasible, $avail / (float) $inAmt);
            }
            foreach ($outputs as $outRes => $outAmt) {
                if (!is_string($outRes) || !is_numeric($outAmt) || (float) $outAmt <= 0.0) {
                    continue;
                }
                $headroom = max(0.0, ($capUnits[$outRes] ?? 1000.0) - ($stockUnits[$outRes] ?? 0.0));
                $feasible = min($feasible, $headroom / (float) $outAmt);
            }

            if ($feasible > 0.0001) {
                foreach ($inputs as $inRes => $inAmt) {
                    if (!is_string($inRes) || !is_numeric($inAmt)) {
                        continue;
                    }
                    $used = $feasible * (float) $inAmt;
                    if ($inRes === 'gold') {
                        $goldProduced -= $used;
                    } else {
                        $stockUnits[$inRes] = max(0.0, ($stockUnits[$inRes] ?? 0.0) - $used);
                    }
                }
                foreach ($outputs as $outRes => $outAmt) {
                    if (!is_string($outRes) || !is_numeric($outAmt)) {
                        continue;
                    }
                    $made = $feasible * (float) $outAmt;
                    $stockUnits[$outRes] = min($capUnits[$outRes] ?? 1000.0, ($stockUnits[$outRes] ?? 0.0) + $made);
                }
            }
        }

        // 5. Tier A Sinks: Citizen Food, Army Bread & Gold Upkeep, Building Maintenance, Wages, Taxes
        $popCfg = $this->rules->section('population');
        $breadPerCitizenHour = is_numeric($popCfg['bread_per_citizen_hour'] ?? null) ? (float) $popCfg['bread_per_citizen_hour'] : 0.06;
        $taxGoldBase = is_numeric($popCfg['tax_gold_per_citizen_hour_at_10pct'] ?? null) ? (float) $popCfg['tax_gold_per_citizen_hour_at_10pct'] : 0.04;

        $citizenFoodNeeded = $population * $breadPerCitizenHour * $mods['food_consumption_mult'] * $hours;
        $foodConsumed = 0.0;

        // Citizens eat bread first (1.5 food value), then fish (1.0 food value)
        $breadAvail = $stockUnits['bread'] ?? 0.0;
        $breadNeededUnits = $citizenFoodNeeded / 1.5;
        $breadUsed = min($breadAvail, $breadNeededUnits);
        $stockUnits['bread'] = max(0.0, $breadAvail - $breadUsed);
        $foodConsumed += $breadUsed * 1.5;

        $remainingFoodNeed = max(0.0, $citizenFoodNeeded - $foodConsumed);
        if ($remainingFoodNeed > 0.0) {
            $fishAvail = $stockUnits['fish'] ?? 0.0;
            $fishUsed = min($fishAvail, $remainingFoodNeed);
            $stockUnits['fish'] = max(0.0, $fishAvail - $fishUsed);
            $foodConsumed += $fishUsed;
        }
        $foodSatisfaction = $citizenFoodNeeded > 0.0 ? min(1.0, $foodConsumed / $citizenFoodNeeded) : 1.0;

        // Army bread & gold upkeep (bread shortage triggers gradual desertion!)
        $armyUpkeep = $this->applyArmyUpkeep($settlementId, $stockUnits, $hours, $mods['food_consumption_mult']);

        // Building maintenance upkeep (inactive/dormant until first settlers arrive)
        $buildingUpkeepGold = 0.0;
        if ($population >= 1.0) {
            foreach ($buildings as $bKey => $bState) {
                $def = $buildingDefs[$bKey] ?? null;
                if ($def !== null && $bState['level'] > 0) {
                    $upkeep = is_numeric($def['upkeep_gold_per_hour'] ?? null) ? (float) $def['upkeep_gold_per_hour'] : 0.5;
                    $buildingUpkeepGold += $upkeep * $bState['level'] * $hours;
                }
            }
        }

        // Luxury consumption by citizens (gentle steady sink + tax revenue bonus)
        $luxuryTaxBonus = 0.0;
        if (($stockUnits['pottery'] ?? 0.0) > 0.0) {
            $potteryBought = min($stockUnits['pottery'], $population * 0.002 * $hours);
            $stockUnits['pottery'] -= $potteryBought;
            $luxuryTaxBonus += $potteryBought * 18.0;
        }
        if (($stockUnits['jewelry'] ?? 0.0) > 0.0) {
            $jewelryBought = min($stockUnits['jewelry'], $population * 0.0005 * $hours);
            $stockUnits['jewelry'] -= $jewelryBought;
            $luxuryTaxBonus += $jewelryBought * 95.0;
        }

        $taxIncome = $population * $taxGoldBase * ($taxRate / 10.0) * $hours + $luxuryTaxBonus;
        $totalGoldOutflow = ($wf['total_wages_per_hour'] * $hours) + $buildingUpkeepGold + $armyUpkeep['gold_upkeep'];
        $newPocketGold = max(0.0, $pocketGold + $goldProduced + $taxIncome - $totalGoldOutflow);

        // 6. Happiness & Gradual Population Growth
        $happiness = $this->population->calculateHappiness(
            $foodSatisfaction,
            $waterEval['satisfaction_percent'],
            $buildings['church']['level'] ?? 0,
            $taxRate,
            $wf['unemployment_rate'],
            $stockUnits['pottery'] ?? 0.0,
            $stockUnits['jewelry'] ?? 0.0,
        );

        $profile = $this->db->fetchOne('SELECT uspr_rank_key FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $userId]);
        $rankKey = $profile !== null ? (string) $profile['uspr_rank_key'] : 'mayor';
        $housingCap = $this->population->housingCapacity($buildings['house']['level'] ?? 0);

        $newPopulation = $this->population->simulateGrowth(
            $population,
            $housingCap,
            $happiness,
            $totalTechLevels,
            $rankKey,
            $hours,
        );

        // Persist updated settlement & resource stocks
        $this->db->execute(
            'UPDATE settlement
             SET setl_population = :pop,
                 setl_happiness = :hap,
                 setl_water_satisfaction = :wsat,
                 setl_gold_pocket = :gold
             WHERE setl_id = :sid',
            [
                ':pop' => $this->ledger->toScaled($newPopulation),
                ':hap' => $happiness,
                ':wsat' => $waterEval['satisfaction_percent'],
                ':gold' => $this->ledger->toScaled($newPocketGold),
                ':sid' => $settlementId,
            ],
        );

        foreach ($stockUnits as $res => $units) {
            $scaled = $this->ledger->toScaled($units);
            $capScaled = $this->ledger->toScaled($capUnits[$res] ?? 1000.0);
            $paused = $scaled >= $capScaled ? 1 : 0;
            $this->db->execute(
                'UPDATE settlement_resource
                 SET sres_amount = :amt, sres_is_full_paused = :paused
                 WHERE sres_settlement_id = :sid AND sres_resource_key = :res',
                [':amt' => $scaled, ':paused' => $paused, ':sid' => $settlementId, ':res' => $res],
            );
        }
    }

    /**
     * @param array<string, float> $stockUnits
     * @return array{gold_upkeep: float, deserted: int}
     */
    private function applyArmyUpkeep(int $settlementId, array &$stockUnits, float $hours, float $foodSeasonMult): array
    {
        $troopRows = $this->db->fetchAll(
            'SELECT strp_id, strp_unit_key, strp_available, strp_garrisoned FROM settlement_troop WHERE strp_settlement_id = :sid',
            [':sid' => $settlementId],
        );
        if ($troopRows === []) {
            return ['gold_upkeep' => 0.0, 'deserted' => 0];
        }

        $troopDefs = $this->rules->mapSection('troops');
        $totalBreadNeed = 0.0;
        $totalGoldNeed = 0.0;

        foreach ($troopRows as $row) {
            $count = (int) $row['strp_available'] + (int) $row['strp_garrisoned'];
            if ($count <= 0) {
                continue;
            }
            $def = $troopDefs[(string) $row['strp_unit_key']] ?? [];
            $bph = is_numeric($def['bread_per_hour'] ?? null) ? (float) $def['bread_per_hour'] : 0.2;
            $gph = is_numeric($def['gold_per_hour'] ?? null) ? (float) $def['gold_per_hour'] : 0.1;
            $totalBreadNeed += $count * $bph * $foodSeasonMult * $hours;
            $totalGoldNeed += $count * $gph * $hours;
        }

        $breadAvail = $stockUnits['bread'] ?? 0.0;
        $breadUsed = min($breadAvail, $totalBreadNeed);
        $stockUnits['bread'] = max(0.0, $breadAvail - $breadUsed);

        $desertedTotal = 0;
        if ($totalBreadNeed > 0.0 && ($breadUsed / $totalBreadNeed) < 0.5) {
            // Bread shortage causes partial troop desertion (capped smoothly per segment)
            $popCfg = $this->rules->section('population');
            $desertRate = is_numeric($popCfg['desertion_rate_per_hour_when_starving'] ?? null)
                ? (float) $popCfg['desertion_rate_per_hour_when_starving']
                : 0.03;
            $shortfallFactor = 1.0 - ($breadUsed / $totalBreadNeed);
            $lossRatio = min(0.35, $desertRate * $shortfallFactor * $hours);

            foreach ($troopRows as $row) {
                $avail = (int) $row['strp_available'];
                if ($avail <= 0) {
                    continue;
                }
                $deserted = (int) floor($avail * $lossRatio);
                if ($deserted > 0) {
                    $this->db->execute(
                        'UPDATE settlement_troop SET strp_available = strp_available - :d WHERE strp_id = :id',
                        [':d' => $deserted, ':id' => (int) $row['strp_id']],
                    );
                    $desertedTotal += $deserted;
                }
            }
        }

        return ['gold_upkeep' => $totalGoldNeed, 'deserted' => $desertedTotal];
    }

    private function recoverInfirmaryTroops(int $settlementId, int $upTo): void
    {
        $recovered = $this->db->fetchAll(
            'SELECT * FROM troop_infirmary WHERE trinf_settlement_id = :sid AND trinf_recover_at <= :ts',
            [':sid' => $settlementId, ':ts' => $upTo],
        );
        foreach ($recovered as $row) {
            $unitKey = (string) $row['trinf_unit_key'];
            $count = (int) $row['trinf_count'];
            $existing = $this->db->fetchOne(
                'SELECT strp_id FROM settlement_troop WHERE strp_settlement_id = :sid AND strp_unit_key = :ukey',
                [':sid' => $settlementId, ':ukey' => $unitKey],
            );
            if ($existing === null) {
                $this->db->execute(
                    'INSERT INTO settlement_troop (strp_settlement_id, strp_unit_key, strp_available, strp_garrisoned) VALUES (:sid, :ukey, :cnt, 0)',
                    [':sid' => $settlementId, ':ukey' => $unitKey, ':cnt' => $count],
                );
            } else {
                $this->db->execute(
                    'UPDATE settlement_troop SET strp_available = strp_available + :cnt WHERE strp_id = :id',
                    [':cnt' => $count, ':id' => (int) $existing['strp_id']],
                );
            }
            $this->db->execute('DELETE FROM troop_infirmary WHERE trinf_id = :id', [':id' => (int) $row['trinf_id']]);
        }
    }

    /**
     * @return array<string, array{level: int, wage_percent: int, active_recipe: ?string, active_workers: int}>
     */
    private function loadBuildingStates(int $settlementId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT sbdg_building_key, sbdg_level, sbdg_wage_percent, sbdg_active_recipe, sbdg_active_workers
             FROM settlement_building
             WHERE sbdg_settlement_id = :sid',
            [':sid' => $settlementId],
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['sbdg_building_key']] = [
                'level' => (int) $row['sbdg_level'],
                'wage_percent' => (int) $row['sbdg_wage_percent'],
                'active_recipe' => is_string($row['sbdg_active_recipe']) ? $row['sbdg_active_recipe'] : null,
                'active_workers' => (int) $row['sbdg_active_workers'],
            ];
        }
        return $map;
    }

    /**
     * @return array<string, int>
     */
    private function loadResearchLevels(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT rspr_tech_key, rspr_level FROM research_progress WHERE rspr_user_id = :uid',
            [':uid' => $userId],
        );
        $levels = [];
        foreach ($rows as $r) {
            $levels[(string) $r['rspr_tech_key']] = (int) $r['rspr_level'];
        }
        return $levels;
    }

    private function hasCompletedMegaproject(int $userId, string $projectKey): bool
    {
        $row = $this->db->fetchOne(
            'SELECT mgpr_id FROM megaproject WHERE mgpr_owner_user_id = :uid AND mgpr_project_key = :pk AND mgpr_is_completed = 1 LIMIT 1',
            [':uid' => $userId, ':pk' => $projectKey],
        );
        return $row !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildSnapshot(int $settlementId, WorldClock $clock, int $now): array
    {
        $s = $this->db->fetchOne('SELECT * FROM settlement WHERE setl_id = :sid', [':sid' => $settlementId]);
        if ($s === null) {
            throw new DomainException('Settlement not found.', 'settlement_not_found', 404);
        }
        $scale = $this->ledger->scale();
        $stocks = $this->ledger->getSettlementStocks($settlementId);
        $resourcesOut = [];
        foreach ($stocks as $k => $v) {
            $resourcesOut[$k] = [
                'amount' => round($v['amount'] / $scale, 2),
                'cap' => round($v['cap'] / $scale, 2),
                'paused' => $v['paused'],
            ];
        }

        $buildings = $this->loadBuildingStates($settlementId);
        $queue = $this->db->fetchAll(
            "SELECT bdqu_id, bdqu_building_key, bdqu_target_level, bdqu_started_at, bdqu_finish_at
             FROM building_queue WHERE bdqu_settlement_id = :sid AND bdqu_status = 'queued' ORDER BY bdqu_finish_at ASC",
            [':sid' => $settlementId],
        );
        $troops = $this->db->fetchAll(
            'SELECT strp_unit_key, strp_available, strp_garrisoned FROM settlement_troop WHERE strp_settlement_id = :sid',
            [':sid' => $settlementId],
        );
        $infirmary = $this->db->fetchAll(
            'SELECT trinf_unit_key, trinf_count, trinf_recover_at FROM troop_infirmary WHERE trinf_settlement_id = :sid ORDER BY trinf_recover_at ASC',
            [':sid' => $settlementId],
        );

        return [
            'id' => (int) $s['setl_id'],
            'user_id' => (int) $s['setl_user_id'],
            'tile_id' => (int) $s['setl_tile_id'],
            'name' => (string) $s['setl_name'],
            'is_capital' => ((int) $s['setl_is_capital']) === 1,
            'population' => round(((int) $s['setl_population']) / $scale, 1),
            'housing_capacity' => $this->population->housingCapacity($buildings['house']['level'] ?? 0),
            'happiness' => (int) $s['setl_happiness'],
            'tax_rate' => (int) $s['setl_tax_rate'],
            'water_satisfaction' => (int) $s['setl_water_satisfaction'],
            'gold_pocket' => round(((int) $s['setl_gold_pocket']) / $scale, 2),
            'gold_vault' => round(((int) $s['setl_gold_vault']) / $scale, 2),
            'last_simulated_at' => (int) $s['setl_last_simulated_at'],
            'world_clock' => $clock->modifiersAt($now),
            'resources' => $resourcesOut,
            'buildings' => $buildings,
            'building_queue' => $queue,
            'troops' => $troops,
            'infirmary' => $infirmary,
        ];
    }
}
