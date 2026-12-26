<?php

declare(strict_types=1);

namespace Everrond;

/**
 * Zero-dependency PSR-4 autoloader fallback for shared hosting environments
 * where Composer vendor/ is not uploaded.
 */
final class Autoloader
{
    private const string PREFIX = 'Everrond\\';

    public static function register(): void
    {
        $composerAutoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (is_file($composerAutoload)) {
            require_once $composerAutoload;
            return;
        }

        spl_autoload_register(static function (string $class): void {
            if (!str_starts_with($class, self::PREFIX)) {
                return;
            }

            $relativeClass = substr($class, strlen(self::PREFIX));
            $file = __DIR__ . '/' . str_replace('\\', '/', $relativeClass) . '.php';

            if (is_file($file)) {
                require_once $file;
            }
        });
    }
}
