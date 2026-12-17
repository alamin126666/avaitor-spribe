<?php
declare(strict_types=1);

namespace Avaaitor\Game;

use Avaaitor\Core\Database;

/**
 * Wallet operations — atomic, ledger-backed.
 */
final class WalletService
{
    public static function forUser(int $userId, ?string $currency = null): array
    {
        $db       = Database::get();
        $currency = $currency ?? (string)\Avaaitor\Core\Config::get('game.currency', 'BDT');

        $wallet = $db->fetch(
            'SELECT * FROM wallets WHERE user_id = :u AND currency = :c LIMIT 1',
            ['u' => $userId, 'c' => $currency]
        );

        if (!$wallet) {
            $db->insert('wallets', [
                'user_id'  => $userId,
                'currency' => $currency,
                'balance'  => 0,
            ]);
            $wallet = $db->fetch(
                'SELECT * FROM wallets WHERE user_id = :u AND currency = :c LIMIT 1',
                ['u' => $userId, 'c' => $currency]
            );
        }

        return $wallet ?? [];
    }

    /**
     * Debit (bet / withdraw). Throws when insufficient funds.
     */
    public static function debit(
        int $userId,
        float $amount,
        string $type,
        ?string $reference = null,
        ?int $roundId = null,
        ?int $betId = null,
        array $meta = []
    ): array {
        if ($amount <= 0) {
            throw new \RuntimeException('Amount must be positive', 422);
        }

        $db = Database::get();

        return $db->transaction(function (Database $db) use ($userId, $amount, $type, $reference, $roundId, $betId, $meta): array {
            $wallet = $db->fetch(
                'SELECT * FROM wallets WHERE user_id = :u ORDER BY id LIMIT 1 FOR UPDATE',
                ['u' => $userId]
            );

            if (!$wallet) {
                throw new \RuntimeException('Wallet not found', 404);
            }

            $before = (float)$wallet['balance'];
            if ($before + 1e-9 < $amount) {
                throw new \RuntimeException('Insufficient balance', 402);
            }

            $after = round($before - $amount, 2);

            // `total_bet` is a lifetime wagering counter, not a spend counter.
            // Withdrawals and admin adjustments must not inflate it.
            if ($type === 'bet') {
                $db->run(
                    'UPDATE wallets
                        SET balance = :bal, total_bet = total_bet + :amt, version = version + 1
                      WHERE id = :id',
                    ['bal' => $after, 'amt' => $amount, 'id' => $wallet['id']]
                );
            } else {
                $db->run(
                    'UPDATE wallets
                        SET balance = :bal, version = version + 1
                      WHERE id = :id',
                    ['bal' => $after, 'id' => $wallet['id']]
                );
            }

            $db->insert('transactions', [
                'user_id'        => $userId,
                'wallet_id'      => (int)$wallet['id'],
                'type'           => $type,
                'amount'         => -$amount,
                'balance_before' => $before,
                'balance_after'  => $after,
                'currency'       => $wallet['currency'],
                'reference'      => $reference,
                'round_id'       => $roundId,
                'bet_id'         => $betId,
                'meta'           => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);

            return ['balance' => $after, 'before' => $before, 'wallet_id' => (int)$wallet['id']];
        });
    }

    /**
     * Credit (win / deposit / refund).
     */
    public static function credit(
        int $userId,
        float $amount,
        string $type,
        ?string $reference = null,
        ?int $roundId = null,
        ?int $betId = null,
        array $meta = []
    ): array {
        if ($amount <= 0) {
            throw new \RuntimeException('Amount must be positive', 422);
        }

        $db = Database::get();

        return $db->transaction(function (Database $db) use ($userId, $amount, $type, $reference, $roundId, $betId, $meta): array {
            $wallet = $db->fetch(
                'SELECT * FROM wallets WHERE user_id = :u ORDER BY id LIMIT 1 FOR UPDATE',
                ['u' => $userId]
            );

            if (!$wallet) {
                throw new \RuntimeException('Wallet not found', 404);
            }

            $before = (float)$wallet['balance'];
            $after  = round($before + $amount, 2);

            // `total_win` is a lifetime winnings counter, not a cash-in counter.
            // Deposits, refunds and admin adjustments must not inflate it.
            if ($type === 'win') {
                $db->run(
                    'UPDATE wallets
                        SET balance = :bal, total_win = total_win + :amt, version = version + 1
                      WHERE id = :id',
                    ['bal' => $after, 'amt' => $amount, 'id' => $wallet['id']]
                );
            } else {
                $db->run(
                    'UPDATE wallets
                        SET balance = :bal, version = version + 1
                      WHERE id = :id',
                    ['bal' => $after, 'id' => $wallet['id']]
                );
            }

            $db->insert('transactions', [
                'user_id'        => $userId,
                'wallet_id'      => (int)$wallet['id'],
                'type'           => $type,
                'amount'         => $amount,
                'balance_before' => $before,
                'balance_after'  => $after,
                'currency'       => $wallet['currency'],
                'reference'      => $reference,
                'round_id'       => $roundId,
                'bet_id'         => $betId,
                'meta'           => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);

            return ['balance' => $after, 'before' => $before, 'wallet_id' => (int)$wallet['id']];
        });
    }

    public static function balance(int $userId): float
    {
        $db  = Database::get();
        $bal = $db->scalar('SELECT balance FROM wallets WHERE user_id = :u ORDER BY id LIMIT 1', ['u' => $userId]);
        return (float)($bal ?? 0);
    }

    public static function summary(int $userId): array
    {
        $wallet = self::forUser($userId);
        return [
            'balance'       => (float)($wallet['balance'] ?? 0),
            'bonus_balance' => (float)($wallet['bonus_balance'] ?? 0),
            'currency'      => $wallet['currency'] ?? 'BDT',
            'total_bet'     => (float)($wallet['total_bet'] ?? 0),
            'total_win'     => (float)($wallet['total_win'] ?? 0),
        ];
    }
}
