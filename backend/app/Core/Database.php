<?php
declare(strict_types=1);

namespace Avaaitor\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Thin PDO wrapper with helpers, transactions and retry logic.
 */
final class Database
{
    private static ?Database $instance = null;
    private PDO $pdo;
    private int $txDepth = 0;

    private function __construct(array $cfg)
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            $cfg['port'],
            $cfg['database'],
            $cfg['charset'] ?? 'utf8mb4'
        );

        try {
            $this->pdo = new PDO($dsn, $cfg['username'], $cfg['password'], $cfg['options'] ?? []);
        } catch (PDOException $e) {
            throw new \RuntimeException('Database connection failed: ' . $e->getMessage(), 500, $e);
        }

        // Pin the session timezone to UTC so MySQL's NOW(3) agrees with PHP's
        // UTC clock. Without this the engine compares a server-local timestamp
        // (e.g. Asia/Dhaka, UTC+6) against microtime(true) and computes a
        // negative elapsed time, freezing the multiplier at 1.00 forever.
        try {
            $this->pdo->exec("SET time_zone = '+00:00'");
        } catch (PDOException $e) {
            Logger::warn('could not pin DB session timezone to UTC', ['error' => $e->getMessage()]);
        }
    }

    public static function boot(?array $cfg = null): Database
    {
        if (self::$instance === null) {
            self::$instance = new self($cfg ?? Config::get('db'));
        }
        return self::$instance;
    }

    public static function get(): Database
    {
        if (self::$instance === null) {
            self::boot();
        }
        return self::$instance;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function run(string $sql, array $params = []): PDOStatement
    {
        // Native (non-emulated) MySQL prepares reject a named placeholder that
        // appears more than once in the statement ("Invalid parameter number").
        // Rewrite repeated occurrences into unique names so callers can keep
        // writing the natural `WHERE a = :x OR b = :x` form.
        $sql = $this->expandRepeatedPlaceholders($sql, $params);

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with((string)$key, ':') ? $key : ':' . $key);
            $type = match (true) {
                is_int($value)  => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                is_null($value) => PDO::PARAM_NULL,
                default         => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * Duplicate every named placeholder that occurs more than once, appending
     * `__2`, `__3`, ... and mirroring the value into the params array.
     */
    private function expandRepeatedPlaceholders(string $sql, array &$params): string
    {
        if ($params === [] || !str_contains($sql, ':')) {
            return $sql;
        }

        // Collect named placeholders in order of appearance.
        if (!preg_match_all('/:([a-zA-Z_][a-zA-Z0-9_]*)/', $sql, $m)) {
            return $sql;
        }

        $counts = array_count_values($m[1]);
        $seen   = [];
        $out    = '';
        $offset = 0;

        foreach ($m[0] as $i => $token) {
            $name = $m[1][$i];
            if (($counts[$name] ?? 0) < 2) {
                continue;
            }

            $seen[$name] = ($seen[$name] ?? 0) + 1;
            if ($seen[$name] === 1) {
                continue; // first occurrence keeps the original name
            }

            $alias = $name . '__' . $seen[$name];
            $pos   = strpos($sql, $token, $offset);
            if ($pos === false) {
                continue;
            }

            $out .= substr($sql, $offset, $pos - $offset) . ':' . $alias;
            $offset = $pos + strlen($token);

            // Mirror the bound value under the new name.
            if (array_key_exists($name, $params)) {
                $params[$alias] = $params[$name];
            } elseif (array_key_exists(':' . $name, $params)) {
                $params[':' . $alias] = $params[':' . $name];
            }
        }

        return $out === '' ? $sql : $out . substr($sql, $offset);
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function scalar(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    public function insert(string $table, array $data): int
    {
        $cols   = array_keys($data);
        $marks  = array_map(static fn($c) => ':' . $c, $cols);
        $sql    = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`,`', $cols),
            implode(',', $marks)
        );
        $this->run($sql, $data);
        return (int)$this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $sets = [];
        foreach (array_keys($data) as $col) {
            $sets[] = "`{$col}` = :set_{$col}";
        }
        $params = [];
        foreach ($data as $k => $v) {
            $params['set_' . $k] = $v;
        }
        foreach ($whereParams as $k => $v) {
            $params[ltrim((string)$k, ':')] = $v;
        }
        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(', ', $sets), $where);
        return $this->run($sql, $params)->rowCount();
    }

    public function delete(string $table, string $where, array $params = []): int
    {
        return $this->run("DELETE FROM `{$table}` WHERE {$where}", $params)->rowCount();
    }

    public function begin(): void
    {
        if ($this->txDepth === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT sp' . $this->txDepth);
        }
        $this->txDepth++;
    }

    public function commit(): void
    {
        if ($this->txDepth <= 0) {
            return;
        }
        $this->txDepth--;
        if ($this->txDepth === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT sp' . $this->txDepth);
        }
    }

    public function rollback(): void
    {
        if ($this->txDepth <= 0) {
            return;
        }
        $this->txDepth--;
        if ($this->txDepth === 0) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } else {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT sp' . $this->txDepth);
        }
    }

    /**
     * Run a closure inside a transaction with automatic rollback on error.
     */
    public function transaction(callable $fn): mixed
    {
        $this->begin();
        try {
            $result = $fn($this);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function tableExists(string $table): bool
    {
        $row = $this->fetch(
            'SELECT COUNT(*) AS c FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :t',
            ['t' => $table]
        );
        return ((int)($row['c'] ?? 0)) > 0;
    }
}
