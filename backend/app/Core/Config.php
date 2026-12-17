<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Dot-notation configuration repository.
 */
final class Config
{
    private static array $items = [];
    private static bool $loaded = false;

    public static function load(string $file): void
    {
        if (!is_file($file)) {
            throw new \RuntimeException("Config file not found: {$file}");
        }
        self::$items  = require $file;
        self::$loaded = true;
    }

    public static function all(): array
    {
        return self::$items;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $segments = explode('.', $key);
        $cursor   = self::$items;

        foreach ($segments as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    public static function set(string $key, mixed $value): void
    {
        $segments = explode('.', $key);
        $cursor   = &self::$items;

        foreach ($segments as $i => $segment) {
            if ($i === count($segments) - 1) {
                $cursor[$segment] = $value;
                return;
            }
            if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor = &$cursor[$segment];
        }
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }
}
