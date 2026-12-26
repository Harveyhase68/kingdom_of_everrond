<?php

declare(strict_types=1);

namespace Everrond\Domain\Economy;

use Everrond\Config\GameRules;

/**
 * Models the settlement water infrastructure (Rivers, Wells, Aqueducts, Great Irrigation, Weather/Drought).
 * Computes water supply rate, field yield factor, and city water satisfaction (rebellion risk if dry).
 */
final readonly class WaterSystem
{
    public function __construct(private GameRules $rules) {}

    /**
     * @return array{supply_per_hour: float, demand_per_hour: float, satisfaction_percent: int, crop_water_factor: float, rebellion_risk: bool}
     */
    public function evaluate(
        float $population,
        int $wellLevel,
        int $aqueductLevel,
        int $farmLevel,
        int $irrigationResearchLevel,
        bool $hasGreatIrrigation,
        float $territoryWaterBonus,
        bool $hasRiver,
        float $weatherWaterMult,
        float $storedWater,
    ): array {
        $buildings = $this->rules->mapSection('buildings');
        $wellOut = is_numeric($buildings['well']['water_output_per_hour'] ?? null) ? (float) $buildings['well']['water_output_per_hour'] : 45.0;
        $aqOut = is_numeric($buildings['aqueduct']['water_output_per_hour'] ?? null) ? (float) $buildings['aqueduct']['water_output_per_hour'] : 160.0;

        $popCfg = $this->rules->section('population');
        $waterPerCitizen = is_numeric($popCfg['water_per_citizen_hour'] ?? null) ? (float) $popCfg['water_per_citizen_hour'] : 0.08;

        $riverBase = $hasRiver ? 35.0 : 12.0;
        $rawSupply = ($riverBase * $territoryWaterBonus) + ($wellLevel * $wellOut) + ($aqueductLevel * $aqOut);

        $researchBonus = 1.0 + max(0, $irrigationResearchLevel - 1) * 0.10;
        $megaprojectBonus = $hasGreatIrrigation ? 1.35 : 1.0;

        $supplyPerHour = $rawSupply * $researchBonus * $megaprojectBonus * $weatherWaterMult;

        $cityDemand = max(1.0, $population * $waterPerCitizen);
        $farmDemand = $farmLevel * 12.0;
        $totalDemand = $cityDemand + $farmDemand;

        // Stored water buffers short droughts
        $effectiveSupply = $supplyPerHour + ($storedWater * 0.10);
        $ratio = $totalDemand > 0.0 ? min(1.0, $effectiveSupply / $totalDemand) : 1.0;
        $satisfaction = (int) round($ratio * 100.0);

        // Fields lose yield proportionally when water falls below 100%
        $cropFactor = max(0.25, $ratio);
        $rebellionRisk = $satisfaction < 45;

        return [
            'supply_per_hour' => round($supplyPerHour, 3),
            'demand_per_hour' => round($totalDemand, 3),
            'satisfaction_percent' => $satisfaction,
            'crop_water_factor' => round($cropFactor, 3),
            'rebellion_risk' => $rebellionRisk,
        ];
    }
}
