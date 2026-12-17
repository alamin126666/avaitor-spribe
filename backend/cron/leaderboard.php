<?php
declare(strict_types=1);

/**
 * AVAAITOR — Daily leaderboard aggregation
 *
 *  5 0 * * * /usr/bin/php /path/backend/cron/leaderboard.php
 */

use Avaaitor\Core\App;
use Avaaitor\Core\Database;

require_once dirname(__DIR__) . '/app/Core/App.php';

App::boot();

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$db     = Database::get();
$period = date('Y-m-d', strtotime('-1 day'));

$rows = $db->fetchAll(
    "SELECT b.user_id, u.username,
            COALESCE(SUM(b.amount), 0) AS total_bet,
            COALESCE(SUM(b.payout), 0) AS total_win,
            COALESCE(MAX(b.cashout_multiplier), 0) AS best_multiplier,
            COUNT(*) AS rounds
       FROM bets b
       JOIN users u ON u.id = b.user_id
      WHERE DATE(b.created_at) = :d
        AND b.status IN ('won','lost')
      GROUP BY b.user_id, u.username",
    ['d' => $period]
);

$written = 0;
foreach ($rows as $row) {
    $db->run(
        'INSERT INTO leaderboard
            (`period`, `user_id`, `username`, `total_bet`, `total_win`, `best_multiplier`, `rounds`)
         VALUES (:p, :uid, :un, :tb, :tw, :bm, :r)
         ON DUPLICATE KEY UPDATE
            `total_bet` = VALUES(`total_bet`),
            `total_win` = VALUES(`total_win`),
            `best_multiplier` = VALUES(`best_multiplier`),
            `rounds` = VALUES(`rounds`)',
        [
            'p'  => $period,
            'uid' => (int)$row['user_id'],
            'un' => (string)$row['username'],
            'tb' => (float)$row['total_bet'],
            'tw' => (float)$row['total_win'],
            'bm' => (float)$row['best_multiplier'],
            'r'  => (int)$row['rounds'],
        ]
    );
    $written++;
}

echo json_encode(['period' => $period, 'entries' => $written, 'time' => date('c')]), PHP_EOL;
exit(0);
