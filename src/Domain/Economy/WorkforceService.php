<?php

declare(strict_types=1);

namespace Everrond\Domain\Economy;

use Everrond\Config\GameRules;

/**
 * Computes automatic extraction workforce allocation driven by Wage % slider (0-150%),
 * building worker capacity per level, and max population share per extraction sector.
 *
 * Non-extraction buildings (Bakery, Blacksmith, Goldsmith, Pottery, Barracks) are always
 * productive and do not use worker sliders.
 */
final readonly class WorkforceService
{
    public function __construct(private GameRules $rules) {}

    /**
     * @param array<string, array{level: int, wage_percent: int}> $buildings
     * @return array{
     *     per_building: array<string, array{workers: int, capacity: int, fill_ratio: float, wage_gold_per_hour: float}>,
     *     total_employed: int,
     *     labor_force: int,
     *     unemployment_rate: float,
     *     total_wages_per_hour: float
     * }
     */
    public function calculate(float $population, array $buildings): array
    {
        $buildingDefs = $this->rules->mapSection('buildings');
        if ($population < 1.0) {
            $empty = [];
            foreach ($buildings as $key => $state) {
                $def = $buildingDefs[$key] ?? null;
                if ($def !== null && ((bool) ($def['is_extraction'] ?? false))) {
                    $workersPerLvl = is_int($def['workers_per_level'] ?? null) ? $def['workers_per_level'] : 40;
                    $empty[$key] = ['workers' => 0, 'capacity' => max(0, $state['level']) * $workersPerLvl, 'fill_ratio' => 0.0, 'wage_gold_per_hour' => 0.0];
                }
            }
            return [
                'per_building' => $empty,
                'total_employed' => 0,
                'labor_force' => 0,
                'unemployment_rate' => 0.0,
                'total_wages_per_hour' => 0.0,
            ];
        }

        $laborForce = max(1, (int) floor($population * 0.70)); // 70% of citizens are working-age

        $perBuilding = [];
        $totalRequested = 0;

        foreach ($buildings as $key => $state) {
            $def = $buildingDefs[$key] ?? null;
            if ($def === null || !((bool) ($def['is_extraction'] ?? false))) {
                continue;
            }
            $level = max(0, $state['level']);
            if ($level === 0) {
                $perBuilding[$key] = ['workers' => 0, 'capacity' => 0, 'fill_ratio' => 0.0, 'wage_gold_per_hour' => 0.0];
                continue;
            }

            $workersPerLvl = is_int($def['workers_per_level'] ?? null) ? $def['workers_per_level'] : 40;
            $maxPopShare = is_numeric($def['max_pop_share'] ?? null) ? (float) $def['max_pop_share'] : 0.20;
            $baseWage = is_numeric($def['base_wage_gold_per_worker_hour'] ?? null) ? (float) $def['base_wage_gold_per_worker_hour'] : 0.05;

            $wagePct = max(0, min(150, $state['wage_percent']));
            $buildingCap = $level * $workersPerLvl;
            $popSectorCap = (int) floor($population * $maxPopShare);
            $effectiveCap = min($buildingCap, $popSectorCap);

            // Wage % determines willingness to fill open slots (100% fills 100%, 50% fills 50%, >100% gives small productivity push capped at capacity)
            $willingness = min(1.0, $wagePct / 100.0);
            $desiredWorkers = (int) floor($effectiveCap * $willingness);
            $totalRequested += $desiredWorkers;

            $perBuilding[$key] = [
                'workers' => $desiredWorkers,
                'capacity' => $buildingCap,
                'fill_ratio' => $buildingCap > 0 ? ($desiredWorkers / $buildingCap) : 0.0,
                'wage_gold_per_hour' => $desiredWorkers * $baseWage * ($wagePct / 100.0),
            ];
        }

        // Normalize if combined sector requests exceed total working-age population
        $scale = $totalRequested > $laborForce ? ($laborForce / $totalRequested) : 1.0;
        $totalEmployed = 0;
        $totalWages = 0.0;

        foreach ($perBuilding as $key => $info) {
            $actualWorkers = (int) floor($info['workers'] * $scale);
            $capacity = $info['capacity'];
            $actualWage = $info['wage_gold_per_hour'] * $scale;

            $perBuilding[$key] = [
                'workers' => $actualWorkers,
                'capacity' => $capacity,
                'fill_ratio' => $capacity > 0 ? round($actualWorkers / $capacity, 4) : 0.0,
                'wage_gold_per_hour' => round($actualWage, 4),
            ];

            $totalEmployed += $actualWorkers;
            $totalWages += $actualWage;
        }

        $unemploymentRate = max(0.0, min(1.0, ($laborForce - $totalEmployed) / $laborForce));

        return [
            'per_building' => $perBuilding,
            'total_employed' => $totalEmployed,
            'labor_force' => $laborForce,
            'unemployment_rate' => round($unemploymentRate, 4),
            'total_wages_per_hour' => round($totalWages, 4),
        ];
    }
}
