#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Kingdoms of Everrond - Multi-Player Balance & Stress Simulator.
 *
 * Simulates 100-200+ players across diverse activity & skill archetypes over N simulated days
 * (building, setting wages, trading, sending offline traders, expanding outposts, fighting,
 * spending tick banks, and joining factions) to detect economy inflation, snowballing,
 * late-starter catch-up balance, or performance bottlenecks before production launch.
 *
 * Usage:
 *   php bin/balance_sim.php --players=100 --days=30 --map-size=80 --seed=2026
 */

require_once dirname(__DIR__) . '/src/Autoloader.php';

use Everrond\Application\Container;
use Everrond\Autoloader;
use Everrond\Config\AppConfig;
use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Database\SchemaMigrator;
use Everrond\Domain\DomainException;

Autoloader::register();

$opts = getopt('', ['players::', 'days::', 'map-size::', 'seed::']);
$playerCount = is_string($opts['players'] ?? null) ? max(10, (int) $opts['players']) : 100;
$simDays = is_string($opts['days'] ?? null) ? max(3, (int) $opts['days']) : 21;
$mapSize = is_string($opts['map-size'] ?? null) ? max(40, (int) $opts['map-size']) : 70;
$seed = is_string($opts['seed'] ?? null) ? (int) $opts['seed'] : 20261226;

$startWall = microtime(true);
$simEpoch = 1767225600; // 2026-01-01 00:00:00 UTC

$config = new AppConfig([
    'app' => ['token_ttl_seconds' => 2592000, 'opportunistic_cron_enabled' => false],
    'database' => ['driver' => 'sqlite', 'sqlite_path' => ':memory:'],
    'translation' => ['provider' => 'none'],
    'mail' => ['enabled' => false],
    'media' => ['max_upload_bytes' => 524288, 'allowed_mime_types' => ['image/png']],
]);
$rules = GameRules::load();
$db = Connection::inMemorySqlite();
(new SchemaMigrator($db))->migrate();

$c = new Container($config, $rules, $db);
$c->mapGenerator->initializeWorld($seed, $mapSize, $mapSize, $simEpoch);
$clock = $c->worldClock();

mt_srand($seed);

/** @var list<array{user_id: int, settlement_id: int, archetype: string, joined_day: int}> $players */
$players = [];

$archetypes = [
    'casual_novice',
    'casual_novice',
    'casual_veteran',
    'casual_veteran',
    'active_trader',
    'active_raider',
    'inactive_sleeper',
];

$initialBatch = (int) floor($playerCount * 0.80);
$lateBatch = $playerCount - $initialBatch;

for ($i = 1; $i <= $initialBatch; $i++) {
    $arch = $archetypes[$i % count($archetypes)];
    $reg = $c->auth->register(
        username: sprintf('sim_p%03d', $i),
        password: 'SimPassword123!',
        clientIp: sprintf('10.0.%d.%d', (int) floor($i / 250), ($i % 250) + 1),
        now: $simEpoch,
    );
    $players[] = [
        'user_id' => $reg['user_id'],
        'settlement_id' => $reg['settlement_id'],
        'archetype' => $arch,
        'joined_day' => 0,
    ];
}

// Form one active 5-player faction among early players
$factionId = null;
if (count($players) >= 5) {
    $prop = $c->faction->proposeFaction($players[0]['user_id'], 'Iron Crown', 'ICRN', $simEpoch);
    $factionId = $prop['faction_id'];
    for ($k = 1; $k < 5; $k++) {
        $c->faction->joinFaction($players[$k]['user_id'], $factionId, $simEpoch);
    }
}

$stats = [
    'upgrades_queued' => 0,
    'troops_trained' => 0,
    'attacks_dispatched' => 0,
    'attacks_resolved' => 0,
    'outposts_claimed' => 0,
    'market_trades' => 0,
    'offline_traders_sent' => 0,
    'tick_bursts_used' => 0,
    'vault_deposits' => 0,
];

$lateJoinDay = max(2, (int) floor($simDays * 0.5));
$lateSpawned = false;

