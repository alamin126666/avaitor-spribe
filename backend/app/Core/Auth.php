<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Authentication: register, login, token issue/verify, middleware.
 */
final class Auth
{
    public static function hashPassword(string $plain): string
    {
        // PHP 8.4+ represents PASSWORD_* constants as strings ("2y", "argon2id"),
        // so the value must NOT be cast to int — that would yield 0 and make
        // password_hash() fail with "must be a valid password hashing algorithm".
        $algo = Config::get('security.password_algo', PASSWORD_BCRYPT);
        if (is_int($algo)) {
            $algo = (string)$algo;
        }
        if (!is_string($algo) || $algo === '' || !in_array($algo, password_algos(), true)) {
            $algo = PASSWORD_BCRYPT;
        }

        $options = [];
        if ($algo === PASSWORD_BCRYPT) {
            $options['cost'] = max(4, min(31, (int)Config::get('security.password_cost', 12)));
        } elseif ($algo === PASSWORD_ARGON2ID || $algo === PASSWORD_ARGON2I) {
            $options['memory_cost'] = (int)Config::get('security.password_memory', 65536);
            $options['time_cost']   = (int)Config::get('security.password_time', 4);
            $options['threads']     = (int)Config::get('security.password_threads', 2);
        }

        $hash = password_hash($plain, $algo, $options);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Password hashing failed', 500);
        }

        return $hash;
    }

    public static function register(array $input): array
    {
        $db = Database::get();

        $username = strtolower(trim((string)$input['username']));
        $email    = isset($input['email']) ? strtolower(trim((string)$input['email'])) : null;
        $password = (string)$input['password'];
        $currency = strtoupper((string)($input['currency'] ?? Config::get('game.currency', 'BDT')));

        if ($db->fetch('SELECT id FROM users WHERE username = :u', ['u' => $username])) {
            throw new \RuntimeException('Username already taken', 409);
        }
        if ($email !== null && $email !== '' && $db->fetch('SELECT id FROM users WHERE email = :e', ['e' => $email])) {
            throw new \RuntimeException('Email already registered', 409);
        }

        return $db->transaction(function (Database $db) use ($username, $email, $password, $currency, $input): array {
            $userId = $db->insert('users', [
                'username'      => $username,
                'email'         => $email ?: null,
                'password_hash' => self::hashPassword($password),
                'display_name'  => $input['display_name'] ?? ucfirst($username),
                'currency'      => $currency,
                'role'          => 'player',
                'status'        => 'active',
                'operator_code' => $input['operator_code'] ?? 'AVAAITOR',
                'lang'          => $input['lang'] ?? 'en',
            ]);

            $db->insert('wallets', [
                'user_id'  => $userId,
                'currency' => $currency,
                'balance'  => (float)($input['initial_balance'] ?? 0),
            ]);

            $user = $db->fetch('SELECT * FROM users WHERE id = :id', ['id' => $userId]);
            return $user ?? [];
        });
    }

    public static function login(string $username, string $password, string $ip = '', string $ua = ''): array
    {
        $db = Database::get();

        $user = $db->fetch(
            'SELECT * FROM users WHERE username = :u OR email = :e LIMIT 1',
            ['u' => strtolower(trim($username)), 'e' => strtolower(trim($username))]
        );

        if (!$user) {
            throw new \RuntimeException('Invalid credentials', 401);
        }

        if ($user['status'] !== 'active') {
            throw new \RuntimeException('Account is ' . $user['status'], 403);
        }

        if (!empty($user['locked_until']) && strtotime((string)$user['locked_until']) > time()) {
            throw new \RuntimeException('Account temporarily locked. Try again later.', 423);
        }

        if (!password_verify($password, (string)$user['password_hash'])) {
            $attempts = (int)$user['failed_attempts'] + 1;
            $max      = (int)Config::get('security.max_login_attempts', 5);
            $lockMins = (int)Config::get('security.lockout_minutes', 15);

            $update = ['failed_attempts' => $attempts];
            if ($attempts >= $max) {
                $update['locked_until']   = date('Y-m-d H:i:s', time() + $lockMins * 60);
                $update['failed_attempts'] = 0;
            }
            $db->update('users', $update, 'id = :id', ['id' => $user['id']]);

            throw new \RuntimeException('Invalid credentials', 401);
        }

        $db->update('users', [
            'failed_attempts' => 0,
            'locked_until'    => null,
            'last_login_at'   => date('Y-m-d H:i:s'),
            'last_login_ip'   => $ip,
        ], 'id = :id', ['id' => $user['id']]);

        $token = self::issueToken($user, $ip, $ua);

        return [
            'user'  => self::publicUser($user),
            'token' => $token,
        ];
    }

    public static function issueToken(array $user, string $ip = '', string $ua = ''): string
    {
        $db  = Database::get();
        $ttl = (int)Config::get('jwt.ttl', 604800);

        $token = Jwt::encode([
            'sub'      => (int)$user['id'],
            'username' => $user['username'],
            'role'     => $user['role'],
            'currency' => $user['currency'],
        ], $ttl);

        $db->insert('sessions', [
            'id'         => bin2hex(random_bytes(16)),
            'user_id'    => (int)$user['id'],
            'token_hash' => hash('sha256', $token),
            'ip'         => $ip ?: null,
            'user_agent' => $ua ?: null,
            'expires_at' => date('Y-m-d H:i:s', time() + $ttl),
        ]);

        return $token;
    }

    public static function userFromToken(?string $token): ?array
    {
        if ($token === null || $token === '') {
            return null;
        }

        $payload = Jwt::decode($token);
        if ($payload === null || !isset($payload['sub'])) {
            return null;
        }

        $db   = Database::get();
        $user = $db->fetch('SELECT * FROM users WHERE id = :id LIMIT 1', ['id' => (int)$payload['sub']]);

        if (!$user || $user['status'] !== 'active') {
            return null;
        }

        return $user;
    }

    public static function revoke(?string $token): void
    {
        if ($token === null || $token === '') {
            return;
        }
        Database::get()->update(
            'sessions',
            ['revoked_at' => date('Y-m-d H:i:s')],
            'token_hash = :h',
            ['h' => hash('sha256', $token)]
        );
    }

    public static function publicUser(array $user): array
    {
        return [
            'id'           => (int)$user['id'],
            'username'     => $user['username'],
            'display_name' => $user['display_name'] ?? $user['username'],
            'email'        => $user['email'] ?? null,
            'avatar'       => $user['avatar'] ?? null,
            'currency'     => $user['currency'],
            'role'         => $user['role'],
            'status'       => $user['status'],
            'lang'         => $user['lang'] ?? 'en',
        ];
    }

    /**
     * Router middleware: require a valid bearer token.
     */
    public static function middleware(): callable
    {
        return static function (Request $req, callable $next): void {
            $user = self::userFromToken($req->bearerToken());
            if ($user === null) {
                Response::error('Unauthorized — valid token required', 401, 'UNAUTHORIZED');
                return;
            }
            $req->user = $user;
            $next($req);
        };
    }

    /**
     * Router middleware: require admin role.
     */
    public static function adminMiddleware(): callable
    {
        return static function (Request $req, callable $next): void {
            $user = self::userFromToken($req->bearerToken());
            if ($user === null) {
                Response::error('Unauthorized', 401, 'UNAUTHORIZED');
                return;
            }
            if (!in_array($user['role'], ['admin', 'operator'], true)) {
                Response::error('Forbidden — admin access required', 403, 'FORBIDDEN');
                return;
            }
            $req->user = $user;
            $next($req);
        };
    }
}
