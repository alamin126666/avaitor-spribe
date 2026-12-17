<?php
declare(strict_types=1);

/**
 * AVAAITOR — Safety-net settler
 *
 * Repairs rounds that were left mid-flight (server restart, crashed cron,
 * DB timeout). Runs every minute and is fully idempotent.
 *
 *   * * * * * /usr/bin/php /path/backend/cron/settle.php
 */

use Avaaitor\Core\App;
use Avaaitor\Core\Logger;
use Avaaitor\Game\RoundEngine;

require_once dirname(__DIR__) . '/app/Core/App.php';

App::boot();

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$engine = new RoundEngine();
$db     = \Avaaitor\Core\Database::get();
$report = ['repaired' => 0, 'settled' => 0, 'cancelled' => 0, 'stale_bets' => 0];

// All round timestamps are written as UTC by RoundEngine, so comparisons must
// use a UTC reference too. MySQL's NOW(3) follows the server timezone, which
// would silently shift every window by the host's UTC offset.
$utcNow = gmdate('Y-m-d H:i:s.000');

/* ---------------------------------------------------------------------
 * 1. Rounds stuck in "running" for far longer than any possible flight
 * ------------------------------------------------------------------- */
$stuck = $db->fetchAll(
    "SELECT * FROM rounds
      WHERE state = 'running'
        AND started_at IS NOT NULL
        AND started_at < DATE_SUB(:now, INTERVAL 300 SECOND)
      LIMIT 20",
    ['now' => $utcNow]
);

foreach ($stuck as $round) {
    $engine->crashRound($round);
    $report['repaired']++;
    Logger::warn('settle: forced crash on stuck round', ['round_no' => (int)$round['round_no']]);
}

/* ---------------------------------------------------------------------
 * 2. Rounds stuck in "betting" (betting window never closed)
 * ------------------------------------------------------------------- */
$staleBetting = $db->fetchAll(
    "SELECT * FROM rounds
      WHERE state = 'betting'
        AND betting_ends_at IS NOT NULL
        AND betting_ends_at < DATE_SUB(:now, INTERVAL 120 SECOND)
      LIMIT 20",
    ['now' => $utcNow]
);

foreach ($staleBetting as $round) {
    $engine->startRound($round);
    $report['repaired']++;
    Logger::warn('settle: force-started stale betting round', ['round_no' => (int)$round['round_no']]);
}

/* ---------------------------------------------------------------------
 * 3. Bets still "placed" on rounds that are already finished
 * ------------------------------------------------------------------- */
$orphans = $db->fetchAll(
    "SELECT b.* FROM bets b
       JOIN rounds r ON r.id = b.round_id
      WHERE b.status = 'placed'
        AND r.state IN ('settled','crashed','cancelled')
      LIMIT 200"
);

foreach ($orphans as $bet) {
    $db->run(
        "UPDATE bets SET status = 'lost' WHERE id = :id AND status = 'placed'",
        ['id' => (int)$bet['id']]
    );
    $report['stale_bets']++;
}

/* ---------------------------------------------------------------------
 * 4. Engine state pointing at a finished round
 * ------------------------------------------------------------------- */
$state = $engine->state();
if (!empty($state['current_round_id'])) {
    $round = $db->fetch('SELECT * FROM rounds WHERE id = :id', ['id' => (int)$state['current_round_id']]);
    if (!$round || in_array($round['state'], ['settled', 'cancelled'], true)) {
        $db->run(
            "UPDATE engine_state
                SET current_round_id = NULL, phase = 'idle', multiplier = 1.00,
                    phase_started_at = :now, cron_lock = NULL, cron_lock_until = NULL
              WHERE id = 1",
            ['now' => $utcNow]
        );
        $report['cancelled']++;
        Logger::warn('settle: engine state reset to idle');
    }
}

/* ---------------------------------------------------------------------
 * 5. Expired sessions
 * ------------------------------------------------------------------- */
$db->run('DELETE FROM sessions WHERE expires_at < NOW() OR revoked_at IS NOT NULL');

echo json_encode($report + ['time' => date('c')]), PHP_EOL;
exit(0);
