<?php
declare(strict_types=1);

namespace Avaaitor\Controllers;

use Avaaitor\Core\Auth;
use Avaaitor\Core\Request;
use Avaaitor\Core\Response;
use Avaaitor\Core\Validator;
use Avaaitor\Game\WalletService;

final class AuthController extends BaseController
{
    public function register(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $v = Validator::make($req->body)
                ->required('username', 'Username')
                ->string('username', 3, 32, 'Username')
                ->regex('username', '/^[a-zA-Z0-9_]+$/', 'Username may only contain letters, numbers and underscore')
                ->required('password', 'Password')
                ->string('password', 8, 128, 'Password')
                ->email('email', 'Email');

            if ($v->fails()) {
                Response::error('Validation failed', 422, 'VALIDATION_ERROR', $v->errors());
                return;
            }

            $user = Auth::register([
                'username'    => $v->value('username'),
                'password'    => $v->value('password'),
                'email'       => $v->value('email'),
                'display_name' => $req->input('display_name'),
                'currency'    => $req->input('currency', 'BDT'),
                'lang'        => $req->input('lang', 'en'),
            ]);

            $token = Auth::issueToken($user, $req->ip(), $req->userAgent());

            Response::created([
                'user'    => Auth::publicUser($user),
                'token'   => $token,
                'wallet'  => WalletService::summary((int)$user['id']),
            ]);
        });
    }

    public function login(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $v = Validator::make($req->body)
                ->required('username', 'Username')
                ->required('password', 'Password');

            if ($v->fails()) {
                Response::error('Validation failed', 422, 'VALIDATION_ERROR', $v->errors());
                return;
            }

            $result = Auth::login(
                (string)$v->value('username'),
                (string)$v->value('password'),
                $req->ip(),
                $req->userAgent()
            );

            Response::ok([
                'user'   => $result['user'],
                'token'  => $result['token'],
                'wallet' => WalletService::summary((int)$result['user']['id']),
            ]);
        });
    }

    /**
     * Operator / seamless-wallet style login used by the game client URL params:
     *   ?user=<username>&token=<operatorToken>&currency=BDT&operator=AVAAITOR
     */
    public function operatorLogin(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $username = (string)($req->input('user') ?? $req->input('username') ?? '');
            $token    = (string)($req->input('token') ?? '');
            $currency = strtoupper((string)($req->input('currency') ?? 'BDT'));

            if ($username === '') {
                Response::error('user parameter is required', 422, 'VALIDATION_ERROR');
                return;
            }

            $user = $this->db->fetch('SELECT * FROM users WHERE username = :u LIMIT 1', ['u' => strtolower($username)]);

            if (!$user) {
                // Auto-provision a demo player for seamless integration
                $user = Auth::register([
                    'username'        => strtolower($username),
                    'password'        => bin2hex(random_bytes(16)),
                    'currency'        => $currency,
                    'initial_balance' => 1000,
                ]);
            }

            if ($user['status'] !== 'active') {
                Response::error('Account is ' . $user['status'], 403, 'FORBIDDEN');
                return;
            }

            $jwt = Auth::issueToken($user, $req->ip(), $req->userAgent());

            Response::ok([
                'user'   => Auth::publicUser($user),
                'token'  => $jwt,
                'wallet' => WalletService::summary((int)$user['id']),
                'operator_token_received' => $token !== '',
            ]);
        });
    }

    public function me(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);
            Response::ok([
                'user'   => Auth::publicUser($user),
                'wallet' => WalletService::summary((int)$user['id']),
            ]);
        });
    }

    public function logout(Request $req): void
    {
        $this->handle(function () use ($req): void {
            Auth::revoke($req->bearerToken());
            Response::ok(['message' => 'Logged out']);
        });
    }

    public function refresh(Request $req): void
    {
        $this->handle(function () use ($req): void {
            $user = $this->requireUser($req);
            Auth::revoke($req->bearerToken());
            $token = Auth::issueToken($user, $req->ip(), $req->userAgent());
            Response::ok(['token' => $token]);
        });
    }
}
