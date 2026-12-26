<?php

declare(strict_types=1);

namespace Everrond\Config;

use RuntimeException;

/**
 * Loads and exposes the declarative config/game_rules.json single source of truth.
 */
final readonly class GameRules
{
    /**
     * @param array<string, mixed> $rules
     */
    public function __construct(private array $rules) {}

    public static function load(?string $path = null): self
    {
        $resolved = $path ?? dirname(__DIR__, 2) . '/config/game_rules.json';
        $content = file_get_contents($resolved);
        if ($content === false) {
            throw new RuntimeException('Unable to read game rules: ' . $resolved);
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON in game rules: ' . $resolved);
        }

        return new self($decoded);
    }

    public function scaleFactor(): int
    {
        $val = $this->rules['scale_factor'] ?? 1000;
        return is_int($val) ? $val : 1000;
    }

    /**
     * @return array<string, mixed>
     */
    public function section(string $key): array
    {
        $val = $this->rules[$key] ?? [];
        return is_array($val) ? $val : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function mapSection(string $key): array
    {
        $section = $this->section($key);
        $out = [];
        foreach ($section as $k => $v) {
            if (is_array($v)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->rules;
    }
}
