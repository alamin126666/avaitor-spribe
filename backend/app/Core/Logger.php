<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Simple file logger with levels and rotation.
 */
final class Logger
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warn' => 2, 'error' => 3];

    public static function log(string $level, string $message, array $context = []): void
    {
        $configured = strtolower((string)Config::get('logging.level', 'info'));
        $minLevel   = self::LEVELS[$configured] ?? 1;
        $level      = strtolower($level);

        if ((self::LEVELS[$level] ?? 1) < $minLevel) {
            return;
        }

        $dir = (string)Config::get('logging.path', sys_get_temp_dir());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $file = $dir . '/app-' . date('Y-m-d') . '.log';
        $line = sprintf(
            "[%s] %s: %s%s\n",
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $message,
            $context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    public static function debug(string $m, array $c = []): void { self::log('debug', $m, $c); }
    public static function info(string $m, array $c = []): void  { self::log('info', $m, $c); }
    public static function warn(string $m, array $c = []): void  { self::log('warn', $m, $c); }
    public static function error(string $m, array $c = []): void { self::log('error', $m, $c); }
}