for ($day = 1; $day <= $simDays; $day++) {
    $now = $simEpoch + ($day * 86400);

    // Spawn late starters halfway through the simulation to test catch-up balance
    if (!$lateSpawned && $day === $lateJoinDay) {
        $lateSpawned = true;
        for ($j = 1; $j <= $lateBatch; $j++) {
            $idx = $initialBatch + $j;
            $reg = $c->auth->register(
                username: sprintf('sim_late%03d', $j),
                password: 'SimPassword123!',
                clientIp: sprintf('10.1.%d.%d', (int) floor($idx / 250), ($idx % 250) + 1),
                now: $now,
            );
            $players[] = [
                'user_id' => $reg['user_id'],
                'settlement_id' => $reg['settlement_id'],
                'archetype' => 'late_starter',
                'joined_day' => $day,
            ];
        }
    }

    // Resolve all due attacks & research up to current simulated day
    $resolved = $c->military->resolveDueAttacks($clock, $now);
    $stats['attacks_resolved'] += count($resolved);
    $c->research->completeDueResearch($now);

    foreach ($players as $p) {
        $uid = $p['user_id'];
        $sid = $p['settlement_id'];
        $arch = $p['archetype'];

        // Inactive sleepers stop logging in after day 1 so >= 7d offline trader mechanic activates
        if ($arch === 'inactive_sleeper' && $day >= 2) {
            continue;
        }

        // Casual players only log in every 2-3 days
        if ($arch === 'casual_novice' && ($day % 3) !== ($uid % 3)) {
            continue;
        }
        if ($arch === 'casual_veteran' && ($day % 2) !== ($uid % 2)) {
            continue;
        }

        // Simulate login absence tick accrual & update activity timestamp
        $acc = $db->fetchOne('SELECT usac_last_active_at FROM user_account WHERE usac_id = :uid', [':uid' => $uid]);
        if ($acc !== null) {
            $c->tickBank->creditOfflineAbsence($uid, (int) $acc['usac_last_active_at'], $now);
        }
        $db->execute('UPDATE user_account SET usac_last_active_at = :now WHERE usac_id = :uid', [':now' => $now, ':uid' => $uid]);

        $snap = $c->economy->simulateSettlement($sid, $clock, $now);

        // Experienced archetypes & late starters spend tick bank strategically
        if (in_array($arch, ['casual_veteran', 'late_starter', 'active_trader', 'active_raider'], true)) {
            $prof = $db->fetchOne('SELECT uspr_tick_minutes FROM user_profile WHERE uspr_user_id = :uid', [':uid' => $uid]);
            $ticks = $prof !== null ? (int) $prof['uspr_tick_minutes'] : 0;
            if ($ticks >= 120) {
                try {
                    $c->economy->applyProductionTickBurst($uid, $sid, min(360, $ticks), $clock, $now);
                    $stats['tick_bursts_used']++;
                } catch (DomainException) {
                }
            }
        }

        // Building upgrades (always build first House immediately so settlers arrive!)
        $houseLvl = (int) ($snap['buildings']['house']['level'] ?? 0);
        $buildOrder = ['house', 'farm', 'well', 'bakery', 'warehouse', 'forestry', 'quarry', 'iron_mine', 'vault', 'church', 'blacksmith', 'gold_mine', 'pottery'];
        $pick = $houseLvl < 1 ? 'house' : $buildOrder[($day + $uid) % count($buildOrder)];
        try {
            $c->buildingQueue->enqueueUpgrade($uid, $sid, $pick, $clock, $now);
            $stats['upgrades_queued']++;
        } catch (DomainException) {
        }

        // Vault protection for savvy players
        if ($arch !== 'casual_novice' && $snap['gold_pocket'] > 120) {
            try {
                $c->vault->depositFromPocket($uid, $sid, $snap['gold_pocket'] * 0.6);
                $stats['vault_deposits']++;
            } catch (DomainException) {
            }
        }

        // Adjacent outpost claiming
        if (in_array($arch, ['active_raider', 'casual_veteran', 'late_starter'], true) && ($day % 4) === 0) {
            $myTile = $db->fetchOne('SELECT mpti_q, mpti_r FROM map_tile WHERE mpti_owner_user_id = :uid LIMIT 1', [':uid' => $uid]);
            if ($myTile !== null) {
                $adj = $db->fetchOne(
                    "SELECT mpti_id FROM map_tile
                     WHERE mpti_owner_user_id IS NULL
                       AND mpti_terrain NOT IN ('sea', 'border_mountain')
                       AND ABS(mpti_q - :q) <= 1 AND ABS(mpti_r - :r) <= 1
                     LIMIT 1",
                    [':q' => (int) $myTile['mpti_q'], ':r' => (int) $myTile['mpti_r']],
                );
                if ($adj !== null) {
                    try {
                        $c->territory->claimAdjacentTile($uid, (int) $adj['mpti_id'], 'outpost', $now);
                        $stats['outposts_claimed']++;
                    } catch (DomainException) {
                    }
                }
            }
        }

        // Recruitment & Raiding
        if (in_array($arch, ['active_raider', 'casual_veteran'], true)) {
            try {
                $c->military->trainTroops($uid, $sid, 'peasant_militia', 5);
                $stats['troops_trained'] += 5;
            } catch (DomainException) {
            }

            if ($arch === 'active_raider' && ($day % 3) === 0) {
                $target = $players[($uid + $day) % count($players)];
                if ($target['user_id'] !== $uid) {
                    $tTile = $db->fetchOne('SELECT setl_tile_id FROM settlement WHERE setl_id = :sid', [':sid' => $target['settlement_id']]);
                    if ($tTile !== null) {
                        try {
                            $c->military->dispatchAttack($uid, $sid, (int) $tTile['setl_tile_id'], ['peasant_militia' => 5], $clock, $now);
                            $stats['attacks_dispatched']++;
                        } catch (DomainException) {
                        }
                    }
                }
            }
        }

        // Market trading & Offline Trader expeditions (>= 7d sleepers)
        if ($arch === 'active_trader') {
            try {
                $bounds = $c->market->priceBounds('grain', $now);
                $offer = $c->market->createOffer($uid, $sid, 'grain', 20, $bounds['avg'], 'trade', $now);
                // Another player buys it
                $buyer = $players[($uid + 1) % count($players)];
                if ($buyer['user_id'] !== $uid) {
                    $c->market->acceptOffer($buyer['user_id'], $buyer['settlement_id'], (int) $offer['offer_id'], $now);
                    $stats['market_trades']++;
                }
            } catch (DomainException) {
            }

            if ($day >= 9) {
                $sleeper = $db->fetchOne(
                    'SELECT usac_id FROM user_account WHERE usac_id <> :uid AND usac_last_active_at <= :cut LIMIT 1',
                    [':uid' => $uid, ':cut' => $now - (7 * 86400)],
                );
                if ($sleeper !== null) {
                    try {
                        $c->offlineTrader->sendTraderToOfflinePlayer($uid, $sid, (int) $sleeper['usac_id'], $clock, $now);
                        $stats['offline_traders_sent']++;
                    } catch (DomainException) {
                    }
                }
            }
        }
    }
}

