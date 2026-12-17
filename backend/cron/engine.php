<?php
declare(strict_types=1);

/**
 * AVAAITOR — Crash engine ticker
 *
 * Usage:
 *   php cron/engine.php                # single tick (safe for * * * * * cron)
 *   php cron/engine.php --loop=55      # run a tight loop for N seconds
 *   php cron/engine.php --daemon       # run forever (systemd / supervisor)
 *   php cron/engine.php --status       # print current engine state
 *
 * Recommended crontab (1-minute granularity, self-overlapping safe):
 *   * * * * * /usr/bin/php /path/backend/cron/engine.php --loop=55 >> /path/backend/storage/logs/cron.log 2>&1
 *
 * The engine is fully DB-locked, so overlapping invocations are harmless:
 * only one process ever advances the round.
 */

use Avaaitor\Core\App;
use Avaaitor\Core\Config;
use Avaaitor\Core\Logger;
use Avaaitor\Core\Settings;
use Avaaitor\Game\RoundEngine;

require_once dirname(__DIR__) . '/app/Core/App.php';

App::boot();

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$argv  = $_SERVER['argv'] ?? [];
$loop  = 0;
$daemon = false;
$status = false;

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--loop=')) {
        $loop = max(1, (int)substr($arg, 7));
    } elseif ($arg === '--daemon') {
        $daemon = true;
    } elseif ($arg === '--status') {
        $status = true;
    }
}

$engine = new RoundEngine();

/* ---------------------------------------------------------------------
 * --status
 * ------------------------------------------------------------------- */
if ($status) {
    $snapshot = $engine->snapshot();
    $state    = $engine->state();
    echo json_encode([
        'snapshot'    => $snapshot,
        'phase'       => $state['phase'] ?? null,
        'last_cron'   => $state['last_cron_at'] ?? null,
        'engine_on'   => Settings::engineEnabled(),
        'maintenance' => Settings::isMaintenance(),
        'time'        => date('c'),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
}

/* ---------------------------------------------------------------------
 * Single tick
 * ------------------------------------------------------------------- */
if (!$daemon && $loop === 0) {
    if (!Settings::engineEnabled()) {
        echo json_encode(['skipped' => true, 'reason' => 'engine_disabled']), PHP_EOL;
        exit(0);
    }
    $result = $engine->tick();
    echo json_encode($result, JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(isset($result['error']) ? 1 : 0);
}

/* ---------------------------------------------------------------------
 * Loop / daemon mode
 * ------------------------------------------------------------------- */
$tickMs   = max(50, (int)Config::get('game.tick_ms', 100));
$deadline = $loop > 0 ? microtime(true) + $loop : null;

Logger::info('engine loop started', ['mode' => $daemon ? 'daemon' : 'loop', 'seconds' => $loop]);

$ticks = 0;
$lastPhase = null;

while (true) {
    if ($deadline !== null && microtime(true) >= $deadline) {
        break;
    }

    if (!Settings::engineEnabled()) {
        usleep(500_000);
        continue;
    }

    try {
        $result = $engine->tick();
        $ticks++;

        // Log phase transitions only (keeps the log readable)
        $phase = $result['action'] ?? null;
        if ($phase !== null && $phase !== $lastPhase) {
            Logger::info('engine phase', ['action' => $phase] + array_slice($result, 0, 4));
            $lastPhase = $phase;
        }
    } catch (\Throwable $e) {
        Logger::error('engine loop tick failed', [
            'error' => $e->getMessage(),
            'file'  => $e->getFile(),
            'line'  => $e->getLine(),
        ]);
        usleep(1_000_000);
        continue;
    }

    usleep($tickMs * 1000);
}

Logger::info('engine loop finished', ['ticks' => $ticks]);
echo json_encode(['ticks' => $ticks, 'finished_at' => date('c')]), PHP_EOL;
exit(0);
