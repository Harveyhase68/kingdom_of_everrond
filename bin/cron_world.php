#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Pure PHP World Scheduler Cronjob (recommended: run every 1-5 minutes via crontab).
 * Processes arrived combat marches in strict arrival order and completes due research.
 */

require_once dirname(__DIR__) . '/src/Autoloader.php';

use Everrond\Application\Container;
use Everrond\Autoloader;
use Everrond\Config\AppConfig;
use Everrond\Config\GameRules;
use Everrond\Database\Connection;

Autoloader::register();

$config = AppConfig::fromFile();
$rules = GameRules::load();
$db = Connection::fromConfig($config);
$container = new Container($config, $rules, $db);

$now = time();
$clock = $container->worldClock();

$reports = $container->military->resolveDueAttacks($clock, $now);
$researchDone = $container->research->completeDueResearch($now);
$rulerDone = $container->territory->completeDueRulerTasks($now);
$db->execute('UPDATE world_state SET wrst_last_cron_at = :now WHERE wrst_id = 1', [':now' => $now]);

echo json_encode([
    'timestamp' => $now,
    'attacks_resolved' => count($reports),
    'research_completed' => $researchDone,
    'ruler_tasks_completed' => $rulerDone,
], JSON_THROW_ON_ERROR) . PHP_EOL;
