<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Runtime settings stored in the `settings` table, with config fallback.
 *
 * Lets the admin panel change game parameters (betting seconds, min bet,
 * house edge, maintenance mode...) without redeploying code.
 */
final class Settings
{
    /** @var array<string,string>|null */
    private static ?array $cache = null;
    private static bool $tableChecked = false;
    private static bool $tableExists = false;

    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        self::$cache = [];
        if (!self::tableAvailable()) {
            return self::$cache;
        }

        try {
            $rows = Database::get()->fetchAll('SELECT `key`, `value` FROM settings');
            foreach ($rows as $row) {
                self::$cache[(string)$row['key']] = (string)($row['value'] ?? '');
            }
        } catch (\Throwable $e) {
            Logger::warn('settings load failed', ['error' => $e->getMessage()]);
        }

        return self::$cache;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();
        if (array_key_exists($key, $all)) {
            return self::cast($all[$key]);
        }
        return $default;
    }

    /**
     * Read a game setting, falling back to config `game.<key>`.
     */
    public static function game(string $key, mixed $default = null): mixed
    {
        $value = self::get($key, null);
        if ($value !== null) {
            return $value;
        }
        return Config::get('game.' . $key, $default);
    }

    public static function set(string $key, mixed $value): void
    {
        if (!self::tableAvailable()) {
            return;
        }
        $raw = is_bool($value) ? ($value ? '1' : '0') : (string)$value;
        Database::get()->run(
            'INSERT INTO settings (`key`, `value`) VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            ['k' => $key, 'v' => $raw]
        );
        self::flush();
    }

    public static function setMany(array $pairs): void
    {
        foreach ($pairs as $key => $value) {
            self::set((string)$key, $value);
        }
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    public static function isMaintenance(): bool
    {
        return (bool)self::get('maintenance', false);
    }

    public static function engineEnabled(): bool
    {
        return (bool)self::get('engine_enabled', true);
    }

    private static function tableAvailable(): bool
    {
        if (self::$tableChecked) {
            return self::$tableExists;
        }
        self::$tableChecked = true;
        try {
            self::$tableExists = Database::get()->tableExists('settings');
        } catch (\Throwable) {
            self::$tableExists = false;
        }
        return self::$tableExists;
    }

    private static function cast(string $raw): mixed
    {
        $lower = strtolower(trim($raw));
        if ($lower === 'true' || $lower === '1') {
            return true;
        }
        if ($lower === 'false' || $lower === '0') {
            return false;
        }
        if (is_numeric($raw)) {
            return str_contains($raw, '.') ? (float)$raw : (int)$raw;
        }
        return $raw;
    }
}
