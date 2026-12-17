<?php
declare(strict_types=1);

namespace Avaaitor\Controllers;

use Avaaitor\Core\Config;
use Avaaitor\Core\Request;
use Avaaitor\Core\Response;
use Avaaitor\Core\Settings;
use Avaaitor\Game\RoundEngine;
use Avaaitor\Game\WalletService;

final class AdminController extends BaseController
{
    /**
     * GET /api/admin/stats
     */
    public function stats(Request $req): void
    {
        $this->handle(function (): void {
            $engine = new RoundEngine($this->db);

            $totals = $this->db->fetch(
                "SELECT
                    (SELECT COUNT(*) FROM users)                    AS users,
                    (SELECT COUNT(*) FROM users WHERE status='active') AS active_users,
                    (SELECT COUNT(*) FROM rounds)                   AS rounds,
                    (SELECT COUNT(*) FROM bets)                     AS bets,
                    (SELECT COALESCE(SUM(amount),0) FROM bets)      AS wagered,
                    (SELECT COALESCE(SUM(payout),0) FROM bets)      AS paid_out,
                    (SELECT COALESCE(SUM(balance),0) FROM wallets)  AS liability"
            ) ?? [];

            $today = $this->db->fetch(
                "SELECT
                    COUNT(*) AS bets,
                    COALESCE(SUM(amount),0) AS wagered,
                    COALESCE(SUM(payout),0) AS paid_out
                  FROM bets WHERE created_at >= CURDATE()"
            ) ?? [];

            Response::ok([
                'engine'  => $engine->snapshot(),
                'totals'  => [
                    'users'        => (int)($totals['users'] ?? 0),
                    'active_users' => (int)($totals['active_users'] ?? 0),
                    'rounds'       => (int)($totals['rounds'] ?? 0),
                    'bets'         => (int)($totals['bets'] ?? 0),
                    'wagered'      => (float)($totals['wagered'] ?? 0),
                    'paid_out'     => (float)($totals['paid_out'] ?? 0),
                    'house_profit' => round((float)($totals['wagered'] ?? 0) - (float)($totals['paid_out'] ?? 0), 2),
                    'liability'    => (float)($totals['liability'] ?? 0),
                ],
                'today'   => [
                    'bets'         => (int)($today['bets'] ?? 0),
                    'wagered'      => (float)($today['wagered'] ?? 0),
                    'paid_out'     => (float)($today['paid_out'] ?? 0),
                    'house_profit' => round((float)($today['wagered'] ?? 0) - (float)($today['paid_out'] ?? 0), 2),
                ],
                'settings' => Settings::all(),
            ]);
        });
    }

    /**
     * GET /api/admin/settings
     */
    public function getSettings(Request $req): void
    {
        $this->handle(function (): void {
            Response::ok([
                'settings' => Settings::all(),
                'defaults' => Config::get('game'),
            ]);
        });
    }

    /**
     * PUT /api/admin/settings  { key: value, ... }
     */
    public function updateSettings(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $allowed = [
                'betting_seconds', 'round_cooldown_seconds', 'min_bet', 'max_bet',
                'max_auto_cashout', 'house_edge', 'growth_rate', 'crash_cap',
                'engine_enabled', 'chat_enabled', 'maintenance', 'currency',
                'currency_symbol', 'currency_precision', 'min_cashout',
                'max_multiplier', 'history_size',
            ];

            $updates = [];
            foreach ($req->body as $key => $value) {
                if (in_array((string)$key, $allowed, true)) {
                    $updates[(string)$key] = is_bool($value) ? ($value ? '1' : '0') : (string)$value;
                }
            }

            if ($updates === []) {
                Response::error('No valid settings supplied', 422, 'VALIDATION_ERROR', ['allowed' => $allowed]);
                return;
            }

            Settings::setMany($updates);

            Response::ok(['updated' => array_keys($updates), 'settings' => Settings::all()]);
        });
    }

    /**
     * GET /api/admin/users?limit=50&search=
     */
    public function users(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $limit  = max(1, min(200, (int)($req->query['limit'] ?? 50)));
            $search = trim((string)($req->query['search'] ?? ''));

            $sql    = 'SELECT u.id, u.username, u.email, u.currency, u.role, u.status,
                              u.last_login_at, u.created_at,
                              COALESCE(w.balance, 0) AS balance
                         FROM users u
                    LEFT JOIN wallets w ON w.user_id = u.id';
            $params = [];

            if ($search !== '') {
                $sql .= ' WHERE u.username LIKE :s OR u.email LIKE :s';
                $params['s'] = '%' . $search . '%';
            }

            $sql .= " ORDER BY u.id DESC LIMIT {$limit}";

            Response::ok(['users' => $this->db->fetchAll($sql, $params)]);
        });
    }

    /**
     * POST /api/admin/users/{id}/balance  { amount, type: credit|debit, reason? }
     */
    public function adjustBalance(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $userId = (int)($req->params['id'] ?? 0);
            $amount = (float)($req->input('amount') ?? 0);
            $type   = (string)($req->input('type') ?? 'credit');
            $reason = (string)($req->input('reason') ?? 'admin_adjustment');

            if ($userId <= 0 || $amount <= 0) {
                Response::error('userId and a positive amount are required', 422, 'VALIDATION_ERROR');
                return;
            }

            $user = $this->db->fetch('SELECT id FROM users WHERE id = :id', ['id' => $userId]);
            if (!$user) {
                Response::error('User not found', 404, 'NOT_FOUND');
                return;
            }

            $result = $type === 'debit'
                ? WalletService::debit($userId, $amount, 'adjustment', $reason, null, null, ['admin' => true])
                : WalletService::credit($userId, $amount, 'adjustment', $reason, null, null, ['admin' => true]);

            Response::ok([
                'user_id' => $userId,
                'type'    => $type,
                'amount'  => $amount,
                'balance' => $result['balance'],
            ]);
        });
    }

    /**
     * POST /api/admin/engine/tick — force one engine tick (debugging)
     */
    public function forceTick(Request $req): void
    {
        $this->handle(function (): void {
            $engine = new RoundEngine($this->db);
            Response::ok([
                'tick'  => $engine->tick(),
                'state' => $engine->snapshot(),
            ]);
        });
    }

    /**
     * POST /api/admin/engine/reset — return the engine to idle
     */
    public function resetEngine(Request $req): void
    {
        $this->handle(function (): void {
            $this->db->run(
                "UPDATE rounds SET state = 'cancelled'
                  WHERE state IN ('waiting','betting','running')"
            );
            $this->db->run(
                "UPDATE engine_state
                    SET current_round_id = NULL, phase = 'idle', multiplier = 1.00,
                        phase_started_at = :now, cron_lock = NULL, cron_lock_until = NULL
                  WHERE id = 1",
                ['now' => gmdate('Y-m-d H:i:s.000')]
            );

            Response::ok(['reset' => true, 'state' => (new RoundEngine($this->db))->snapshot()]);
        });
    }
}
