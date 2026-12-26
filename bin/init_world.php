#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Autoloader.php';

use Everrond\Application\Container;
use Everrond\Autoloader;
use Everrond\Config\AppConfig;
use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Database\SchemaMigrator;

Autoloader::register();

$config = AppConfig::fromFile();
$rules = GameRules::load();
$db = Connection::fromConfig($config);

echo 'Applying database schema for driver: ' . $db->driver() . PHP_EOL;
$migrator = new SchemaMigrator($db);
$migrator->migrate();

$container = new Container($config, $rules, $db);
$seed = isset($argv[1]) && is_numeric($argv[1]) ? (int) $argv[1] : 20261226;
$width = isset($argv[2]) && is_numeric($argv[2]) ? (int) $argv[2] : null;
$height = isset($argv[3]) && is_numeric($argv[3]) ? (int) $argv[3] : null;

echo "Initializing persistent hex world (seed={$seed})..." . PHP_EOL;
$container->mapGenerator->initializeWorld($seed, $width, $height);

// Seed starter GM Quest (Legendary Smith -> Wall Level 2 -> 15m Church -> Finish)
$existingQuest = $db->fetchOne("SELECT qdef_id FROM quest_definition WHERE qdef_code = 'royal_chronicle_01'");
if ($existingQuest === null) {
    $steps = [
        ['type' => 'ruler_activity', 'activity' => 'visit_legendary_smith', 'label' => 'Visit the Legendary Smith'],
        ['type' => 'defense_level', 'defense_key' => 'stone_wall', 'min_level' => 2, 'label' => 'Build Stone Wall to Level 2'],
        ['type' => 'ruler_activity', 'activity' => 'visit_church', 'label' => 'Visit the Church (15 minutes)'],
        ['type' => 'complete_quest', 'label' => 'Complete the Royal Chronicle Quest'],
    ];
    $reward = ['gold' => 350, 'bread' => 200, 'swords' => 15, 'shields' => 15, 'tick_minutes' => 120];
    $db->execute(
        "INSERT INTO quest_definition (
            qdef_code, qdef_title_key, qdef_schedule_type, qdef_start_at, qdef_end_at,
            qdef_steps_json, qdef_reward_json, qdef_is_active
         ) VALUES (
            'royal_chronicle_01', 'quest.royal_chronicle_01', 'date_range', :start, :end,
            :steps, :reward, 1
         )",
        [
            ':start' => time() - 3600,
            ':end' => time() + (365 * 86400),
            ':steps' => json_encode($steps, JSON_THROW_ON_ERROR),
            ':reward' => json_encode($reward, JSON_THROW_ON_ERROR),
        ],
    );
}

echo 'World initialization complete!' . PHP_EOL;
