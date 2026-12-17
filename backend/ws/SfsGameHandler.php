<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

use Avaaitor\Core\Database;
use Avaaitor\Core\Logger;
use Avaaitor\Game\RoundEngine;

/**
 * Handles every SFS2X extension command for the Aviator crash game.
 *
 * The client sends `c = "<command>Handler"` and expects a reply whose `c` is the
 * bare command name (e.g. `init`, `bet`, `cashOut`, `changeState`).
 */
final class SfsGameHandler
{
    /** Client-side stage ids: Bet = 1, Run = 2, End = 3. */
    public const STAGE_BET = 1;
    public const STAGE_RUN = 2;
    public const STAGE_END = 3;

    private RoundEngine $engine;
    private Database $db;

    public function __construct(RoundEngine $engine, Database $db)
    {
        $this->engine = $engine;
        $this->db = $db;
    }

    /* =================================================================
     * Helpers shared with the server
     * ================================================================ */

    public static function stageId(string $phase): int
    {
        return match ($phase) {
            'betting' => self::STAGE_BET,
            'running' => self::STAGE_RUN,
            'crashed' => self::STAGE_END,
            default   => self::STAGE_BET,
        };
    }

    /**
     * Absolute epoch-milliseconds at which the betting window closes.
     * The client uses this to drive its own countdown.
     */
    public static function betStateEndTime(array $snapshot): int
    {
        $phase = (string)($snapshot['phase'] ?? 'idle');

        if ($phase === 'betting' && !empty($snapshot['betting_ends_at'])) {
            $ts = strtotime((string)$snapshot['betting_ends_at'] . ' UTC');
            if ($ts !== false) {
                return $ts * 1000;
            }
        }

        // Not betting: report "now" so the client shows no countdown.
        return (int)(microtime(true) * 1000);
    }

    public static function betToSfs(array $bet): SfsObject
    {
        $obj = SfsObject::create()
            ->putInt('betId', (int)$bet['bet_id'])
            ->putInt('userId', (int)$bet['user_id'])
            ->putUtfString('name', (string)$bet['username'])
            ->putDouble('bet', (float)$bet['amount'])
            ->putUtfString('status', (string)$bet['status']);

        if ($bet['auto_cashout'] !== null) {
            $obj->putDouble('autoCashOut', (float)$bet['auto_cashout']);
        }
        if ($bet['multiplier'] !== null) {
            $obj->putDouble('cashOut', (float)$bet['multiplier']);
        }
        if ((float)$bet['payout'] > 0) {
            $obj->putDouble('win', (float)$bet['payout']);
        }

        return $obj;
    }

    public static function roundToSfs(array $round): SfsObject
    {
        return SfsObject::create()
            ->putInt('roundId', (int)($round['round_no'] ?? 0))
            ->putDouble('crashPoint', (float)$round['crash_point'])
            ->putDouble('totalBet', (float)$round['total_bet'])
            ->putDouble('totalPayout', (float)$round['total_payout'])
            ->putInt('players', (int)$round['players'])
            ->putUtfString('settledAt', (string)($round['settled_at'] ?? ''));
    }

    private function balanceOf(int $userId, string $currency = 'BDT'): float
    {
        $row = $this->db->fetch(
            'SELECT balance FROM wallets WHERE user_id = :u AND currency = :c LIMIT 1',
            ['u' => $userId, 'c' => $currency]
        );

        return $row ? (float)$row['balance'] : 0.0;
    }

    /* =================================================================
     * Login
     * ================================================================ */