$finalNow = $simEpoch + ($simDays * 86400);
$c->military->resolveDueAttacks($clock, $finalNow);
$c->ranking->recomputeRankings($clock, $finalNow);
$board = $c->ranking->getLeaderboard($playerCount);

$scores = array_map(static fn(array $r): int => (int) $r['rksn_total_score'], $board);
sort($scores);
$n = count($scores);
$median = $n > 0 ? $scores[(int) floor($n / 2)] : 0;
$topScore = $n > 0 ? $scores[$n - 1] : 0;

// Compute Gini coefficient of total score to quantify inequality
$giniNumerator = 0.0;
$scoreSum = (float) array_sum($scores);
for ($i = 0; $i < $n; $i++) {
    $giniNumerator += (2 * ($i + 1) - $n - 1) * $scores[$i];
}
$gini = ($n > 0 && $scoreSum > 0.0) ? round($giniNumerator / ($n * $scoreSum), 4) : 0.0;

// Average score per archetype
$byArch = [];
$archMap = [];
foreach ($players as $p) {
    $archMap[$p['user_id']] = $p['archetype'];
}
foreach ($board as $row) {
    $arch = $archMap[(int) $row['rksn_user_id']] ?? 'unknown';
    $byArch[$arch][] = (int) $row['rksn_total_score'];
}
$archetypeAverages = [];
foreach ($byArch as $arch => $vals) {
    $archetypeAverages[$arch] = [
        'count' => count($vals),
        'avg_score' => round(array_sum($vals) / max(1, count($vals)), 1),
        'max_score' => max($vals),
    ];
}

$lateAvg = $archetypeAverages['late_starter']['avg_score'] ?? 0.0;
$catchupRatio = $median > 0 ? round($lateAvg / $median, 3) : 0.0;

$elapsedSec = round(microtime(true) - $startWall, 3);

$warnings = [];
if ($gini > 0.45) {
    $warnings[] = 'High score inequality (Gini > 0.45): consider tightening snowballing or increasing upkeep.';
}
if ($lateBatch > 0 && $catchupRatio < 0.55) {
    $warnings[] = 'Late starters lag behind median (<55%): consider boosting late_starter_minutes_per_world_day.';
}
if ($lateBatch > 0 && $catchupRatio > 1.15) {
    $warnings[] = 'Late starters overtake early median (>115%): consider lowering late_starter_max_minutes.';
}

$report = [
    'simulation' => [
        'players' => $playerCount,
        'simulated_days' => $simDays,
        'map_size' => $mapSize . 'x' . $mapSize,
        'wall_time_seconds' => $elapsedSec,
    ],
    'activity_totals' => $stats,
    'balance_metrics' => [
        'top_score' => $topScore,
        'median_score' => $median,
        'gini_coefficient' => $gini,
        'late_starter_vs_median_ratio' => $catchupRatio,
        'archetype_averages' => $archetypeAverages,
    ],
    'balance_warnings' => $warnings,
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
