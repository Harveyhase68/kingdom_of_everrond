<?php

declare(strict_types=1);

namespace Everrond\Database;

use Everrond\Config\AppConfig;
use PDO;
use PDOStatement;
use RuntimeException;

/**
 * Portable PDO database connection supporting MySQL, PostgreSQL, and SQLite.
 */
final class Connection
{
    private PDO $pdo;
    private string $driver;

    public function __construct(PDO $pdo, string $driver)
    {
        $this->pdo = $pdo;
        $this->driver = $driver;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }

    public static function fromConfig(AppConfig $config): self
    {
        $driver = strtolower($config->getString('database', 'driver', 'mysql'));

        if ($driver === 'sqlite') {
            $path = $config->getString('database', 'sqlite_path', ':memory:');
            if ($path !== ':memory:') {
                $dir = dirname($path);
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
            }
            $pdo = new PDO('sqlite:' . $path);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            return new self($pdo, 'sqlite');
        }

        $host = $config->getString('database', 'host', '127.0.0.1');
        $port = $config->getInt('database', 'port', $driver === 'pgsql' ? 5432 : 3306);
        $database = $config->getString('database', 'database', 'everrond');
        $username = $config->getString('database', 'username', '');
        $password = $config->getString('database', 'password', '');

        if ($driver === 'pgsql') {
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $database);
            $pdo = new PDO($dsn, $username, $password);
            return new self($pdo, 'pgsql');
        }

        if ($driver === 'mysql') {
            $charset = $config->getString('database', 'charset', 'utf8mb4');
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);
            $pdo = new PDO($dsn, $username, $password);
            return new self($pdo, 'mysql');
        }

        throw new RuntimeException('Unsupported database driver: ' . $driver);
    }

    public static function inMemorySqlite(): self
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('PRAGMA foreign_keys = ON;');
        return new self($pdo, 'sqlite');
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->execute($sql, $params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->execute($sql, $params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Executes a callable inside a database transaction (supporting nested calls cleanly).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $callback();
        }

        $this->pdo->beginTransaction();
        try {
            $result = $callback();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Returns SQL FOR UPDATE suffix on engines that support row-level locking.
     */
    public function forUpdateSuffix(): string
    {
        return $this->driver === 'sqlite' ? '' : ' FOR UPDATE';
    }
}