    /**
     * Login params from the client:
     *   u = "<user>&&<operator>"   p = password (may be empty)   z = zone
     */
    public function onLogin(SfsServer $server, SfsSession $session, SfsObject $params): void
    {
        $raw = $params->getString('u');
        $zone = $params->getString('z', 'aviator');

        $username = $raw;
        $operator = '';

        if (str_contains($raw, '&&')) {
            [$username, $operator] = explode('&&', $raw, 2);
        }

        $username = trim($username);
        $operator = trim($operator);

        if ($username === '') {
            $this->loginError($server, $session, 3, 'Invalid credentials');
            return;
        }

        $user = $this->db->fetch(
            'SELECT * FROM users WHERE username = :u LIMIT 1',
            ['u' => $username]
        );

        if (!$user) {
            $this->loginError($server, $session, 3, 'User not found');
            return;
        }

        if (($user['status'] ?? 'active') !== 'active') {
            $this->loginError($server, $session, 4, 'Account is not active');
            return;
        }

        $session->user = $user;
        $session->userId = (int)$user['id'];
        $session->username = (string)$user['username'];
        $session->operator = $operator;
        $session->currency = (string)($user['currency'] ?? 'BDT');
        $session->zone = $zone;
        $session->state = SfsSession::STATE_LOGGED_IN;

        $this->db->update('users', ['last_login_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $session->userId]);

        $server->sendPacket($session, SfsPacket::LOGIN, SfsObject::create()
            ->putInt('zn', 1)
            ->putUtfString('un', $session->username)
            ->putInt('rs', 0)
            ->putInt('pi', $session->userId));

        Logger::info('sfs login ok', [
            'id' => $session->id,
            'user' => $session->username,
            'operator' => $operator,
        ]);

        $this->sendInit($server, $session);
    }

    private function loginError(SfsServer $server, SfsSession $session, int $code, string $message): void
    {
        $server->sendPacket($session, SfsPacket::LOGIN, SfsObject::create()
            ->putInt('ec', $code)
            ->putUtfString('em', $message));

        Logger::info('sfs login failed', ['id' => $session->id, 'code' => $code, 'message' => $message]);
    }

    /* =================================================================
     * Extension dispatch
     * ================================================================ */

    /** Extension request params: c = "<cmd>Handler", p = request payload. */
    public function onExtension(SfsServer $server, SfsSession $session, SfsObject $params): void
    {
        $cmd = $params->getString('c');
        $payload = $params->getSfsObject('p') ?? SfsObject::create();

        if ($cmd === '') {
            return;
        }

        if (str_ends_with($cmd, SfsServer::HANDLER_SUFFIX)) {
            $cmd = substr($cmd, 0, -strlen(SfsServer::HANDLER_SUFFIX));
        }

        if (!$session->isLoggedIn() && $cmd !== 'init') {
            $this->error($server, $session, $cmd, 'Not authenticated', 401);
            return;
        }

        try {
            $this->dispatch($server, $session, $cmd, $payload);
        } catch (\Throwable $e) {
            Logger::error('sfs extension failed', [
                'cmd' => $cmd,
                'user' => $session->username,
                'error' => $e->getMessage(),
            ]);
            $this->error($server, $session, $cmd, 'Internal error', 500);
        }
    }

    private function dispatch(SfsServer $server, SfsSession $session, string $cmd, SfsObject $payload): void
    {
        switch ($cmd) {
            case 'init':
                $this->sendInit($server, $session);
                break;

            case 'bet':
                $this->onBet($server, $session, $payload);
                break;

            case 'cashOut':
                $this->onCashOut($server, $session, $payload);
                break;

            case 'cancelBet':
                $this->onCancelBet($server, $session, $payload);
                break;

            case 'currentBetsInfo':
                $this->sendCurrentBets($server, $session);
                break;

            case 'onlinePlayers':
                $server->sendExtension($session, 'onlinePlayers', SfsObject::create()
                    ->putInt('code', 200)
                    ->putInt('onlinePlayers', $server->onlineCount()));
                break;

            case 'previousRoundInfo':
                $this->sendPreviousRounds($server, $session);
                break;

            case 'betHistory':
                $this->sendBetHistory($server, $session);
                break;

            case 'roundFairness':
                $this->sendRoundFairness($server, $session, $payload);
                break;

            case 'serverSeed':
                $this->sendServerSeed($server, $session);
                break;

            case 'getTopRoundsInfo':
            case 'getTopWinsInfo':
            case 'getHugeWinsInfo':
                $this->sendTopWins($server, $session, $cmd);
                break;

            case 'updateBalance':
                $server->sendExtension($session, 'newBalance', SfsObject::create()
                    ->putInt('code', 200)
                    ->putDouble('balance', $this->balanceOf((int)$session->userId, $session->currency))
                    ->putUtfString('currency', $session->currency));
                break;

            case 'AddChatMessageV2':
                $this->onChat($server, $session, $payload);
                break;

            case 'claimRainWin':
                $server->sendExtension($session, 'claimRainWin', SfsObject::create()
                    ->putInt('code', 200)
                    ->putDouble('amount', 0.0));
                break;

            case 'like':
            case 'internalRealityCheck':
            case 'setPlayerSetting':
            case 'notificationCallback':
            case 'changeProfileImage':
            case 'freeBetFinish':
            case 'x':
                $server->sendExtension($session, $cmd, SfsObject::create()->putInt('code', 200));
                break;

            default:
                Logger::warn('sfs unknown command', ['cmd' => $cmd, 'user' => $session->username]);
                $this->error($server, $session, $cmd, 'Unknown command', 404);
        }
    }

    private function error(SfsServer $server, SfsSession $session, string $cmd, string $message, int $code): void
    {
        $server->sendExtension($session, $cmd, SfsObject::create()
            ->putInt('code', $code)
            ->putUtfString('errorMessage', $message));
    }

    /* =================================================================
     * Game commands
     * ================================================================ */

    private function sendInit(SfsServer $server, SfsSession $session): void
    {
        $snapshot = $this->engine->snapshot();

        $activeBets = SfsArray::create();
        foreach ($this->engine->activeBets() as $bet) {
            $activeBets->addSfsObject(self::betToSfs($bet));
        }

        $roundsInfo = SfsArray::create();
        foreach ($this->engine->history(20) as $round) {
            $roundsInfo->addSfsObject(self::roundToSfs($round));
        }

        $userObj = SfsObject::create()
            ->putInt('id', (int)$session->userId)
            ->putUtfString('name', $session->username)
            ->putDouble('balance', $this->balanceOf((int)$session->userId, $session->currency))
            ->putUtfString('currency', $session->currency)
            ->putUtfString('avatar', (string)($session->user['avatar'] ?? ''));

        $params = SfsObject::create()
            ->putInt('code', 200)
            ->putInt('stageId', self::stageId((string)$snapshot['phase']))
            ->putInt('roundId', (int)($snapshot['round_id'] ?? 0))
            ->putDouble('currentMultiplier', (float)$snapshot['multiplier'])
            ->putLong('betStateEndTime', self::betStateEndTime($snapshot))
            ->putLong('serverTime', (int)(microtime(true) * 1000))
            ->putSfsArray('activeBets', $activeBets)
            ->putSfsObject('user', $userObj)
            ->putInt('onlinePlayers', $server->onlineCount())
            ->putSfsArray('roundsInfo', $roundsInfo);

        $server->sendExtension($session, 'init', $params);

        $session->lastRoundId = $snapshot['round_id'] !== null ? (int)$snapshot['round_id'] : null;
        $session->lastPhase = (string)$snapshot['phase'];
    }

    private function onBet(SfsServer $server, SfsSession $session, SfsObject $payload): void
    {
        $amount = $payload->getFloat('bet', 0.0);
        if ($amount <= 0) {
            $amount = $payload->getFloat('amount', 0.0);
        }

        $autoRaw = $payload->get('autoCashOut');
        $auto = is_numeric($autoRaw) ? (float)$autoRaw : null;

        try {
            $result = $this->engine->placeBet((int)$session->userId, $amount, $auto);
        } catch (\Throwable $e) {
            $this->error($server, $session, 'bet', $e->getMessage(), 409);
            return;
        }

        $server->sendExtension($session, 'bet', SfsObject::create()
            ->putInt('code', 200)
            ->putInt('betId', (int)($result['bet_id'] ?? 0))
            ->putDouble('bet', $amount)
            ->putDouble('balance', (float)($result['balance'] ?? $this->balanceOf((int)$session->userId, $session->currency)))
            ->putInt('roundId', (int)($result['round_id'] ?? 0))
            ->putUtfString('currency', $session->currency));

        $server->broadcastCurrentBets();
    }

    private function onCashOut(SfsServer $server, SfsSession $session, SfsObject $payload): void
    {
        $atRaw = $payload->get('currentMultiplier');
        $multiplier = is_numeric($atRaw) ? (float)$atRaw : null;

        try {
            $result = $this->engine->cashout((int)$session->userId, $multiplier);
        } catch (\Throwable $e) {
            $this->error($server, $session, 'cashOut', $e->getMessage(), 409);
            return;
        }

        $server->sendExtension($session, 'cashOut', SfsObject::create()
            ->putInt('code', 200)
            ->putInt('betId', (int)($result['bet_id'] ?? 0))
            ->putDouble('currentMultiplier', (float)($result['multiplier'] ?? 0))
            ->putDouble('win', (float)($result['payout'] ?? 0))
            ->putDouble('balance', (float)($result['balance'] ?? $this->balanceOf((int)$session->userId, $session->currency)))
            ->putUtfString('currency', $session->currency));

        $server->broadcastCurrentBets();
    }

    private function onCancelBet(SfsServer $server, SfsSession $session, SfsObject $payload): void
    {
        $betId = $payload->getInt('betId', 0);

        $bet = $this->db->fetch(
            'SELECT * FROM bets WHERE id = :id AND user_id = :u LIMIT 1',
            ['id' => $betId, 'u' => $session->userId]
        );

        if (!$bet || $bet['status'] !== 'placed') {
            $this->error($server, $session, 'cancelBet', 'Bet cannot be cancelled', 409);
            return;
        }

        $this->db->transaction(function (Database $db) use ($bet, $session): void {
            $db->run(
                'UPDATE bets SET status = :c WHERE id = :id AND status = :p',
                ['c' => 'cancelled', 'id' => (int)$bet['id'], 'p' => 'placed']
            );
            $db->run(
                'UPDATE wallets SET balance = balance + :amt WHERE user_id = :u AND currency = :cur',
                ['amt' => (float)$bet['amount'], 'u' => $session->userId, 'cur' => (string)$bet['currency']]
            );
        });

        $server->sendExtension($session, 'cancelBet', SfsObject::create()
            ->putInt('code', 200)
            ->putInt('betId', $betId)
            ->putDouble('balance', $this->balanceOf((int)$session->userId, $session->currency)));

        $server->broadcastCurrentBets();
    }

    private function sendCurrentBets(SfsServer $server, SfsSession $session): void
    {
        $arr = SfsArray::create();
        foreach ($this->engine->activeBets() as $bet) {
            $arr->addSfsObject(self::betToSfs($bet));
        }

        $server->sendExtension($session, 'currentBetsInfo', SfsObject::create()
            ->putInt('code', 200)
            ->putSfsArray('bets', $arr));
    }

    private function sendPreviousRounds(SfsServer $server, SfsSession $session): void
    {
        $arr = SfsArray::create();
        foreach ($this->engine->history(30) as $round) {
            $arr->addSfsObject(self::roundToSfs($round));
        }

        $server->sendExtension($session, 'previousRoundInfoResponse', SfsObject::create()
            ->putInt('code', 200)
            ->putSfsArray('rounds', $arr));
    }

    private function sendBetHistory(SfsServer $server, SfsSession $session): void
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM bets WHERE user_id = :u ORDER BY id DESC LIMIT 20',
            ['u' => $session->userId]
        );

        $arr = SfsArray::create();
        $lastId = 0;

        foreach ($rows as $row) {
            $lastId = (int)$row['id'];
            $arr->addSfsObject(SfsObject::create()
                ->putInt('betId', (int)$row['id'])
                ->putInt('roundId', (int)$row['round_id'])
                ->putDouble('bet', (float)$row['amount'])
                ->putDouble('cashOut', (float)($row['cashout_multiplier'] ?? 0))
                ->putDouble('win', (float)($row['payout'] ?? 0))
                ->putUtfString('status', (string)$row['status'])
                ->putUtfString('createdAt', (string)$row['created_at']));
        }

        $server->sendExtension($session, 'betHistoryResponse', SfsObject::create()
            ->putInt('code', 200)
            ->putInt('lastBetId', $lastId)
            ->putBool('isMorePagesAvailable', count($rows) === 20)
            ->putSfsArray('bets', $arr));
    }

