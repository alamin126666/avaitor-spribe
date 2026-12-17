<?php
declare(strict_types=1);

namespace Avaaitor\Controllers;

use Avaaitor\Core\Request;
use Avaaitor\Core\Response;

final class LeaderboardController extends BaseController
{
    /**
     * GET /api/game/leaderboard?period=today|week|all&limit=20
     */
    public function index(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $limit  = max(1, min(100, (int)($req->query['limit'] ?? 20)));
            $period = (string)($req->query['period'] ?? 'today');

            $from = match ($period) {
                'week'  => date('Y-m-d', strtotime('-7 days')),
                'month' => date('Y-m-d', strtotime('-30 days')),
                'all'   => '1970-01-01',
                default => date('Y-m-d'),
            };

            $rows = $this->db->fetchAll(
                "SELECT b.user_id, u.username,
                        COALESCE(SUM(b.amount), 0)  AS total_bet,
                        COALESCE(SUM(b.payout), 0)  AS total_win,
                        COALESCE(MAX(b.cashout_multiplier), 0) AS best_multiplier,
                        COUNT(*) AS rounds
                   FROM bets b
                   JOIN users u ON u.id = b.user_id
                  WHERE b.created_at >= :from
                    AND b.status IN ('won','lost')
                  GROUP BY b.user_id, u.username
                  ORDER BY total_win DESC
                  LIMIT {$limit}",
                ['from' => $from . ' 00:00:00']
            );

            $rank = 0;
            Response::ok([
                'period' => $period,
                'from'   => $from,
                'entries' => array_map(static function (array $r) use (&$rank): array {
                    $rank++;
                    return [
                        'rank'            => $rank,
                        'user_id'         => (int)$r['user_id'],
                        'username'        => $r['username'],
                        'total_bet'       => (float)$r['total_bet'],
                        'total_win'       => (float)$r['total_win'],
                        'profit'          => round((float)$r['total_win'] - (float)$r['total_bet'], 2),
                        'best_multiplier' => (float)$r['best_multiplier'],
                        'rounds'          => (int)$r['rounds'],
                    ];
                }, $rows),
            ]);
        });
    }
}
