<?php
declare(strict_types=1);

/**
 * AVAAITOR — SFS2X game gateway entry point.
 *
 * Usage:
 *   php ws/sfs_server.php                          # use config ws.host / ws.port
 *   php ws/sfs_server.php --host=0.0.0.0 --port=9933
 *
 * Run it under supervisor/systemd, or from cron with --daemon style keepalive:
 *   @reboot /usr/bin/php /path/backend/ws/sfs_server.php >> /path/backend/storage/logs/ws.log 2>&1
 */

use Avaaitor\Core\App;
use Avaaitor\Core\Config;
use Avaaitor\Core\Logger;
use Avaaitor\Ws\SfsServer;

require_once dirname(__DIR__) . '/app/Core/App.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

App::boot();

$host = (string)Config::get('ws.host', '0.0.0.0');
$port = (int)Config::get('ws.sfs_port', 9933);

foreach (($_SERVER['argv'] ?? []) as $arg) {
    if (str_starts_with($arg, '--host=')) {
        $host = substr($arg, 7);
    } elseif (str_starts_with($arg, '--port=')) {
        $port = (int)substr($arg, 7);
    }
}

if ($port < 1 || $port > 65535) {
    fwrite(STDERR, "Invalid port: {$port}\n");
    exit(1);
}

$server = null;

try {
    $server = new SfsServer($host, $port);
} catch (\Throwable $e) {
    Logger::error('sfs gateway init failed', ['error' => $e->getMessage()]);
    fwrite(STDERR, 'FATAL: cannot initialise gateway — ' . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, 'Hint: check DB_* settings in backend/.env and that MySQL is running.' . PHP_EOL);
    exit(1);
}

// Graceful shutdown on SIGTERM / SIGINT (pcntl is optional).
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $stop = static function () use ($server): void {
        Logger::info('sfs gateway stopping (signal)');
        $server->stop();
    };
    pcntl_signal(SIGTERM, $stop);
    pcntl_signal(SIGINT, $stop);
}

try {
    $server->listen();
} catch (\Throwable $e) {
    Logger::error('sfs gateway crashed', [
        'error' => $e->getMessage(),
        'file'  => $e->getFile(),
        'line'  => $e->getLine(),
    ]);
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

exit(0);
