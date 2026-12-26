<?php

declare(strict_types=1);

namespace Everrond\Config;

use RuntimeException;

/**
 * Typed wrapper around runtime application configuration.
 */
final readonly class AppConfig
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(private array $raw) {}

    public static function fromFile(?string $path = null): self
    {
        $resolved = $path ?? dirname(__DIR__, 2) . '/config/app.php';
        if (!is_file($resolved)) {
            $resolved = dirname(__DIR__, 2) . '/config/app.example.php';
        }
        if (!is_file($resolved)) {
            throw new RuntimeException('Configuration file not found: ' . $resolved);
        }

        $loaded = require $resolved;
        if (!is_array($loaded)) {
            throw new RuntimeException('Configuration file must return an array.');
        }

        return new self($loaded);
    }

    public function getString(string $section, string $key, string $default = ''): string
    {
        $value = $this->getRaw($section, $key);
        return is_string($value) ? $value : $default;
    }

    public function getInt(string $section, string $key, int $default = 0): int
    {
        $value = $this->getRaw($section, $key);
        return is_int($value) ? $value : $default;
    }

    public function getBool(string $section, string $key, bool $default = false): bool
    {
        $value = $this->getRaw($section, $key);
        return is_bool($value) ? $value : $default;
    }

    /**
     * @return list<string>
     */
    public function getStringList(string $section, string $key): array
    {
        $value = $this->getRaw($section, $key);
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }
        return $result;
    }

    private function getRaw(string $section, string $key): mixed
    {
        $sec = $this->raw[$section] ?? null;
        if (!is_array($sec)) {
            return null;
        }
        return $sec[$key] ?? null;
    }
}