    private function sendRoundFairness(SfsServer $server, SfsSession $session, SfsObject $payload): void
    {
        $roundId = $payload->getInt('roundId', 0);

        $round = $this->db->fetch('SELECT * FROM rounds WHERE id = :id LIMIT 1', ['id' => $roundId]);
        if (!$round) {
            $this->error($server, $session, 'roundFairnessResponse', 'Round not found', 404);
            return;
        }

        $server->sendExtension($session, 'roundFairnessResponse', SfsObject::create()
            ->putInt('code', 200)
            ->putInt('roundId', $roundId)
            ->putUtfString('serverSeedHash', (string)$round['server_seed_hash'])
            ->putUtfString('serverSeed', (string)($round['server_seed'] ?? ''))
            ->putUtfString('clientSeed', (string)($round['client_seed'] ?? ''))
            ->putDouble('crashPoint', (float)$round['crash_point']));
    }

    private function sendServerSeed(SfsServer $server, SfsSession $session): void
    {
        $round = $this->engine->currentRound();

        $server->sendExtension($session, 'serverSeedResponse', SfsObject::create()
            ->putInt('code', 200)
            ->putUtfString('serverSeedHash', (string)($round['server_seed_hash'] ?? ''))
            ->putUtfString('serverSeed', (string)($round['server_seed'] ?? '')));
    }

