<?php
declare(strict_types=1);

/**
 * AVAAITOR — API front controller
 *
 * All HTTP traffic enters here. Works with Apache (.htaccess), Nginx
 * (try_files) and PHP's built-in server (router script).
 */

use Avaaitor\Controllers\AdminController;
use Avaaitor\Controllers\AuthController;
use Avaaitor\Controllers\BetController;
use Avaaitor\Controllers\ChatController;
use Avaaitor\Controllers\GameController;
use Avaaitor\Controllers\LeaderboardController;
use Avaaitor\Controllers\WalletController;
use Avaaitor\Core\App;
use Avaaitor\Core\Auth;
use Avaaitor\Core\Config;
use Avaaitor\Core\RateLimiter;
use Avaaitor\Core\Request;
use Avaaitor\Core\Response;
use Avaaitor\Core\Router;
use Avaaitor\Core\Settings;

require_once dirname(__DIR__) . '/app/Core/App.php';

App::boot();

/* ---------------------------------------------------------------------
 * CORS pre-flight (must run before routing)
 * ------------------------------------------------------------------- */
Response::cors();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    Response::noContent();
    exit;
}

$request = new Request();

/* ---------------------------------------------------------------------
 * Maintenance gate (admin endpoints stay reachable)
 * ------------------------------------------------------------------- */
if (Settings::isMaintenance() && !str_starts_with($request->path, '/api/admin')) {
    Response::error('Service is under maintenance. Please try again shortly.', 503, 'MAINTENANCE');
    exit;
}

$router = new Router();

/* ---------------------------------------------------------------------
 * Public endpoints
 * ------------------------------------------------------------------- */
$banner = static function (): void {
    Response::ok([
        'service' => Config::get('app.name', 'AVAAITOR'),
        'version' => Config::get('app.version', '1.0.0'),
        'status'  => 'online',
        'time'    => date('c'),
        'docs'    => '/api/docs',
    ]);
};

// Both the site root and the API root answer with the service banner so
// that `GET /api` matches the published route catalogue.
$router->get('/', $banner);
$router->get('/api', $banner);

$router->get('/api/docs', static function (): void {
    Response::ok(require dirname(__DIR__) . '/config/routes.php');
});

$router->get('/api/ping', static function (): void {
    Response::json(['pong' => true, 'time' => date('c')]);
});

$router->get('/api/health', [new GameController(), 'health']);
$router->get('/api/game/health', [new GameController(), 'health']);

/* ---------------------------------------------------------------------
 * Auth
 * ------------------------------------------------------------------- */
$auth = new AuthController();
$router->post('/api/auth/register', [$auth, 'register'], [RateLimiter::middleware()]);
$router->post('/api/auth/login', [$auth, 'login'], [RateLimiter::middleware()]);
$router->post('/api/auth/operator-login', [$auth, 'operatorLogin'], [RateLimiter::middleware()]);
$router->post('/api/auth/refresh', [$auth, 'refresh'], [Auth::middleware()]);
$router->post('/api/auth/logout', [$auth, 'logout'], [Auth::middleware()]);
$router->get('/api/auth/me', [$auth, 'me'], [Auth::middleware()]);

/* ---------------------------------------------------------------------
 * Game (public read, optional auth for personalised payload)
 * ------------------------------------------------------------------- */
$game = new GameController();
$router->get('/api/game/state', [$game, 'state']);
$router->get('/api/game/init', [$game, 'init']);
$router->get('/api/game/history', [$game, 'history']);
$router->get('/api/game/bets', [$game, 'bets']);
$router->get('/api/game/verify/{roundNo}', [$game, 'verify']);
$router->get('/api/game/leaderboard', [new LeaderboardController(), 'index']);

/* ---------------------------------------------------------------------
 * Betting (authenticated)
 * ------------------------------------------------------------------- */
$bet = new BetController();
$router->post('/api/bet', [$bet, 'place'], [Auth::middleware()]);
$router->post('/api/bet/cashout', [$bet, 'cashout'], [Auth::middleware()]);
$router->post('/api/bet/cancel', [$bet, 'cancel'], [Auth::middleware()]);
$router->get('/api/bet/my', [$bet, 'my'], [Auth::middleware()]);
$router->get('/api/bet/history', [$bet, 'history'], [Auth::middleware()]);

/* ---------------------------------------------------------------------
 * Wallet (authenticated)
 * ------------------------------------------------------------------- */
$wallet = new WalletController();
$router->get('/api/wallet', [$wallet, 'show'], [Auth::middleware()]);
$router->get('/api/wallet/transactions', [$wallet, 'transactions'], [Auth::middleware()]);
$router->post('/api/wallet/deposit', [$wallet, 'deposit'], [Auth::middleware()]);
$router->post('/api/wallet/withdraw', [$wallet, 'withdraw'], [Auth::middleware()]);

/* ---------------------------------------------------------------------
 * Chat (public read, authenticated write)
 * ------------------------------------------------------------------- */
$chat = new ChatController();
$router->get('/api/chat/messages', [$chat, 'messages']);
$router->post('/api/chat/messages', [$chat, 'send'], [Auth::middleware()]);
$router->post('/api/chat/messages/{id}/like', [$chat, 'like'], [Auth::middleware()]);
$router->delete('/api/chat/messages/{id}', [$chat, 'remove'], [Auth::middleware()]);

/* ---------------------------------------------------------------------
 * Admin / operator
 * ------------------------------------------------------------------- */
$admin = new AdminController();
$router->get('/api/admin/stats', [$admin, 'stats'], [Auth::adminMiddleware()]);
$router->get('/api/admin/settings', [$admin, 'getSettings'], [Auth::adminMiddleware()]);
$router->put('/api/admin/settings', [$admin, 'updateSettings'], [Auth::adminMiddleware()]);
$router->get('/api/admin/users', [$admin, 'users'], [Auth::adminMiddleware()]);
$router->post('/api/admin/users/{id}/balance', [$admin, 'adjustBalance'], [Auth::adminMiddleware()]);
$router->post('/api/admin/engine/tick', [$admin, 'forceTick'], [Auth::adminMiddleware()]);
$router->post('/api/admin/engine/reset', [$admin, 'resetEngine'], [Auth::adminMiddleware()]);

/* ---------------------------------------------------------------------
 * Dispatch
 * ------------------------------------------------------------------- */
$router->dispatch($request);
