<?php

declare(strict_types=1);

namespace Everrond\Domain\Population;

use Everrond\Config\GameRules;

/**
 * Computes settlement happiness (0..100) and gradual population growth/immigration
 * with a depopulation protection floor so casual players never lose their settlement while offline.
 *
 * Citizens only begin arriving once at least one House (level >= 1) has been built.
 */
final readonly class PopulationService
{
    public function __construct(private GameRules $rules) {}

    public function housingCapacity(int $houseLevel): int
    {
        if ($houseLevel <= 0) {
            return 0;
        }
        $buildings = $this->rules->mapSection('buildings');
        $perLvl = is_int($buildings['house']['housing_per_level'] ?? null) ? $buildings['house']['housing_per_level'] : 150;
        return $houseLevel * $perLvl;
    }

    /**
     * Evaluates happiness from food, water, church level, tax rate, unemployment, and luxury goods.
     * War and overcrowding are intentionally excluded per design specification.
     */
    public function calculateHappiness(
        float $foodSatisfaction,
        int $waterSatisfactionPercent,
        int $churchLevel,
        int $taxRate,
        float $unemploymentRate,
        float $potteryStock,
        float $jewelryStock,
    ): int {
        $buildings = $this->rules->mapSection('buildings');
        $churchPerLvl = is_numeric($buildings['church']['happiness_per_level'] ?? null)
            ? (float) $buildings['church']['happiness_per_level']
            : 4.5;

        // Base happiness = 55
        $score = 55.0;

        // Food satisfaction (0..1 -> -28 to +15)
        $score += ($foodSatisfaction >= 0.8)
            ? 15.0 * min(1.0, $foodSatisfaction)
            : -28.0 * (1.0 - max(0.0, $foodSatisfaction));

        // Water satisfaction (0..100 -> severe drop when dry, rebellion risk below 45%)
        if ($waterSatisfactionPercent >= 80) {
            $score += 10.0;
        } elseif ($waterSatisfactionPercent >= 45) {
            $score -= (80 - $waterSatisfactionPercent) * 0.4;
        } else {
            $score -= 14.0 + ((45 - $waterSatisfactionPercent) * 0.9);
        }

        // Church bonus (diminishing returns above level 10)
        $score += min(28.0, $churchLevel * $churchPerLvl);

        // Tax rate impact (10% neutral; lower boosts, higher penalizes)
        $score += (10 - $taxRate) * 1.1;

        // Unemployment penalty (if > 25% of working-age population is idle)
        if ($unemploymentRate > 0.25) {
            $score -= ($unemploymentRate - 0.25) * 32.0;
        }

        // Luxury goods bonus (Pottery & Jewelry purchased by citizens)
        if ($potteryStock > 1.0) {
            $score += 4.0;
        }
        if ($jewelryStock > 0.5) {
            $score += 6.0;
        }

        return max(0, min(100, (int) round($score)));
    }

    /**
     * Advances population gradually over $hours via immigration + natural birthrate,
     * bounded above by housing capacity and below by the depopulation protection floor.
     */
    public function simulateGrowth(
        float $currentPopulation,
        int $housingCapacity,
        int $happiness,
        int $techTotalLevel,
        string $rankKey,
        float $hours,
    ): float {
        if ($hours <= 0.0) {
            return $currentPopulation;
        }
        if ($housingCapacity <= 0) {
            return $currentPopulation;
        }

        $popCfg = $this->rules->section('population');
        $floor = is_numeric($popCfg['depopulation_floor'] ?? null) ? (float) $popCfg['depopulation_floor'] : 30.0;

        $rankBonus = $this->rankPopulationBonus($rankKey);
        $techBonus = min(0.40, max(0, $techTotalLevel - 1) * 0.03);

        // Net hourly rate based on happiness (brisk early settlement immigration once first house exists)
        if ($happiness >= 45) {
            $earlySettlementBoost = $currentPopulation < 40.0 ? 0.14 : 0.04;
            $baseHourlyRate = (($happiness - 45) / 55.0) * $earlySettlementBoost;
            $effectiveRate = $baseHourlyRate * (1.0 + $rankBonus + $techBonus);
            $headroom = max(0.0, $housingCapacity - $currentPopulation);
            $growth = $headroom * (1.0 - exp(-$effectiveRate * $hours));
            return min((float) $housingCapacity, $currentPopulation + $growth);
        }

        // Gentle emigration if very unhappy, strictly protected by depopulation floor (once reached)
        $activeFloor = min($floor, $currentPopulation);
        $declineRate = ((45 - $happiness) / 45.0) * 0.012;
        $remainingAboveFloor = max(0.0, $currentPopulation - $activeFloor);
        $nextPop = $activeFloor + ($remainingAboveFloor * exp(-$declineRate * $hours));
        return max($activeFloor, $nextPop);
    }

    public function resolveRankKey(int $score): string
    {
        $ranks = $this->rules->section('ranks');
        $resolved = 'mayor';
        foreach ($ranks as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $min = is_int($entry['min_score'] ?? null) ? $entry['min_score'] : 0;
            $key = is_string($entry['key'] ?? null) ? $entry['key'] : 'mayor';
            if ($score >= $min) {
                $resolved = $key;
            }
        }
        return $resolved;
    }

    private function rankPopulationBonus(string $rankKey): float
    {
        $ranks = $this->rules->section('ranks');
        foreach ($ranks as $entry) {
            if (is_array($entry) && ($entry['key'] ?? null) === $rankKey) {
                return is_numeric($entry['pop_growth_bonus'] ?? null) ? (float) $entry['pop_growth_bonus'] : 0.0;
            }
        }
        return 0.0;
    }
}