    private function sendTopWins(SfsServer $server, SfsSession $session, string $cmd): void
    {
        $rows = $this->db->fetchAll(
            "SELECT b.*, u.username FROM bets b
               JOIN users u ON u.id = b.user_id
              WHERE b.status = 'won' AND b.payout > 0
              ORDER BY b.payout DESC
              LIMIT 20"
        );

        $arr = SfsArray::create();
        foreach ($rows as $row) {
            $arr->addSfsObject(SfsObject::create()
                ->putUtfString('name', (string)$row['username'])
                ->putDouble('win', (float)$row['payout'])
                ->putDouble('bet', (float)$row['amount'])
                ->putDouble('multiplier', (float)($row['cashout_multiplier'] ?? 0))
                ->putInt('roundId', (int)$row['round_id']));
        }

        $server->sendExtension($session, $cmd, SfsObject::create()
            ->putInt('code', 200)
            ->putSfsArray('items', $arr));
    }

    private function onChat(SfsServer $server, SfsSession $session, SfsObject $payload): void
    {
        $text = trim($payload->getString('message', $payload->getString('text', '')));

        if ($text === '' || mb_strlen($text) > 200) {
            $this->error($server, $session, 'AddChatMessages', 'Invalid message', 422);
            return;
        }

        $this->db->insert('chat_messages', [
            'user_id' => $session->userId,
            'username' => $session->username,
            'message' => $text,
            'type' => 'text',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $server->broadcastChat(SfsObject::create()
            ->putUtfString('name', $session->username)
            ->putUtfString('message', $text)
            ->putInt('userId', (int)$session->userId)
            ->putLong('timestamp', (int)(microtime(true) * 1000)));
    }
}
