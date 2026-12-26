<?php

declare(strict_types=1);

namespace Everrond\Tests;

use Everrond\Application\Container;
use Everrond\Config\AppConfig;
use Everrond\Config\GameRules;
use Everrond\Database\Connection;
use Everrond\Database\SchemaMigrator;

/**
 * Shared test harness creating an isolated in-memory SQLite Everrond instance.
 */
final class TestHarness
{
    public static function boot(int $mapSize = 36, int $epoch = 1767225600): Container
    {
        $config = new AppConfig([
            'app' => [
                'token_ttl_seconds' => 86400,
                'opportunistic_cron_enabled' => false,
            ],
            'database' => ['driver' => 'sqlite', 'sqlite_path' => ':memory:'],
            'translation' => ['provider' => 'none'],
            'mail' => ['enabled' => false],
            'media' => ['max_upload_bytes' => 524288, 'allowed_mime_types' => ['image/png', 'image/jpeg', 'image/webp']],
        ]);
        $rules = GameRules::load();
        $db = Connection::inMemorySqlite();
        (new SchemaMigrator($db))->migrate();

        $container = new Container($config, $rules, $db);
        $container->mapGenerator->initializeWorld(20261226, $mapSize, $mapSize, $epoch);
        return $container;
    }
}
