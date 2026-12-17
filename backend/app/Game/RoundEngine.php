<?php
declare(strict_types=1);

namespace Avaaitor\Game;

use Avaaitor\Core\Config;
use Avaaitor\Core\Database;
use Avaaitor\Core\Logger;
use Avaaitor\Core\Settings;

/**
 * Crash round state machine — driven by cron ticks (no long-running process needed).
 *
 * Phases:  idle -> betting -> running -> crashed -> (cooldown) -> betting ...
 *
 * Every tick is idempotent and protected by a DB lock, so multiple cron
 * invocations (or overlapping runs) can never corrupt the round.
 */
final class RoundEngine
{
    public const PHASE_IDLE    = 'idle';
    public const PHASE_BETTING = 'betting';
    public const PHASE_RUNNING = 'running';
    public const PHASE_CRASHED = 'crashed';

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /**
     * Current UTC timestamp in MySQL DATETIME(3) format.
     *
     * We deliberately generate timestamps in PHP instead of using MySQL's
     * NOW(3). MySQL's NOW() follows the *server* timezone, while every read
     * path in this engine parses the stored value as UTC. On a host whose
     * MySQL runs in a non-UTC zone (e.g. Asia/Dhaka, UTC+6) that mismatch
     * produced a negative elapsed time and froze the multiplier at 1.00.
     * Writing UTC from PHP keeps the write and read clocks identical.
     */
    private function utcNow(): string
    {
        return gmdate('Y-m-d H:i:s.000');
    }

    /* -----------------------------------------------------------------
     * Locking
     * ---------------------------------------------------------------- */

    private function acquireLock(): ?string
    {
        $token = bin2hex(random_bytes(16));
        $ttl   = max(1, (int)Config::get('cron.lock_ttl_seconds', 10));

        $now = $this->utcNow();

        // NOTE: MySQL does not accept a bound placeholder inside INTERVAL, so the
        // TTL is inlined after being forced to a positive integer. Native prepares
        // (EMULATE_PREPARES=false) forbid reusing one named placeholder, hence
        // the distinct :now1/:now2/:now3 bindings.
        $affected = $this->db->run(
            "UPDATE engine_state
                SET cron_lock = :tok,
                    cron_lock_until = DATE_ADD(:now1, INTERVAL {$ttl} SECOND),
                    last_cron_at = :now2
              WHERE id = 1
                AND (cron_lock IS NULL OR cron_lock_until IS NULL OR cron_lock_until < :now3)",
            ['tok' => $token, 'now1' => $now, 'now2' => $now, 'now3' => $now]
        )->rowCount();

        return $affected > 0 ? $token : null;
    }

    private function releaseLock(string $token): void
    {
        $this->db->run(
            'UPDATE engine_state SET cron_lock = NULL, cron_lock_until = NULL
              WHERE id = 1 AND cron_lock = :tok',
            ['tok' => $token]
        );
    }

    /* -----------------------------------------------------------------
     * State access
     * ---------------------------------------------------------------- */

    public function state(): array
    {
        $row = $this->db->fetch('SELECT * FROM engine_state WHERE id = 1');
        if (!$row) {
            $this->db->insert('engine_state', ['id' => 1, 'phase' => self::PHASE_IDLE, 'multiplier' => 1.00]);
            $row = $this->db->fetch('SELECT * FROM engine_state WHERE id = 1');
        }
        return $row ?? [];
    }

    public function currentRound(): ?array
    {
        $state = $this->state();
        if (empty($state['current_round_id'])) {
            return null;
        }
        return $this->db->fetch('SELECT * FROM rounds WHERE id = :id', ['id' => (int)$state['current_round_id']]);
    }

