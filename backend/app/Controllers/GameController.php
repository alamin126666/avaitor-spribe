<?php
declare(strict_types=1);

namespace Avaaitor\Controllers;

use Avaaitor\Core\Config;
use Avaaitor\Core\Request;
use Avaaitor\Core\Response;
use Avaaitor\Core\Settings;
use Avaaitor\Game\ProvablyFair;
use Avaaitor\Game\RoundEngine;

final class GameController extends BaseController
{
    private RoundEngine $engine;

    public function __construct()
    {
        parent::__construct();
        $this->engine = new RoundEngine($this->db);
    }

    /**
     * GET /api/game/state — full snapshot (phase, multiplier, countdown, seed hash)
     */
    public function state(Request $req): void
    {
        $this->handle(function (): void {
            Response::ok($this->engine->snapshot());
        });
    }

    /**
     * GET /api/game/init — client bootstrap (config + state + history)
     */
    public function init(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $req->user;

            $payload = [
                'config' => [
                    'currency'          => (string)Settings::game('currency', 'BDT'),
                    'currency_symbol'   => (string)Settings::game('currency_symbol', '৳'),
                    'currency_precision' => (int)Settings::game('currency_precision', 2),
                    'min_bet'           => (float)Settings::game('min_bet', 10),
                    'max_bet'           => (float)Settings::game('max_bet', 10000),
                    'min_cashout'       => (float)Settings::game('min_cashout', 1.01),
                    'max_multiplier'    => (float)Settings::game('max_multiplier', 1000),
                    'betting_seconds'   => (int)Settings::game('betting_seconds', 7),
                    'growth_rate'       => (float)Settings::game('growth_rate', 0.06),
                    'house_edge'        => (float)Settings::game('house_edge', 0.03),
                    'history_size'      => (int)Settings::game('history_size', 30),
                    'chat_enabled'      => (bool)Settings::get('chat_enabled', true),
                    'engine_enabled'    => (bool)Settings::get('engine_enabled', true),
                    'ping_interval_ms'  => 5000,
                ],
                'state'   => $this->engine->snapshot(),
                'history' => $this->engine->history((int)Settings::game('history_size', 30)),
                'bets'    => $this->engine->activeBets(),
            ];

            if ($user !== null) {
                $payload['user']   = \Avaaitor\Core\Auth::publicUser($user);
                $payload['wallet'] = \Avaaitor\Game\WalletService::summary((int)$user['id']);
                $payload['my_bet'] = $this->myBet((int)$user['id']);
            }

            Response::ok($payload);
        });
    }

    /**
     * GET /api/game/history
     */
    public function history(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $limit = (int)($req->query['limit'] ?? 30);
            Response::ok($this->engine->history($limit));
        });
    }

    /**
     * GET /api/game/bets — live bets in the current round
     */
    public function bets(Request $req): void
    {
        $this->handle(function (): void {
            Response::ok($this->engine->activeBets());
        });
    }

    /**
     * GET /api/game/verify/{roundNo} — provably fair proof
     */
    public function verify(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $roundNo = (int)($req->params['roundNo'] ?? 0);
            $round   = $this->db->fetch('SELECT * FROM rounds WHERE round_no = :n LIMIT 1', ['n' => $roundNo]);

            if (!$round) {
                Response::error('Round not found', 404, 'NOT_FOUND');
                return;
            }

            $proof = ProvablyFair::proof($round);
            $proof['verified'] = ProvablyFair::verify(
                (string)$round['server_seed'],
                (string)$round['client_seed'],
                (int)$round['nonce'],
                (float)$round['crash_point'],
                (float)Settings::game('house_edge', 0.03),
                (float)Settings::game('max_multiplier', 1000)
            );

            Response::ok($proof);
        });
    }

    /**
     * GET /api/game/health — engine heartbeat for uptime monitors
     */
    public function health(Request $req): void
    {
        $this->handle(function (): void {
            $state = $this->engine->state();
            $last  = $state['last_cron_at'] ?? null;
            $lag   = $last ? (time() - strtotime((string)$last . ' UTC')) : null;

            $healthy = $lag !== null && $lag < 15;

            Response::json([
                'success' => true,
                'data'    => [
                    'status'        => $healthy ? 'healthy' : 'stale',
                    'phase'         => $state['phase'] ?? 'unknown',
                    'round_id'      => $state['current_round_id'] ?? null,
                    'last_cron_at'  => $last,
                    'cron_lag_sec'  => $lag,
                    'server_time'   => date('c'),
                    'php_version'   => PHP_VERSION,
                    'db'            => $this->dbConnected(),
                ],
            ], $healthy ? 200 : 503);
        });
    }

    private function dbConnected(): bool
    {
        try {
            $this->db->scalar('SELECT 1');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function myBet(int $userId): ?array
    {
        $round = $this->engine->currentRound();
        if (!$round) {
            return null;
        }
        $bet = $this->db->fetch(
            'SELECT * FROM bets WHERE round_id = :rid AND user_id = :uid LIMIT 1',
            ['rid' => (int)$round['id'], 'uid' => $userId]
        );
        if (!$bet) {
            return null;
        }
        return [
            'bet_id'     => (int)$bet['id'],
            'amount'     => (float)$bet['amount'],
            'auto_cashout' => $bet['auto_cashout'] !== null ? (float)$bet['auto_cashout'] : null,
            'status'     => $bet['status'],
            'multiplier' => $bet['cashout_multiplier'] !== null ? (float)$bet['cashout_multiplier'] : null,
            'payout'     => (float)$bet['payout'],
        ];
    }
}
