<?php

declare(strict_types=1);

namespace Everrond\Database;

use RuntimeException;

/**
 * Applies the matching dialect schema file (MySQL, PostgreSQL, or SQLite).
 */
final readonly class SchemaMigrator
{
    public function __construct(private Connection $db) {}

    public function migrate(?string $databaseDir = null): void
    {
        $dir = $databaseDir ?? dirname(__DIR__, 2) . '/database';
        $file = match ($this->db->driver()) {
            'mysql' => $dir . '/schema.mysql.sql',
            'pgsql' => $dir . '/schema.pgsql.sql',
            'sqlite' => $dir . '/schema.sqlite.sql',
            default => throw new RuntimeException('Unknown driver: ' . $this->db->driver()),
        };

        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException('Unable to read schema file: ' . $file);
        }

        $statements = array_filter(
            array_map('trim', explode(';', $sql)),
            static fn(string $stmt): bool => $stmt !== '' && !str_starts_with($stmt, '--'),
        );

        foreach ($statements as $statement) {
            $lines = array_filter(
                explode("\n", $statement),
                static fn(string $line): bool => !str_starts_with(trim($line), '--'),
            );
            $clean = trim(implode("\n", $lines));
            if ($clean !== '') {
                $this->db->pdo()->exec($clean);
            }
        }
    }
}
