<?php
declare(strict_types=1);

/**
 * AVAAITOR — CLI installer
 *
 *   php install.php                 # create schema + seed
 *   php install.php --fresh         # DROP existing tables first (destructive!)
 *   php install.php --check         # verify environment only
 */

use Avaaitor\Core\App;
use Avaaitor\Core\Config;
use Avaaitor\Core\Database;
use Avaaitor\Core\SqlRunner;

require_once __DIR__ . '/app/Core/App.php';

App::boot();

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$fresh = in_array('--fresh', $_SERVER['argv'] ?? [], true);
$check = in_array('--check', $_SERVER['argv'] ?? [], true);

function line(string $msg): void
{
    echo $msg . PHP_EOL;
}

function ok(string $msg): void
{
    echo "  \033[32m✔\033[0m {$msg}" . PHP_EOL;
}

function bad(string $msg): void
{
    echo "  \033[31m✘\033[0m {$msg}" . PHP_EOL;
}

line('');
line('==============================================');
line('  AVAAITOR — Backend Installer');
line('==============================================');
line('');

/* ---------------------------------------------------------------------
 * 1. Environment checks
 * ------------------------------------------------------------------- */
line('[1/4] Environment');

$phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
$phpOk ? ok('PHP ' . PHP_VERSION) : bad('PHP ' . PHP_VERSION . ' (8.1+ required)');

$extensions = ['pdo', 'pdo_mysql', 'json', 'mbstring', 'openssl', 'hash'];
foreach ($extensions as $ext) {
    extension_loaded($ext) ? ok("ext-{$ext}") : bad("ext-{$ext} missing");
}

$writable = is_writable(__DIR__ . '/storage') || @mkdir(__DIR__ . '/storage/logs', 0775, true);
$writable ? ok('storage/ writable') : bad('storage/ not writable');

if ($check) {
    line('');
    line('Check complete.');
    exit(0);
}

/* ---------------------------------------------------------------------
 * 2. Database connection
 * ------------------------------------------------------------------- */
line('');
line('[2/4] Database connection');

try {
    $db = Database::boot();
    ok('Connected to ' . Config::get('db.database') . ' @ ' . Config::get('db.host'));
} catch (\Throwable $e) {
    bad('Connection failed: ' . $e->getMessage());
    line('');
    line('Fix DB_* values in backend/.env and retry.');
    exit(1);
}

/* ---------------------------------------------------------------------
 * 3. Schema
 * ------------------------------------------------------------------- */
line('');
line('[3/4] Schema');

if ($fresh) {
    line('  --fresh: dropping existing tables...');
    $db->run('SET FOREIGN_KEY_CHECKS = 0');
    $tables = $db->fetchAll('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()');
    foreach ($tables as $row) {
        $db->run('DROP TABLE IF EXISTS `' . $row['t'] . '`');
    }
    $db->run('SET FOREIGN_KEY_CHECKS = 1');
    ok('All tables dropped');
}

$schemaFile = __DIR__ . '/database/schema.sql';

try {
    $result = SqlRunner::runFile($db, $schemaFile);
    if ($result['failed'] !== null) {
        bad('Schema failed: ' . $result['failed']);
        exit(1);
    }
    ok("Schema applied ({$result['executed']} statements)");
} catch (\Throwable $e) {
    bad('Schema failed: ' . $e->getMessage());
    exit(1);
}

/* ---------------------------------------------------------------------
 * 4. Seed
 * ------------------------------------------------------------------- */
line('');
line('[4/4] Seed data');

$seedFile = __DIR__ . '/database/seed.sql';

try {
    $result = SqlRunner::runFile($db, $seedFile);
    if ($result['failed'] !== null) {
        bad('Seed failed: ' . $result['failed']);
        exit(1);
    }
    ok("Seed applied ({$result['executed']} statements)");
} catch (\Throwable $e) {
    bad('Seed failed: ' . $e->getMessage());
    exit(1);
}

/* ---------------------------------------------------------------------
 * Summary
 * ------------------------------------------------------------------- */
line('');
line('==============================================');
line('  Installation complete');
line('==============================================');
line('');
line('Next steps:');
line('  1. Start the engine:   php cron/engine.php --loop=55');
line('  2. Start the gateway:  php ws/server.php');
line('  3. Serve the API:      php -S 0.0.0.0:8080 -t public public/index.php');
line('');
line('Crontab (recommended):');
line('  * * * * * php ' . __DIR__ . '/cron/engine.php --loop=55 >> ' . __DIR__ . '/storage/logs/cron.log 2>&1');
line('  * * * * * php ' . __DIR__ . '/cron/keepalive.php >> ' . __DIR__ . '/storage/logs/keepalive.log 2>&1');
line('  * * * * * php ' . __DIR__ . '/cron/settle.php >> ' . __DIR__ . '/storage/logs/settle.log 2>&1');
line('  5 0 * * * php ' . __DIR__ . '/cron/leaderboard.php >> ' . __DIR__ . '/storage/logs/leaderboard.log 2>&1');
line('');
line('Default accounts (CHANGE THE PASSWORDS):');
line('  admin   / Admin@12345');
line('  player1 / Player@12345');
line('');
