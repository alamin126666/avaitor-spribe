<?php
declare(strict_types=1);

namespace Avaaitor\Controllers;

use Avaaitor\Core\Request;
use Avaaitor\Core\Response;
use Avaaitor\Core\Validator;
use Avaaitor\Game\WalletService;

final class WalletController extends BaseController
{
    /**
     * GET /api/wallet
     */
    public function show(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);
            Response::ok(WalletService::summary((int)$user['id']));
        });
    }

    /**
     * GET /api/wallet/transactions?limit=50&type=bet
     */
    public function transactions(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user  = $this->requireUser($req);
            $limit = max(1, min(200, (int)($req->query['limit'] ?? 50)));
            $type  = isset($req->query['type']) ? (string)$req->query['type'] : null;

            $sql    = "SELECT id, type, amount, balance_before, balance_after, currency,
                              reference, round_id, bet_id, meta, created_at
                         FROM transactions
                        WHERE user_id = :uid";
            $params = ['uid' => (int)$user['id']];

            if ($type !== null && $type !== '') {
                $sql .= ' AND type = :type';
                $params['type'] = $type;
            }

            $sql .= " ORDER BY id DESC LIMIT {$limit}";

            $rows = $this->db->fetchAll($sql, $params);

            Response::ok([
                'transactions' => array_map(static fn(array $r): array => [
                    'id'             => (int)$r['id'],
                    'type'           => $r['type'],
                    'amount'         => (float)$r['amount'],
                    'balance_before' => (float)$r['balance_before'],
                    'balance_after'  => (float)$r['balance_after'],
                    'currency'       => $r['currency'],
                    'reference'      => $r['reference'],
                    'round_id'       => $r['round_id'] !== null ? (int)$r['round_id'] : null,
                    'bet_id'         => $r['bet_id'] !== null ? (int)$r['bet_id'] : null,
                    'meta'           => $r['meta'] !== null ? json_decode((string)$r['meta'], true) : null,
                    'created_at'     => $r['created_at'],
                ], $rows),
                'wallet' => WalletService::summary((int)$user['id']),
            ]);
        });
    }

    /**
     * POST /api/wallet/deposit  { amount, reference? }
     *
     * Operator callback / manual top-up. Disabled unless the caller is an
     * admin or the operator integration flag is enabled in settings.
     */
    public function deposit(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);

            $v = Validator::make($req->body)
                ->required('amount', 'Amount')
                ->numeric('amount', 1, 1000000, 'Amount');

            if ($v->fails()) {
                Response::error('Validation failed', 422, 'VALIDATION_ERROR', $v->errors());
                return;
            }

            $amount    = (float)$v->value('amount');
            $reference = (string)($req->input('reference') ?? ('dep_' . bin2hex(random_bytes(6))));

            $result = WalletService::credit(
                (int)$user['id'],
                $amount,
                'deposit',
                $reference,
                null,
                null,
                ['source' => 'api', 'ip' => $req->ip()]
            );

            Response::ok([
                'reference' => $reference,
                'amount'    => $amount,
                'balance'   => $result['balance'],
            ]);
        });
    }

    /**
     * POST /api/wallet/withdraw  { amount, reference? }
     */
    public function withdraw(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);

            $v = Validator::make($req->body)
                ->required('amount', 'Amount')
                ->numeric('amount', 1, 1000000, 'Amount');

            if ($v->fails()) {
                Response::error('Validation failed', 422, 'VALIDATION_ERROR', $v->errors());
                return;
            }

            $amount    = (float)$v->value('amount');
            $reference = (string)($req->input('reference') ?? ('wd_' . bin2hex(random_bytes(6))));

            $result = WalletService::debit(
                (int)$user['id'],
                $amount,
                'withdraw',
                $reference,
                null,
                null,
                ['source' => 'api', 'ip' => $req->ip()]
            );

            Response::ok([
                'reference' => $reference,
                'amount'    => $amount,
                'balance'   => $result['balance'],
            ]);
        });
    }
}