    /**
     * Public snapshot used by the polling API and the WebSocket gateway.
     */
    public function snapshot(): array
    {
        $state = $this->state();
        $round = $this->currentRound();

        $multiplier = 1.00;
        $elapsed    = 0.0;

        if ($round && $state['phase'] === self::PHASE_RUNNING && !empty($round['started_at'])) {
            $elapsed    = max(0.0, microtime(true) - strtotime((string)$round['started_at'] . ' UTC'));
            $multiplier = ProvablyFair::multiplierAt($elapsed, (float)Settings::game('growth_rate', 0.06));
            $multiplier = min($multiplier, (float)$round['crash_point']);
        } elseif ($round && $state['phase'] === self::PHASE_CRASHED) {
            $multiplier = (float)$round['crash_point'];
        }

        $countdown = 0.0;
        if ($round && $state['phase'] === self::PHASE_BETTING && !empty($round['betting_ends_at'])) {
            $countdown = max(0.0, strtotime((string)$round['betting_ends_at'] . ' UTC') - microtime(true));
        }

        return [
            'phase'          => $state['phase'],
            'round_id'       => $round ? (int)$round['id'] : null,
            'round_no'       => $round ? (int)$round['round_no'] : null,
            'multiplier'     => round($multiplier, 2),
            'elapsed'        => round($elapsed, 2),
            'countdown'      => round($countdown, 2),
            'crash_point'    => ($round && $state['phase'] === self::PHASE_CRASHED) ? (float)$round['crash_point'] : null,
            'server_seed_hash' => $round['server_seed_hash'] ?? null,
            'server_seed'    => ($round && in_array($state['phase'], [self::PHASE_CRASHED], true)) ? $round['server_seed'] : null,
            'betting_ends_at' => $round['betting_ends_at'] ?? null,
            'started_at'     => $round['started_at'] ?? null,
            'crashed_at'     => $round['crashed_at'] ?? null,
            'players'        => $round ? (int)$round['player_count'] : 0,
            'total_bet'      => $round ? (float)$round['total_bet'] : 0.0,
            'server_time'    => date('c'),
        ];
    }

    /* -----------------------------------------------------------------
     * Main tick
     * ---------------------------------------------------------------- */

