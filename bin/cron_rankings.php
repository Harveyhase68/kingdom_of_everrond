#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Pure PHP Rankings & Offline-Reminder Cronjob (recommended: every 6 hours via crontab).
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

$result = $container->ranking->recomputeRankings($container->worldClock(), time());

echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
