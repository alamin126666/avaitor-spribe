<?php
declare(strict_types=1);

/**
 * AVAAITOR — Keep-alive / watchdog
 *
 * Guarantees the engine never stalls for more than ~60 seconds:
 *   1. Checks the last engine tick timestamp.
 *   2. If stale, spawns a fresh engine loop in the background.
 *   3. Optionally pings an external uptime monitor URL.
 *
 *   * * * * * /usr/bin/php /path/backend/cron/keepalive.php
 */

use Avaaitor\Core\App;
use Avaaitor\Core\Config;
use Avaaitor\Core\Database;
use Avaaitor\Core\Logger;
use Avaaitor\Core\Settings;
use Avaaitor\Game\RoundEngine;

require_once dirname(__DIR__) . '/app/Core/App.php';

App::boot();

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$engine  = new RoundEngine();
$state   = $engine->state();
$last    = $state['last_cron_at'] ?? null;
$lag     = $last ? (time() - strtotime((string)$last . ' UTC')) : null;
$report  = ['lag_sec' => $lag, 'action' => 'none'];

/* ---------------------------------------------------------------------
 * 1. Engine watchdog
 * ------------------------------------------------------------------- */
if (!Settings::engineEnabled()) {
    $report['action'] = 'engine_disabled';
} elseif ($lag === null || $lag > 20) {
    $report['action'] = 'respawned';

    $php    = PHP_BINARY;
    $script = dirname(__DIR__) . '/cron/engine.php';
    $log    = (string)Config::get('logging.path', dirname(__DIR__) . '/storage/logs') . '/engine.log';

    // Detach so this process can exit immediately.
    $cmd = sprintf(
        '%s %s --loop=55 >> %s 2>&1 &',
        escapeshellarg($php),
        escapeshellarg($script),
        escapeshellarg($log)
    );

    if (function_exists('exec')) {
        @exec($cmd);
    } else {
        @shell_exec($cmd);
    }

    Logger::warn('keepalive: engine respawned', ['lag_sec' => $lag]);
}

/* ---------------------------------------------------------------------
 * 2. External uptime ping (optional)
 * ------------------------------------------------------------------- */
$pingUrl = (string)Config::get('cron.keepalive_url', '');
if ($pingUrl !== '' && function_exists('curl_init')) {
    $ch = curl_init($pingUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $report['ping'] = ['status' => $code, 'ok' => $code >= 200 && $code < 400];
}

/* ---------------------------------------------------------------------
 * 3. Daily housekeeping (runs once per day, guarded by a settings flag)
 * ------------------------------------------------------------------- */
$db = Database::get();
$lastCleanup = (string)Settings::get('last_cleanup_date', '');
if ($lastCleanup !== date('Y-m-d')) {
    $db->run('DELETE FROM chat_messages WHERE is_deleted = 1 AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
    $db->run('DELETE FROM audit_log WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)');
    $db->run('DELETE FROM transactions WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)');
    Settings::set('last_cleanup_date', date('Y-m-d'));
    $report['cleanup'] = true;
}

echo json_encode($report + ['time' => date('c')]), PHP_EOL;
exit(0);
