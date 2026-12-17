<?php
declare(strict_types=1);

/**
 * AVAAITOR — WalletService ledger regression test (requires a live MySQL DB).
 *
 * Guards the lifetime-counter invariants:
 *   total_bet  increments ONLY on type='bet'
 *   total_win  increments ONLY on type='win'
 *
 * Regression: deposits used to inflate total_win, and withdrawals used to
 * inflate total_bet, corrupting player statistics and leaderboards.
 *
 * Usage: php tests/wallet_test.php
 */

require_once dirname(__DIR__) . '/app/Core/App.php';
\Avaaitor\Core\App::boot();

use Avaaitor\Core\Database;
use Avaaitor\Game\WalletService;

$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fail;
    if (!$ok) { $fail++; }
    echo ($ok ? '  PASS  ' : '  FAIL  '), $name, $extra !== '' ? "  ($extra)" : '', PHP_EOL;
}

$db = Database::get();

/** Create a throwaway user with a zeroed wallet. */
function makeUser(Database $db): array
{
    $tag = 'w' . bin2hex(random_bytes(5));
    $id  = $db->insert('users', [
        'username'     => $tag,
        'email'        => $tag . '@test.local',
        'password_hash'=> password_hash('Passw0rd!23', PASSWORD_BCRYPT),
        'display_name' => $tag,
        'currency'     => 'BDT',
        'role'         => 'player',
        'status'       => 'active',
        'lang'         => 'en',
    ]);
    $db->insert('wallets', [
        'user_id'  => $id,
        'balance'  => 0,
        'currency' => 'BDT',
    ]);
    return ['id' => (int)$id, 'tag' => $tag];
}

function wallet(Database $db, int $userId): array
{
    return $db->fetch('SELECT * FROM wallets WHERE user_id = :u ORDER BY id LIMIT 1', ['u' => $userId]);
}

echo "=== 1. fresh wallet is zeroed ===", PHP_EOL;
$u = makeUser($db);
$w = wallet($db, $u['id']);
check('balance 0',   (float)$w['balance'] === 0.0, (string)$w['balance']);
check('total_bet 0', (float)$w['total_bet'] === 0.0, (string)$w['total_bet']);
check('total_win 0', (float)$w['total_win'] === 0.0, (string)$w['total_win']);

echo PHP_EOL, "=== 2. deposit must NOT touch total_win ===", PHP_EOL;
WalletService::credit($u['id'], 500.00, 'deposit', 'dep_test_1');
$w = wallet($db, $u['id']);
check('balance 500',  (float)$w['balance'] === 500.0, (string)$w['balance']);
check('total_win 0',  (float)$w['total_win'] === 0.0, (string)$w['total_win']);
check('total_bet 0',  (float)$w['total_bet'] === 0.0, (string)$w['total_bet']);

echo PHP_EOL, "=== 3. withdraw must NOT touch total_bet ===", PHP_EOL;
WalletService::debit($u['id'], 200.00, 'withdraw', 'wd_test_1');
$w = wallet($db, $u['id']);
check('balance 300',  (float)$w['balance'] === 300.0, (string)$w['balance']);
check('total_bet 0',  (float)$w['total_bet'] === 0.0, (string)$w['total_bet']);
check('total_win 0',  (float)$w['total_win'] === 0.0, (string)$w['total_win']);

echo PHP_EOL, "=== 4. bet increments total_bet only ===", PHP_EOL;
WalletService::debit($u['id'], 100.00, 'bet', 'bet_test_1');
$w = wallet($db, $u['id']);
check('balance 200',  (float)$w['balance'] === 200.0, (string)$w['balance']);
check('total_bet 100', (float)$w['total_bet'] === 100.0, (string)$w['total_bet']);
check('total_win 0',  (float)$w['total_win'] === 0.0, (string)$w['total_win']);

