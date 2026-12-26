<?php

declare(strict_types=1);

namespace Everrond\Domain\Time;

use Everrond\Config\GameRules;

/**
 * Deterministic global world clock computing seasons and regional/world weather
 * purely from (worldEpoch, worldSeed, timestamp) so lazy offline simulation is exact.
 */
final readonly class WorldClock
{
    /** @var list<string> */
    private const array SEASON_ORDER = ['spring', 'summer', 'autumn', 'winter'];

    public function __construct(
        private GameRules $rules,
        private int $worldEpoch,
        private int $worldSeed,
    ) {}

    public function worldAgeDays(int $timestamp): int
    {
        return max(0, (int) floor(($timestamp - $this->worldEpoch) / 86400));
    }

    public function seasonAt(int $timestamp): string
    {
        $timeCfg = $this->rules->section('time');
        $seasonDays = is_int($timeCfg['season_days'] ?? null) ? $timeCfg['season_days'] : 7;
        $seasonSeconds = max(86400, $seasonDays * 86400);
        $elapsed = max(0, $timestamp - $this->worldEpoch);
        $index = ((int) floor($elapsed / $seasonSeconds)) % 4;
        return self::SEASON_ORDER[$index];
    }

    /**
     * Deterministic weather window (changes every 6 real hours).
     * Snow only appears in winter or autumn; drought does not appear in winter.
     */
    public function weatherAt(int $timestamp): string
    {
        $season = $this->seasonAt($timestamp);
        $windowIndex = (int) floor(max(0, $timestamp - $this->worldEpoch) / 21600);
        $hash = crc32($this->worldSeed . ':' . $windowIndex . ':' . $season);
        $roll = ($hash & 0x7fffffff) % 100;

        $timeCfg = $this->rules->section('time');
        $weatherMap = is_array($timeCfg['weather'] ?? null) ? $timeCfg['weather'] : [];

        $candidates = [];
        $totalWeight = 0;
        foreach ($weatherMap as $key => $cfg) {
            if (!is_string($key) || !is_array($cfg)) {
                continue;
            }
            if ($key === 'snow' && !in_array($season, ['winter', 'autumn'], true)) {
                continue;
            }
            if ($key === 'drought' && $season === 'winter') {
                continue;
            }
            $weight = is_int($cfg['weight'] ?? null) ? $cfg['weight'] : 1;
            if ($key === 'snow' && $season === 'winter') {
                $weight = 22;
            }
            if ($key === 'drought' && $season === 'summer') {
                $weight = 16;
            }
            $candidates[$key] = $weight;
            $totalWeight += $weight;
        }

        if ($totalWeight <= 0) {
            return 'clear';
        }

        $scaledRoll = $roll % $totalWeight;
        $cursor = 0;
        foreach ($candidates as $weather => $weight) {
            $cursor += $weight;
            if ($scaledRoll < $cursor) {
                return $weather;
            }
        }

        return 'clear';
    }

    /**
     * Returns combined season + weather multipliers at a given timestamp.
     *
     * @return array{season: string, weather: string, crop_mult: float, water_mult: float, food_consumption_mult: float, build_mult: float, march_mult: float}
     */
    public function modifiersAt(int $timestamp): array
    {
        $season = $this->seasonAt($timestamp);
        $weather = $this->weatherAt($timestamp);

        $timeCfg = $this->rules->section('time');
        $seasons = is_array($timeCfg['seasons'] ?? null) ? $timeCfg['seasons'] : [];
        $weathers = is_array($timeCfg['weather'] ?? null) ? $timeCfg['weather'] : [];

        $sCfg = is_array($seasons[$season] ?? null) ? $seasons[$season] : [];
        $wCfg = is_array($weathers[$weather] ?? null) ? $weathers[$weather] : [];

        $f = static fn(array $arr, string $k, float $def): float => is_numeric($arr[$k] ?? null) ? (float) $arr[$k] : $def;

        return [
            'season' => $season,
            'weather' => $weather,
            'crop_mult' => $f($sCfg, 'crop_mult', 1.0) * $f($wCfg, 'crop_mult', 1.0),
            'water_mult' => $f($sCfg, 'water_mult', 1.0) * $f($wCfg, 'water_mult', 1.0),
            'food_consumption_mult' => $f($sCfg, 'food_consumption_mult', 1.0),
            'build_mult' => $f($sCfg, 'build_mult', 1.0) * $f($wCfg, 'build_mult', 1.0),
            'march_mult' => $f($sCfg, 'march_mult', 1.0) * $f($wCfg, 'march_mult', 1.0),
        ];
    }

    /**
     * Returns all 6-hour weather/season boundary timestamps strictly inside ($from, $to).
     * Caps boundaries to 60 samples when offline spans very long periods for O(1) lazy performance.
     *
     * @return list<int>
     */
    public function segmentBoundaries(int $from, int $to): array
    {
        if ($to <= $from) {
            return [];
        }

        $span = $to - $from;
        $step = 21600; // 6 hours
        if ($span > $step * 48) {
            $step = (int) ceil($span / 48);
        }

        $boundaries = [];
        $next = $from + $step;
        while ($next < $to) {
            $boundaries[] = $next;
            $next += $step;
        }

        return $boundaries;
    }
}
