<?php

declare(strict_types=1);

/**
 * Kingdoms of Everrond - Runtime Configuration Template.
 *
 * Copy this file to config/app.php and configure your environment credentials.
 * Keep config/app.php out of version control.
 */
return [
    'app' => [
        'name' => 'Kingdoms of Everrond',
        'domain' => 'everrond.com',
        'base_url' => 'https://everrond.com',
        'default_locale' => 'en',
        'debug' => false,
        'token_ttl_seconds' => 2592000, // 30 days
        'opportunistic_cron_enabled' => true,
        'opportunistic_cron_interval_seconds' => 60,
        'ranking_interval_seconds' => 21600, // 6 hours
    ],
    'database' => [
        // Supported drivers: 'mysql', 'pgsql', 'sqlite'
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'everrond',
        'username' => 'everrond_user',
        'password' => 'change-me-strong-password',
        'charset' => 'utf8mb4',
        // Used only when driver === 'sqlite'
        'sqlite_path' => __DIR__ . '/../var/everrond.sqlite',
    ],
    'translation' => [
        // Supported providers: 'none', 'libretranslate', 'deepl'
        'provider' => 'none',
        'endpoint' => 'https://libretranslate.com/translate',
        'api_key' => '',
        'max_chars_per_message' => 2000,
        'daily_user_limit' => 50,
    ],
    'mail' => [
        'enabled' => false,
        'from_address' => 'noreply@everrond.com',
        'from_name' => 'Kingdoms of Everrond',
        'offline_reminder_days' => 7,
    ],
    'media' => [
        'max_upload_bytes' => 524288, // 512 KB
        'allowed_mime_types' => ['image/png', 'image/jpeg', 'image/webp'],
    ],
];