echo PHP_EOL, "=== 5. win increments total_win only ===", PHP_EOL;
WalletService::credit($u['id'], 250.00, 'win', 'win_test_1');
$w = wallet($db, $u['id']);
check('balance 450',  (float)$w['balance'] === 450.0, (string)$w['balance']);
check('total_win 250', (float)$w['total_win'] === 250.0, (string)$w['total_win']);
check('total_bet 100', (float)$w['total_bet'] === 100.0, (string)$w['total_bet']);

echo PHP_EOL, "=== 6. refund must NOT touch total_win ===", PHP_EOL;
WalletService::credit($u['id'], 100.00, 'refund', 'ref_test_1');
$w = wallet($db, $u['id']);
check('balance 550',  (float)$w['balance'] === 550.0, (string)$w['balance']);
check('total_win 250', (float)$w['total_win'] === 250.0, (string)$w['total_win']);

echo PHP_EOL, "=== 7. adjustment must NOT touch either counter ===", PHP_EOL;
WalletService::credit($u['id'], 50.00, 'adjustment', 'adj_test_1');
WalletService::debit($u['id'], 25.00, 'adjustment', 'adj_test_2');
$w = wallet($db, $u['id']);
check('balance 575',  (float)$w['balance'] === 575.0, (string)$w['balance']);
check('total_win 250', (float)$w['total_win'] === 250.0, (string)$w['total_win']);
check('total_bet 100', (float)$w['total_bet'] === 100.0, (string)$w['total_bet']);

echo PHP_EOL, "=== 8. insufficient balance is rejected ===", PHP_EOL;
$threw = false;
try {
    WalletService::debit($u['id'], 999999.00, 'withdraw', 'wd_test_big');
} catch (\RuntimeException $e) {
    $threw = $e->getCode() === 402;
}
check('throws 402', $threw);
$w = wallet($db, $u['id']);
check('balance unchanged', (float)$w['balance'] === 575.0, (string)$w['balance']);

echo PHP_EOL, "=== 9. non-positive amounts are rejected ===", PHP_EOL;
$t1 = false;
try { WalletService::credit($u['id'], 0.0, 'deposit'); } catch (\RuntimeException $e) { $t1 = $e->getCode() === 422; }
$t2 = false;
try { WalletService::debit($u['id'], -5.0, 'bet'); } catch (\RuntimeException $e) { $t2 = $e->getCode() === 422; }
check('credit(0) rejected', $t1);
check('debit(-5) rejected', $t2);

echo PHP_EOL, "=== 10. transaction ledger is consistent ===", PHP_EOL;
$txs = $db->fetchAll(
    'SELECT type, amount, balance_before, balance_after FROM transactions WHERE user_id = :u ORDER BY id',
    ['u' => $u['id']]
);
// deposit, withdraw, bet, win, refund, adjustment(+), adjustment(-) = 7
check('ledger has 7 rows', count($txs) === 7, 'got ' . count($txs));

$running = 0.0;
$chainOk = true;
foreach ($txs as $t) {
    if (abs((float)$t['balance_before'] - $running) > 0.001) { $chainOk = false; }
    $running = round($running + (float)$t['amount'], 2);
    if (abs((float)$t['balance_after'] - $running) > 0.001) { $chainOk = false; }
}
check('balance chain is unbroken', $chainOk);
check('final balance matches wallet', abs($running - 575.0) < 0.001, (string)$running);

echo PHP_EOL, "=== 11. cleanup ===", PHP_EOL;
$db->run('DELETE FROM transactions WHERE user_id = :u', ['u' => $u['id']]);
$db->run('DELETE FROM wallets WHERE user_id = :u', ['u' => $u['id']]);
$db->run('DELETE FROM users WHERE id = :u', ['u' => $u['id']]);
check('test user removed', $db->fetch('SELECT id FROM users WHERE id = :u', ['u' => $u['id']]) === null);

echo PHP_EOL, $fail === 0 ? "ALL TESTS PASSED" : "{$fail} TEST(S) FAILED", PHP_EOL;
exit($fail === 0 ? 0 : 1);
