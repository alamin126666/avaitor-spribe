<?php
declare(strict_types=1);

namespace Avaaitor\Controllers;

use Avaaitor\Core\Settings;
use Avaaitor\Core\Request;
use Avaaitor\Core\Response;
use Avaaitor\Core\Validator;
use Avaaitor\Game\RoundEngine;

final class BetController extends BaseController
{
    private RoundEngine $engine;

    public function __construct()
    {
        parent::__construct();
        $this->engine = new RoundEngine($this->db);
    }

    /**
     * POST /api/bet  { amount, auto_cashout? }
     */
    public function place(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);

            $v = Validator::make($req->body)
                ->required('amount', 'Bet amount')
                ->numeric('amount', (float)Settings::game('min_bet', 10), (float)Settings::game('max_bet', 10000), 'Bet amount');

            if ($v->fails()) {
                Response::error('Validation failed', 422, 'VALIDATION_ERROR', $v->errors());
                return;
            }

            $autoCashout = null;
            if (isset($req->body['auto_cashout']) && $req->body['auto_cashout'] !== '' && $req->body['auto_cashout'] !== null) {
                if (!is_numeric($req->body['auto_cashout'])) {
                    Response::error('auto_cashout must be numeric', 422, 'VALIDATION_ERROR');
                    return;
                }
                $autoCashout = (float)$req->body['auto_cashout'];
            }

            $bet = $this->engine->placeBet((int)$user['id'], (float)$v->value('amount'), $autoCashout);

            Response::created($bet);
        });
    }

    /**
     * POST /api/bet/cashout  { multiplier? }
     */
    public function cashout(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);

            $multiplier = null;
            if (isset($req->body['multiplier']) && is_numeric($req->body['multiplier'])) {
                $multiplier = (float)$req->body['multiplier'];
            }

            $result = $this->engine->cashout((int)$user['id'], $multiplier);

            Response::ok($result);
        });
    }

    /**
     * POST /api/bet/cancel — cancel a bet during the betting window
     */
    public function cancel(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);

            $state = $this->engine->state();
            $round = $this->engine->currentRound();

            if (!$round || $state['phase'] !== RoundEngine::PHASE_BETTING) {
                Response::error('Betting window is closed — cannot cancel', 409, 'CONFLICT');
                return;
            }

            $bet = $this->db->fetch(
                'SELECT * FROM bets WHERE round_id = :rid AND user_id = :uid AND status = :s LIMIT 1',
                ['rid' => (int)$round['id'], 'uid' => (int)$user['id'], 's' => 'placed']
            );

            if (!$bet) {
                Response::error('No cancellable bet found', 404, 'NOT_FOUND');
                return;
            }

            $this->db->transaction(function () use ($bet): void {
                $this->db->run(
                    'UPDATE bets SET status = :c WHERE id = :id AND status = :placed',
                    ['c' => 'cancelled', 'id' => (int)$bet['id'], 'placed' => 'placed']
                );

                \Avaaitor\Game\WalletService::credit(
                    (int)$bet['user_id'],
                    (float)$bet['amount'],
                    'refund',
                    (string)$bet['bet_ref'],
                    (int)$bet['round_id'],
                    (int)$bet['id'],
                    ['reason' => 'bet_cancelled']
                );

                $this->db->run(
                    'UPDATE rounds SET total_bet = GREATEST(0, total_bet - :amt),
                            player_count = GREATEST(0, player_count - 1)
                      WHERE id = :id',
                    ['amt' => (float)$bet['amount'], 'id' => (int)$bet['round_id']]
                );
            });

            Response::ok([
                'bet_id'  => (int)$bet['id'],
                'status'  => 'cancelled',
                'refunded' => (float)$bet['amount'],
                'balance' => \Avaaitor\Game\WalletService::balance((int)$user['id']),
            ]);
        });
    }

    /**
     * GET /api/bet/my — current round bet for the authenticated user
     */
    public function my(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user  = $this->requireUser($req);
            $round = $this->engine->currentRound();

            if (!$round) {
                Response::ok(null);
                return;
            }

            $bet = $this->db->fetch(
                'SELECT * FROM bets WHERE round_id = :rid AND user_id = :uid LIMIT 1',
                ['rid' => (int)$round['id'], 'uid' => (int)$user['id']]
            );

            if (!$bet) {
                Response::ok(null);
                return;
            }

            Response::ok([
                'bet_id'      => (int)$bet['id'],
                'round_no'    => (int)$round['round_no'],
                'amount'      => (float)$bet['amount'],
                'auto_cashout' => $bet['auto_cashout'] !== null ? (float)$bet['auto_cashout'] : null,
                'status'      => $bet['status'],
                'multiplier'  => $bet['cashout_multiplier'] !== null ? (float)$bet['cashout_multiplier'] : null,
                'payout'      => (float)$bet['payout'],
            ]);
        });
    }

    /**
     * GET /api/bet/history?limit=50
     */
    public function history(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user  = $this->requireUser($req);
            $limit = max(1, min(200, (int)($req->query['limit'] ?? 50)));

            $rows = $this->db->fetchAll(
                "SELECT b.id, b.bet_ref, b.amount, b.auto_cashout, b.cashout_multiplier,
                        b.payout, b.status, b.created_at, r.round_no, r.crash_point
                   FROM bets b
                   JOIN rounds r ON r.id = b.round_id
                  WHERE b.user_id = :uid
                  ORDER BY b.id DESC
                  LIMIT {$limit}",
                ['uid' => (int)$user['id']]
            );

            $stats = $this->db->fetch(
                "SELECT
                    COUNT(*) AS total_bets,
                    COALESCE(SUM(amount), 0) AS total_wagered,
                    COALESCE(SUM(payout), 0) AS total_won,
                    COALESCE(MAX(cashout_multiplier), 0) AS best_multiplier
                 FROM bets WHERE user_id = :uid",
                ['uid' => (int)$user['id']]
            ) ?? [];

            Response::ok([
                'bets' => array_map(static fn(array $r): array => [
                    'bet_id'      => (int)$r['id'],
                    'bet_ref'     => $r['bet_ref'],
                    'round_no'    => (int)$r['round_no'],
                    'amount'      => (float)$r['amount'],
                    'auto_cashout' => $r['auto_cashout'] !== null ? (float)$r['auto_cashout'] : null,
                    'multiplier'  => $r['cashout_multiplier'] !== null ? (float)$r['cashout_multiplier'] : null,
                    'payout'      => (float)$r['payout'],
                    'status'      => $r['status'],
                    'crash_point' => (float)$r['crash_point'],
                    'created_at'  => $r['created_at'],
                ], $rows),
                'stats' => [
                    'total_bets'      => (int)($stats['total_bets'] ?? 0),
                    'total_wagered'   => (float)($stats['total_wagered'] ?? 0),
                    'total_won'       => (float)($stats['total_won'] ?? 0),
                    'best_multiplier' => (float)($stats['best_multiplier'] ?? 0),
                ],
            ]);
        });
    }
}