    public function tick(): array
    {
        $lock = $this->acquireLock();
        if ($lock === null) {
            return ['skipped' => true, 'reason' => 'locked'];
        }

        try {
            return $this->advance();
        } catch (\Throwable $e) {
            Logger::error('engine tick failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return ['error' => $e->getMessage()];
        } finally {
            $this->releaseLock($lock);
        }
    }

    private function advance(): array
    {
        $state = $this->state();
        $phase = $state['phase'] ?? self::PHASE_IDLE;
        $round = $this->currentRound();

        // No active round -> open a new betting window
        if ($round === null || in_array($round['state'], ['settled', 'cancelled'], true)) {
            $round = $this->createRound();
            return ['action' => 'round_created', 'round_no' => (int)$round['round_no']];
        }

        switch ($phase) {
            case self::PHASE_BETTING:
                if ($this->bettingExpired($round)) {
                    return $this->startRound($round);
                }
                return ['action' => 'betting', 'remaining' => $this->remainingBetting($round)];

            case self::PHASE_RUNNING:
                return $this->tickRunning($round);

            case self::PHASE_CRASHED:
                $cooldown = (int)Settings::game('round_cooldown_seconds', 3);
                $crashedAt = $round['crashed_at'] ? strtotime((string)$round['crashed_at'] . ' UTC') : 0;
                if (microtime(true) - $crashedAt >= $cooldown) {
                    $newRound = $this->createRound();
                    return ['action' => 'round_created', 'round_no' => (int)$newRound['round_no']];
                }
                return ['action' => 'cooldown', 'remaining' => round($cooldown - (microtime(true) - $crashedAt), 2)];

            default:
                $newRound = $this->createRound();
                return ['action' => 'round_created', 'round_no' => (int)$newRound['round_no']];
        }
    }

    /* -----------------------------------------------------------------
     * Round lifecycle
     * ---------------------------------------------------------------- */

    public function createRound(): array
    {
        $bettingSeconds = (int)Settings::game('betting_seconds', 7);
        $houseEdge      = (float)Settings::game('house_edge', 0.03);
        $maxMultiplier  = (float)Settings::game('max_multiplier', 1000);

        $serverSeed = ProvablyFair::generateServerSeed();
        $clientSeed = 'avaaitor-public';
        $nonce      = 1;

        $crash = ProvablyFair::crashPoint($serverSeed, $clientSeed, $nonce, $houseEdge, $maxMultiplier);

        $roundNo = (int)($this->db->scalar('SELECT COALESCE(MAX(round_no), 0) + 1 FROM rounds') ?? 1);

        $roundId = $this->db->insert('rounds', [
            'round_no'         => $roundNo,
            'server_seed'      => $serverSeed,
            'server_seed_hash' => ProvablyFair::hashSeed($serverSeed),
            'client_seed'      => $clientSeed,
            'nonce'            => $nonce,
            'crash_point'      => $crash,
            'state'            => 'betting',
            'betting_ends_at'  => date('Y-m-d H:i:s.000', time() + $bettingSeconds),
        ]);

        $this->db->run(
            'UPDATE engine_state
                SET current_round_id = :rid, phase = :ph, phase_started_at = :now, multiplier = 1.00
              WHERE id = 1',
            ['rid' => $roundId, 'ph' => self::PHASE_BETTING, 'now' => $this->utcNow()]
        );

        Logger::info('round created', ['round_no' => $roundNo, 'crash' => $crash]);

        return $this->db->fetch('SELECT * FROM rounds WHERE id = :id', ['id' => $roundId]) ?? [];
    }

    private function bettingExpired(array $round): bool
    {
        if (empty($round['betting_ends_at'])) {
            return true;
        }
        return microtime(true) >= strtotime((string)$round['betting_ends_at'] . ' UTC');
    }

    private function remainingBetting(array $round): float
    {
        if (empty($round['betting_ends_at'])) {
            return 0.0;
        }
        return round(max(0.0, strtotime((string)$round['betting_ends_at'] . ' UTC') - microtime(true)), 2);
    }

    public function startRound(array $round): array
    {
        $this->db->run(
            'UPDATE rounds SET state = :s, started_at = :now WHERE id = :id AND state = :betting',
            ['s' => 'running', 'id' => (int)$round['id'], 'betting' => 'betting', 'now' => $this->utcNow()]
        );

        $this->db->run(
            'UPDATE engine_state SET phase = :ph, phase_started_at = :now, multiplier = 1.00 WHERE id = 1',
            ['ph' => self::PHASE_RUNNING, 'now' => $this->utcNow()]
        );

        Logger::info('round started', ['round_no' => (int)$round['round_no']]);

        return ['action' => 'round_started', 'round_no' => (int)$round['round_no']];
    }

    private function tickRunning(array $round): array
    {
        $growth     = (float)Settings::game('growth_rate', 0.06);
        $startedAt  = $round['started_at'] ? strtotime((string)$round['started_at'] . ' UTC') : time();
        $elapsed    = max(0.0, microtime(true) - $startedAt);
        $multiplier = ProvablyFair::multiplierAt($elapsed, $growth);
        $crashPoint = (float)$round['crash_point'];

        // Auto cash-outs that were reached before the crash
        $this->settleAutoCashouts($round, min($multiplier, $crashPoint));

        if ($multiplier >= $crashPoint) {
            return $this->crashRound($round);
        }

        $this->db->run(
            'UPDATE engine_state SET multiplier = :m, last_tick_at = :now WHERE id = 1',
            ['m' => min($multiplier, $crashPoint), 'now' => $this->utcNow()]
        );

        return ['action' => 'running', 'multiplier' => $multiplier, 'elapsed' => round($elapsed, 2)];
    }

    /**
     * Settle bets whose auto-cashout target has been reached.
     */
    private function settleAutoCashouts(array $round, float $currentMultiplier): void
    {
        $bets = $this->db->fetchAll(
            'SELECT * FROM bets
              WHERE round_id = :rid AND status = :placed
                AND auto_cashout IS NOT NULL
                AND auto_cashout <= :m',
            ['rid' => (int)$round['id'], 'placed' => 'placed', 'm' => $currentMultiplier]
        );

        foreach ($bets as $bet) {
            try {
                $this->cashoutBet($bet, (float)$bet['auto_cashout'], true);
            } catch (\Throwable $e) {
                // Already settled by a concurrent tick — safe to ignore.
                Logger::debug('auto cashout skipped', [
                    'bet_id' => (int)$bet['id'],
                    'reason' => $e->getMessage(),
                ]);
            }
        }
    }

    public function crashRound(array $round): array
    {
        $crashPoint = (float)$round['crash_point'];

        $this->db->run(
            'UPDATE rounds SET state = :s, crashed_at = :now WHERE id = :id',
            ['s' => 'crashed', 'id' => (int)$round['id'], 'now' => $this->utcNow()]
        );

        $this->db->run(
            'UPDATE engine_state SET phase = :ph, phase_started_at = :now, multiplier = :m WHERE id = 1',
            ['ph' => self::PHASE_CRASHED, 'm' => $crashPoint, 'now' => $this->utcNow()]
        );

        $settled = $this->settleRound($round);

        Logger::info('round crashed', ['round_no' => (int)$round['round_no'], 'crash' => $crashPoint] + $settled);

        return ['action' => 'crashed', 'crash_point' => $crashPoint] + $settled;
    }

    /**
     * Mark remaining bets as lost and finalise round totals.
     */
    public function settleRound(array $round): array
    {
        $roundId = (int)$round['id'];

        $lost = $this->db->run(
            'UPDATE bets SET status = :lost WHERE round_id = :rid AND status = :placed',
            ['lost' => 'lost', 'rid' => $roundId, 'placed' => 'placed']
        )->rowCount();

        $agg = $this->db->fetch(
            'SELECT
                COALESCE(SUM(amount), 0)  AS total_bet,
                COALESCE(SUM(payout), 0)  AS total_payout,
                COUNT(*)                  AS player_count,
                COALESCE(SUM(CASE WHEN status = :won THEN 1 ELSE 0 END), 0) AS cashout_count
             FROM bets WHERE round_id = :rid',
            ['won' => 'won', 'rid' => $roundId]
        ) ?? [];

        $totalBet    = (float)($agg['total_bet'] ?? 0);
        $totalPayout = (float)($agg['total_payout'] ?? 0);

        $this->db->run(
            'UPDATE rounds
                SET state = :s, settled_at = :now,
                    total_bet = :tb, total_payout = :tp,
                    player_count = :pc, cashout_count = :cc,
                    house_profit = :hp
              WHERE id = :id',
            [
                's'  => 'settled',
                'now' => $this->utcNow(),
                'tb' => $totalBet,
                'tp' => $totalPayout,
                'pc' => (int)($agg['player_count'] ?? 0),
                'cc' => (int)($agg['cashout_count'] ?? 0),
                'hp' => round($totalBet - $totalPayout, 2),
                'id' => $roundId,
            ]
        );

        return ['lost_bets' => $lost, 'total_bet' => $totalBet, 'total_payout' => $totalPayout];
    }

    /* -----------------------------------------------------------------
     * Betting API
     * ---------------------------------------------------------------- */

    public function placeBet(int $userId, float $amount, ?float $autoCashout = null, bool $isFreeBet = false): array
    {
        $state = $this->state();
        $round = $this->currentRound();

        if (!$round || $state['phase'] !== self::PHASE_BETTING) {
            throw new \RuntimeException('Betting is closed for this round', 409);
        }
        if ($this->bettingExpired($round)) {
            throw new \RuntimeException('Betting window has closed', 409);
        }

        $minBet = (float)Settings::game('min_bet', 10);
        $maxBet = (float)Settings::game('max_bet', 10000);

        if ($amount < $minBet) {
            throw new \RuntimeException("Minimum bet is {$minBet}", 422);
        }
        if ($amount > $maxBet) {
            throw new \RuntimeException("Maximum bet is {$maxBet}", 422);
        }
        if ($autoCashout !== null) {
            $minCashout = (float)Settings::game('min_cashout', 1.01);
            if ($autoCashout < $minCashout) {
                throw new \RuntimeException("Auto cash-out must be at least {$minCashout}x", 422);
            }
        }

        $existing = $this->db->fetch(
            'SELECT id FROM bets WHERE round_id = :rid AND user_id = :uid',
            ['rid' => (int)$round['id'], 'uid' => $userId]
        );
        if ($existing) {
            throw new \RuntimeException('You already placed a bet in this round', 409);
        }

        $betRef = $this->uuid();

        // Debit + bet insert must be atomic: never take money without a bet row.
        return $this->db->transaction(function (Database $db) use ($userId, $amount, $autoCashout, $isFreeBet, $betRef, $round): array {
            $debit = WalletService::debit(
                $userId,
                $amount,
                'bet',
                $betRef,
                (int)$round['id'],
                null,
                ['round_no' => (int)$round['round_no']]
            );

            $betId = $db->insert('bets', [
                'round_id'     => (int)$round['id'],
                'user_id'      => $userId,
                'bet_ref'      => $betRef,
                'amount'       => $amount,
                'currency'     => (string)Settings::game('currency', 'BDT'),
                'auto_cashout' => $autoCashout,
                'status'       => 'placed',
                'is_free_bet'  => $isFreeBet ? 1 : 0,
            ]);

            $db->run(
                'UPDATE transactions SET bet_id = :bid WHERE reference = :ref AND type = :t',
                ['bid' => $betId, 'ref' => $betRef, 't' => 'bet']
            );

            $db->run(
                'UPDATE rounds SET total_bet = total_bet + :amt, player_count = player_count + 1 WHERE id = :id',
                ['amt' => $amount, 'id' => (int)$round['id']]
            );

            return [
                'bet_id'       => $betId,
                'bet_ref'      => $betRef,
                'round_id'     => (int)$round['id'],
                'round_no'     => (int)$round['round_no'],
                'amount'       => $amount,
                'auto_cashout' => $autoCashout,
                'balance'      => $debit['balance'],
                'status'       => 'placed',
            ];
        });
    }

    public function cashout(int $userId, ?float $atMultiplier = null): array
    {
        $state = $this->state();
        $round = $this->currentRound();

        if (!$round || $state['phase'] !== self::PHASE_RUNNING) {
            throw new \RuntimeException('Round is not running', 409);
        }

        $bet = $this->db->fetch(
            'SELECT * FROM bets WHERE round_id = :rid AND user_id = :uid AND status = :s LIMIT 1',
            ['rid' => (int)$round['id'], 'uid' => $userId, 's' => 'placed']
        );

        if (!$bet) {
            throw new \RuntimeException('No active bet found for this round', 404);
        }

        $growth     = (float)Settings::game('growth_rate', 0.06);
        $startedAt  = $round['started_at'] ? strtotime((string)$round['started_at'] . ' UTC') : time();
        $elapsed    = max(0.0, microtime(true) - $startedAt);
        $current    = ProvablyFair::multiplierAt($elapsed, $growth);
        $crashPoint = (float)$round['crash_point'];

        if ($current >= $crashPoint) {
            throw new \RuntimeException('Round already crashed', 409);
        }

        $multiplier = $atMultiplier !== null
            ? min($atMultiplier, $current)
            : $current;

        $multiplier = max(1.01, round($multiplier, 2));

        return $this->cashoutBet($bet, $multiplier, false);
    }

    private function cashoutBet(array $bet, float $multiplier, bool $auto): array
    {
        $betId  = (int)$bet['id'];
        $amount = (float)$bet['amount'];
        $payout = round($amount * $multiplier, 2);

        // Status flip + wallet credit must be atomic, otherwise a crash between
        // the two statements would mark the bet won without paying it out.
        return $this->db->transaction(function (Database $db) use ($bet, $betId, $amount, $payout, $multiplier, $auto): array {
            $affected = $db->run(
                'UPDATE bets
                    SET status = :won, cashout_multiplier = :m, payout = :p, cashout_at = :now
                  WHERE id = :id AND status = :placed',
                ['won' => 'won', 'm' => $multiplier, 'p' => $payout, 'id' => $betId, 'placed' => 'placed', 'now' => $this->utcNow()]
            )->rowCount();

            if ($affected === 0) {
                throw new \RuntimeException('Bet already settled', 409);
            }

            $credit = WalletService::credit(
                (int)$bet['user_id'],
                $payout,
                'win',
                $bet['bet_ref'],
                (int)$bet['round_id'],
                $betId,
                ['multiplier' => $multiplier, 'auto' => $auto]
            );

            $db->run(
                'UPDATE rounds SET total_payout = total_payout + :p, cashout_count = cashout_count + 1 WHERE id = :id',
                ['p' => $payout, 'id' => (int)$bet['round_id']]
            );

            return [
                'bet_id'     => $betId,
                'multiplier' => $multiplier,
                'payout'     => $payout,
                'profit'     => round($payout - $amount, 2),
                'balance'    => $credit['balance'],
                'auto'       => $auto,
                'status'     => 'won',
            ];
        });
    }

    /* -----------------------------------------------------------------
     * History
     * ---------------------------------------------------------------- */

    public function history(int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $rows  = $this->db->fetchAll(
            "SELECT round_no, crash_point, total_bet, total_payout, player_count, settled_at
               FROM rounds
              WHERE state = 'settled'
              ORDER BY id DESC
              LIMIT {$limit}"
        );

        return array_map(static fn(array $r): array => [
            'round_no'     => (int)$r['round_no'],
            'crash_point'  => (float)$r['crash_point'],
            'total_bet'    => (float)$r['total_bet'],
            'total_payout' => (float)$r['total_payout'],
            'players'      => (int)$r['player_count'],
            'settled_at'   => $r['settled_at'],
        ], $rows);
    }

    public function activeBets(): array
    {
        $round = $this->currentRound();
        if (!$round) {
            return [];
        }

        $rows = $this->db->fetchAll(
            'SELECT b.id, b.user_id, u.username, b.amount, b.auto_cashout, b.status,
                    b.cashout_multiplier, b.payout
               FROM bets b
               JOIN users u ON u.id = b.user_id
              WHERE b.round_id = :rid
              ORDER BY b.amount DESC
              LIMIT 200',
            ['rid' => (int)$round['id']]
        );

        return array_map(static fn(array $r): array => [
            'bet_id'      => (int)$r['id'],
            'user_id'     => (int)$r['user_id'],
            'username'    => $r['username'],
            'amount'      => (float)$r['amount'],
            'auto_cashout' => $r['auto_cashout'] !== null ? (float)$r['auto_cashout'] : null,
            'status'      => $r['status'],
            'multiplier'  => $r['cashout_multiplier'] !== null ? (float)$r['cashout_multiplier'] : null,
            'payout'      => (float)$r['payout'],
        ], $rows);
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
