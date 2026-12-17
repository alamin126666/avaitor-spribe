<?php
declare(strict_types=1);

/**
 * AVAAITOR — live RoundEngine smoke test (requires a live MySQL DB).
 *
 * Verifies the UTC timezone fix end-to-end:
 *   idle -> betting -> running -> multiplier advances -> crash -> cooldown
 *
 * Usage: php tests/engine_live.php
 */

require_once dirname(__DIR__) . '/app/Core/App.php';
\Avaaitor\Core\App::boot();

use Avaaitor\Core\Database;
use Avaaitor\Game\RoundEngine;

$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fail;
    if (!$ok) { $fail++; }
    echo ($ok ? '  PASS  ' : '  FAIL  '), $name, $extra !== '' ? "  ($extra)" : '', PHP_EOL;
}

$db     = Database::get();
$engine = new RoundEngine($db);

echo "=== 0. DB session timezone ===", PHP_EOL;
$tz = $db->fetch("SELECT @@session.time_zone AS tz, NOW(3) AS dbnow, UTC_TIMESTAMP(3) AS utc");
check('session tz is UTC', $tz['tz'] === '+00:00', (string)$tz['tz']);
check('NOW(3) == UTC_TIMESTAMP(3)', $tz['dbnow'] === $tz['utc'], $tz['dbnow'] . ' vs ' . $tz['utc']);

echo PHP_EOL, "=== 1. reset to idle ===", PHP_EOL;
$db->run("UPDATE rounds SET state='cancelled' WHERE state IN ('waiting','betting','running')");
$db->run(
    "UPDATE engine_state
        SET current_round_id=NULL, phase='idle', multiplier=1.00,
            phase_started_at=:n, cron_lock=NULL, cron_lock_until=NULL
      WHERE id=1",
    ['n' => gmdate('Y-m-d H:i:s.000')]
);
$s = $engine->snapshot();
check('phase idle', $s['phase'] === 'idle', $s['phase']);

echo PHP_EOL, "=== 2. tick creates betting round ===", PHP_EOL;
$r1 = $engine->tick();
check('action round_created', ($r1['action'] ?? '') === 'round_created', json_encode($r1));
$s = $engine->snapshot();
check('phase betting', $s['phase'] === 'betting', $s['phase']);
check('round_id set', !empty($s['round_id']), (string)$s['round_id']);
check('countdown > 0', $s['countdown'] > 0, (string)$s['countdown']);
check('multiplier 1.00', $s['multiplier'] == 1.00, (string)$s['multiplier']);

echo PHP_EOL, "=== 3. betting expiry -> running ===", PHP_EOL;
$rid = (int)$s['round_id'];
$db->run("UPDATE rounds SET betting_ends_at=:t WHERE id=:id", ['t' => gmdate('Y-m-d H:i:s.000', time() - 1), 'id' => $rid]);
$r2 = $engine->tick();
check('action round_started', ($r2['action'] ?? '') === 'round_started', json_encode($r2));
$s = $engine->snapshot();
check('phase running', $s['phase'] === 'running', $s['phase']);

echo PHP_EOL, "=== 4. multiplier advances with elapsed time ===", PHP_EOL;
$db->run("UPDATE rounds SET started_at=:t WHERE id=:id", ['t' => gmdate('Y-m-d H:i:s.000', time() - 5), 'id' => $rid]);
$s = $engine->snapshot();
check('elapsed ~5s', $s['elapsed'] >= 4.0 && $s['elapsed'] <= 7.0, (string)$s['elapsed']);
check('multiplier > 1.00', $s['multiplier'] > 1.00, (string)$s['multiplier']);

echo PHP_EOL, "=== 5. crash when past crash_point ===", PHP_EOL;
$db->run("UPDATE rounds SET crash_point=1.05, started_at=:t WHERE id=:id", ['t' => gmdate('Y-m-d H:i:s.000', time() - 30), 'id' => $rid]);
$r3 = $engine->tick();
check('action crashed', ($r3['action'] ?? '') === 'crashed', json_encode($r3));
$s = $engine->snapshot();
check('phase crashed', $s['phase'] === 'crashed', $s['phase']);
check('crash_point exposed', $s['crash_point'] !== null, (string)$s['crash_point']);
check('server_seed revealed', !empty($s['server_seed']), substr((string)$s['server_seed'], 0, 12) . '...');

echo PHP_EOL, "=== 6. cooldown -> new round ===", PHP_EOL;
$db->run("UPDATE rounds SET crashed_at=:t WHERE id=:id", ['t' => gmdate('Y-m-d H:i:s.000', time() - 10), 'id' => $rid]);
$r4 = $engine->tick();
check('action round_created', ($r4['action'] ?? '') === 'round_created', json_encode($r4));
$s = $engine->snapshot();
check('phase betting again', $s['phase'] === 'betting', $s['phase']);
check('new round id', (int)$s['round_id'] !== $rid, $rid . ' -> ' . $s['round_id']);

echo PHP_EOL, "=== 7. lock contention ===", PHP_EOL;
$db->run("UPDATE engine_state SET cron_lock='other-worker', cron_lock_until=:t WHERE id=1", ['t' => gmdate('Y-m-d H:i:s.000', time() + 30)]);
$r5 = $engine->tick();
check('tick skipped when locked', ($r5['skipped'] ?? false) === true, json_encode($r5));
$db->run("UPDATE engine_state SET cron_lock=NULL, cron_lock_until=NULL WHERE id=1");

echo PHP_EOL, "=== 8. cleanup ===", PHP_EOL;
$db->run("UPDATE rounds SET state='cancelled' WHERE state IN ('waiting','betting','running')");
$db->run(
    "UPDATE engine_state
        SET current_round_id=NULL, phase='idle', multiplier=1.00,
            phase_started_at=:n, cron_lock=NULL, cron_lock_until=NULL
      WHERE id=1",
    ['n' => gmdate('Y-m-d H:i:s.000')]
);
check('cleanup ok', $engine->snapshot()['phase'] === 'idle');

echo PHP_EOL, $fail === 0 ? "ALL TESTS PASSED" : "{$fail} TEST(S) FAILED", PHP_EOL;
exit($fail === 0 ? 0 : 1);
