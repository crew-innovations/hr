<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;
use Throwable;

/**
 * Thin PDO wrapper. Every query goes through prepared statements; identifiers
 * (table/column names) are only ever taken from code, never from user input.
 */
final class Database
{
    private PDO $pdo;
    private int $transactionDepth = 0;
    /** @var array<string,mixed>|null connection settings, kept so a dropped connection can be reopened */
    private ?array $config = null;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /** @param array<string,mixed> $config */
    public static function connect(array $config): self
    {
        $db = new self(self::open($config));
        $db->config = $config;
        return $db;
    }

    /** @param array<string,mixed> $config */
    private static function open(array $config): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['host'],
            (int) ($config['port'] ?? 3306),
            $config['database']
        );
        $pdo = new PDO($dsn, (string) $config['username'], (string) $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $timezone = (new \DateTimeImmutable('now'))->format('P');
        $pdo->exec("SET time_zone = '" . $timezone . "', sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
        return $pdo;
    }

    /**
     * True for "MySQL server has gone away" (2006) and "Lost connection" (2013). Shared hosts
     * close idle connections quickly, e.g. while a request waits on Google Drive or runs the
     * post-response scheduler, so the next query on that connection fails.
     */
    private static function isConnectionLost(\PDOException $e): bool
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        return in_array($code, [2006, 2013], true)
            || str_contains($e->getMessage(), 'server has gone away')
            || str_contains($e->getMessage(), 'Lost connection to MySQL');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<int|string,mixed> $params */
    public function query(string $sql, array $params = []): PDOStatement
    {
        try {
            return $this->run($sql, $params);
        } catch (\PDOException $e) {
            // Reconnect once and retry, but never inside a transaction (its work is already lost).
            if ($this->config === null || $this->transactionDepth > 0 || !self::isConnectionLost($e)) {
                throw $e;
            }
            $this->pdo = self::open($this->config);
            return $this->run($sql, $params);
        }
    }

    /** @param array<int|string,mixed> $params */
    private function run(string $sql, array $params): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** @return array<string,mixed>|null */
    public function fetch(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** @return list<mixed> */
    public function fetchColumn(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @param array<string,mixed> $data */
    public function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            implode(', ', array_map(fn ($c) => "`$c`", $columns)),
            implode(', ', array_map(fn ($c) => ':' . $c, $columns))
        );
        $this->query($sql, $data);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $where column => value equality conditions
     */
    public function update(string $table, array $data, array $where): int
    {
        $set = [];
        $params = [];
        foreach ($data as $column => $value) {
            $set[] = "`$column` = :set_$column";
            $params["set_$column"] = $value;
        }
        $conditions = [];
        foreach ($where as $column => $value) {
            $conditions[] = "`$column` = :where_$column";
            $params["where_$column"] = $value;
        }
        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(', ', $set), implode(' AND ', $conditions));
        return $this->query($sql, $params)->rowCount();
    }

    /** @param array<string,mixed> $where */
    public function delete(string $table, array $where): int
    {
        $conditions = [];
        foreach ($where as $column => $value) {
            $conditions[] = "`$column` = :$column";
        }
        return $this->query(sprintf('DELETE FROM `%s` WHERE %s', $table, implode(' AND ', $conditions)), $where)->rowCount();
    }

    /**
     * Runs $callback inside a transaction. Nested calls join the outer
     * transaction; any exception rolls back everything.
     *
     * @template T
     * @param callable(self):T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $outer = $this->transactionDepth === 0;
        if ($outer) {
            try {
                $this->pdo->beginTransaction();
            } catch (\PDOException $e) {
                if ($this->config === null || !self::isConnectionLost($e)) {
                    throw $e;
                }
                $this->pdo = self::open($this->config);
                $this->pdo->beginTransaction();
            }
        }
        $this->transactionDepth++;
        try {
            $result = $callback($this);
            $this->transactionDepth--;
            if ($outer) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            $this->transactionDepth--;
            if ($outer && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Builds "IN (:p0, :p1...)" placeholders for a list of values.
     *
     * @param list<mixed> $values
     * @return array{0:string,1:array<string,mixed>}
     */
    public static function in(array $values, string $prefix = 'in'): array
    {
        if ($values === []) {
            return ['(NULL)', []];
        }
        $placeholders = [];
        $params = [];
        foreach (array_values($values) as $i => $value) {
            $placeholders[] = ":{$prefix}{$i}";
            $params["{$prefix}{$i}"] = $value;
        }
        return ['(' . implode(', ', $placeholders) . ')', $params];
    }
}
