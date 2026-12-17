<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Application bootstrap: autoloader, config, timezone, error handling.
 */
final class App
{
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        self::registerAutoloader();
        self::loadEnv();

        $configFile = dirname(__DIR__, 2) . '/config/config.php';
        Config::load($configFile);

        date_default_timezone_set((string)Config::get('app.timezone', 'UTC'));

        self::registerErrorHandling();
        self::ensureStorage();
    }

    private static function registerAutoloader(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Avaaitor\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $relative = substr($class, strlen($prefix));

            // The WebSocket gateway lives in `backend/ws/`, not `backend/app/Ws/`.
            if (str_starts_with($relative, 'Ws\\')) {
                // Some ws classes are grouped in shared files (classmap).
                $classmap = [
                    'SfsPacket' => 'SfsType.php',
                    'SfsType'   => 'SfsType.php',
                    'SfsArray'  => 'SfsObject.php',
                    'ByteReader' => 'ByteBuffer.php',
                    'ByteWriter' => 'ByteBuffer.php',
                ];

                $short = substr($relative, 3);
                $target = $classmap[$short] ?? (str_replace('\\', '/', $short) . '.php');
                $wsFile = dirname(__DIR__, 2) . '/ws/' . $target;

                if (is_file($wsFile)) {
                    require_once $wsFile;
                    return;
                }
            }

            $file = dirname(__DIR__) . '/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    /**
     * Minimal .env loader (KEY=VALUE lines, # comments).
     */
    private static function loadEnv(): void
    {
        $file = dirname(__DIR__, 2) . '/.env';
        if (!is_file($file)) {
            return;
        }
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key   = trim($key);
            $value = trim($value);
            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $value = trim($value, "\"'");
            }
            if ($key !== '' && getenv($key) === false) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
            }
        }
    }

    private static function registerErrorHandling(): void
    {
        $debug = (bool)Config::get('app.debug', false);

        error_reporting(E_ALL);
        ini_set('display_errors', $debug ? '1' : '0');
        ini_set('log_errors', '1');

        set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($debug): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            Logger::warn('php error', compact('severity', 'message', 'file', 'line'));
            if ($debug) {
                throw new \ErrorException($message, 0, $severity, $file, $line);
            }
            return true;
        });

        set_exception_handler(static function (\Throwable $e) use ($debug): void {
            Logger::error('uncaught exception', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);

            // CLI (cron jobs, the SFS gateway) must never emit JSON.
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, sprintf(
                    "FATAL: %s\n  at %s:%d\n",
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                ));
                exit(1);
            }

            if (!headers_sent()) {
                Response::error(
                    $debug ? $e->getMessage() : 'Internal server error',
                    500,
                    'INTERNAL_ERROR',
                    $debug ? ['file' => $e->getFile(), 'line' => $e->getLine()] : []
                );
            }
        });
    }

    private static function ensureStorage(): void
    {
        $paths = [
            (string)Config::get('logging.path', dirname(__DIR__, 2) . '/storage/logs'),
            dirname(__DIR__, 2) . '/storage/cache',
            dirname(__DIR__, 2) . '/storage/locks',
        ];
        foreach ($paths as $path) {
            if (!is_dir($path)) {
                @mkdir($path, 0775, true);
            }
        }
    }
}
