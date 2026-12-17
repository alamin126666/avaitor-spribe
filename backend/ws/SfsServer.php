<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

use Avaaitor\Core\Database;
use Avaaitor\Core\Logger;
use Avaaitor\Game\RoundEngine;

/**
 * AVAAITOR — SFS2X (SmartFoxServer 2X) compatible game gateway.
 *
 * The bundled Angular client speaks the SmartFoxServer 2X binary protocol over
 * `ws://host:port/BlueBox/websocket`. This server implements the subset of that
 * protocol needed to drive the Aviator crash game:
 *
 *   Handshake (0)      -> Handshake (0)
 *   Login     (1)      -> Login (1)          {zn, un, rs, pi}
 *   CallExtension (13) -> CallExtension (13) {c: "<cmd>", p: {...}}
 *
 * Round progression is owned by `cron/engine.php` (DB-locked). This process only
 * *reads* the snapshot and broadcasts `changeState` when the phase or round
 * changes, so the game keeps running even while the gateway restarts.
 *
 * Usage:
 *   php ws/sfs_server.php
 *   php ws/sfs_server.php --host=0.0.0.0 --port=9933
 */
final class SfsServer
{
    /** Suffix the client appends to every extension command. */
    public const HANDLER_SUFFIX = 'Handler';

    /** How often to poll the DB for a phase change (seconds). */
    private const SNAPSHOT_INTERVAL = 0.10;

    /** Drop a client that has not sent anything for this long. */
    private const IDLE_TIMEOUT = 120.0;

    /** Hard cap on a single client's unparsed buffer. */
    private const MAX_BUFFER = 8 * 1024 * 1024;

    private string $host;
    private int $port;

    /** @var resource|null */
    private $listener = null;

    /** @var array<int,SfsSession> */
    private array $sessions = [];

    private int $nextId = 1;

    private RoundEngine $engine;
    private Database $db;
    private SfsGameHandler $handler;

    private ?RoundEngine $engineOverride;
    private ?Database $dbOverride;
    private bool $resolved = false;

    private float $lastSnapshotAt = 0.0;
    private bool $running = true;

    public function __construct(string $host, int $port, ?RoundEngine $engine = null, ?Database $db = null)
    {
        $this->host = $host;
        $this->port = $port;
        $this->engineOverride = $engine;
        $this->dbOverride = $db;
    }

    /**
     * Resolve DB + engine on first use so a transient DB outage cannot stop the
     * listener from binding, and so tests can inject fakes.
     */
    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }

        $this->db = $this->dbOverride ?? Database::get();
        $this->engine = $this->engineOverride ?? new RoundEngine($this->db);
        $this->handler = new SfsGameHandler($this->engine, $this->db);
        $this->resolved = true;
    }

    /* =================================================================
     * Lifecycle
     * ================================================================ */

    public function listen(): void
    {
        $this->resolve();

        $errno = 0;
        $errstr = '';

        $this->listener = @stream_socket_server(
            "tcp://{$this->host}:{$this->port}",
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );

        if ($this->listener === false) {
            throw new \RuntimeException(
                "Cannot bind {$this->host}:{$this->port} — {$errstr} ({$errno})"
            );
        }

        stream_set_blocking($this->listener, false);

        Logger::info('sfs gateway listening', ['host' => $this->host, 'port' => $this->port]);
        echo "AVAAITOR SFS2X gateway listening on ws://{$this->host}:{$this->port}/BlueBox/websocket", PHP_EOL;

        $this->loop();
    }

    public function stop(): void
    {
        $this->running = false;
    }

    private function loop(): void
    {
        while ($this->running) {
            $read = [$this->listener];
            foreach ($this->sessions as $s) {
                $read[] = $s->socket;
            }

            $write = null;
            $except = null;

            $ready = @stream_select($read, $write, $except, 0, 100_000);

            if ($ready === false) {
                continue; // interrupted by a signal
            }

            if ($ready > 0) {
                foreach ($read as $stream) {
                    if ($stream === $this->listener) {
                        $this->accept();
                        continue;
                    }
                    $this->readFrom($stream);
                }
            }

            $this->tickSnapshot();
            $this->reapIdle();
        }

        $this->shutdown();
    }

    private function accept(): void
    {
        $socket = @stream_socket_accept($this->listener, 0);
        if ($socket === false) {
            return;
        }

        stream_set_blocking($socket, false);

        $id = $this->nextId++;
        $this->sessions[$id] = new SfsSession($id, $socket);

        Logger::info('sfs client connected', ['id' => $id]);
    }

    private function shutdown(): void
    {
        foreach ($this->sessions as $s) {
            @fclose($s->socket);
        }
        $this->sessions = [];

        if ($this->listener !== null) {
            @fclose($this->listener);
        }

        Logger::info('sfs gateway stopped');
    }

    /* =================================================================
     * Socket I/O
     * ================================================================ */

    private function readFrom($stream): void
    {
        $session = $this->sessionByStream($stream);
        if ($session === null) {
            @fclose($stream);
            return;
        }

        $chunk = @fread($stream, 65536);

        if ($chunk === false || ($chunk === '' && feof($stream))) {
            $this->disconnect($session, 'peer_closed');
            return;
        }

        if ($chunk === '') {
            return;
        }

        $session->buffer .= $chunk;
        $session->lastPing = microtime(true);

        if (strlen($session->buffer) > self::MAX_BUFFER) {
            $this->disconnect($session, 'buffer_overflow');
            return;
        }

        $this->drain($session);
    }

    private function sessionByStream($stream): ?SfsSession
    {
        foreach ($this->sessions as $s) {
            if ($s->socket === $stream) {
                return $s;
            }
        }
        return null;
    }

    /**
     * Consume as many complete units as possible from the session buffer.
     * The first unit is the HTTP upgrade request; after that every unit is a
     * WebSocket frame.
     */
    private function drain(SfsSession $session): void
    {
        while (true) {
            if ($session->state === SfsSession::STATE_NEW) {
                $end = strpos($session->buffer, "\r\n\r\n");
                if ($end === false) {
                    return;
                }
                $request = substr($session->buffer, 0, $end);
                $session->buffer = substr($session->buffer, $end + 4);

                if (!$this->upgrade($session, $request)) {
                    return;
                }
                continue;
            }

            $frame = Frame::decode($session->buffer);
            if ($frame === null) {
                return;
            }

            $session->buffer = substr($session->buffer, $frame['consumed']);

            switch ($frame['opcode']) {
                case Frame::OP_CLOSE:
                    $this->disconnect($session, 'client_close');
                    return;

                case Frame::OP_PING:
                    $this->send($session, Frame::encode($frame['payload'], Frame::OP_PONG));
                    break;

                case Frame::OP_PONG:
                    $session->lastPing = microtime(true);
                    break;

                case Frame::OP_BINARY:
                case Frame::OP_TEXT:
                    $this->handlePacket($session, $frame['payload']);
                    break;
            }
        }
    }

    private function upgrade(SfsSession $session, string $request): bool
    {
        if (!preg_match('/^GET\s+(\S+)\s+HTTP\/1\.1/i', $request, $m)) {
            $this->send($session, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n");
            $this->disconnect($session, 'bad_request');
            return false;
        }

        $path = $m[1];

        if (!preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $request, $k)) {
            $this->send($session, "HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n");
            $this->disconnect($session, 'no_ws_key');
            return false;
        }

        $this->send($session, Frame::handshake($k[1]));
        $session->state = SfsSession::STATE_HANDSHAKE;

        Logger::info('sfs websocket upgraded', ['id' => $session->id, 'path' => $path]);

        return true;
    }

    private function send(SfsSession $session, string $bytes): void
    {
        if (!is_resource($session->socket)) {
            return;
        }

        $total = strlen($bytes);
        $written = 0;
        $guard = 0;

        while ($written < $total && $guard++ < 1000) {
            $n = @fwrite($session->socket, substr($bytes, $written));
            if ($n === false || $n === 0) {
                $this->disconnect($session, 'write_failed');
                return;
            }
            $written += $n;
        }
    }

    public function sendPacket(SfsSession $session, int $packetId, SfsObject $params): void
    {
        $frame = SfsCodec::encode($packetId, $params);
        $this->send($session, Frame::encode($frame, Frame::OP_BINARY));
    }

    /** Send an extension response: {c: <cmd>, p: <params>}. */
    public function sendExtension(SfsSession $session, string $cmd, SfsObject $params): void
    {
        $envelope = SfsObject::create()
            ->putUtfString('c', $cmd)
            ->putSfsObject('p', $params);

        $this->sendPacket($session, SfsPacket::CALL_EXTENSION, $envelope);
    }

    public function disconnect(SfsSession $session, string $reason): void
    {
        unset($this->sessions[$session->id]);
        @fclose($session->socket);
        Logger::info('sfs client disconnected', ['id' => $session->id, 'reason' => $reason]);
    }

    private function reapIdle(): void
    {
        $now = microtime(true);
        foreach ($this->sessions as $s) {
            if ($now - $s->lastPing > self::IDLE_TIMEOUT) {
                $this->disconnect($s, 'idle_timeout');
            }
        }
    }

    /** @return array<int,SfsSession> */
    public function sessions(): array
    {
        return $this->sessions;
    }

    public function onlineCount(): int
    {
        $n = 0;
        foreach ($this->sessions as $s) {
            if ($s->isLoggedIn()) {
                $n++;
            }
        }
        return $n;
    }

    /* =================================================================
     * SFS2X protocol
     * ================================================================ */

    private function handlePacket(SfsSession $session, string $payload): void
    {
        try {
            $decoded = SfsCodec::decode($payload);
        } catch (\Throwable $e) {
            Logger::warn('sfs bad packet', ['id' => $session->id, 'error' => $e->getMessage()]);
            $this->disconnect($session, 'bad_packet');
            return;
        }

        if ($decoded === null) {
            return;
        }

        switch ($decoded['packetId']) {
            case SfsPacket::HANDSHAKE:
                $session->state = SfsSession::STATE_HANDSHAKE;
                $this->sendPacket($session, SfsPacket::HANDSHAKE, SfsObject::create());
                Logger::info('sfs handshake', ['id' => $session->id]);
                break;

            case SfsPacket::LOGIN:
                $this->handler->onLogin($this, $session, $decoded['params']);
                break;

            case SfsPacket::CALL_EXTENSION:
                $this->handler->onExtension($this, $session, $decoded['params']);
                break;

            case SfsPacket::PING_PONG:
                $this->sendPacket($session, SfsPacket::PING_PONG, SfsObject::create());
                break;

            case SfsPacket::LOGOUT:
                $this->disconnect($session, 'logout');
                break;

            default:
                Logger::warn('sfs unhandled packet', [
                    'id' => $session->id,
                    'packet' => SfsPacket::name($decoded['packetId']),
                ]);
        }
    }

    /* =================================================================
     * State broadcasting
     * ================================================================ */

    private function tickSnapshot(): void
    {
        $now = microtime(true);
        if ($now - $this->lastSnapshotAt < self::SNAPSHOT_INTERVAL) {
            return;
        }
        $this->lastSnapshotAt = $now;

        try {
            $snapshot = $this->engine->snapshot();
        } catch (\Throwable $e) {
            Logger::error('sfs snapshot failed', ['error' => $e->getMessage()]);
            return;
        }

        $phase = (string)$snapshot['phase'];
        $roundId = $snapshot['round_id'] !== null ? (int)$snapshot['round_id'] : null;

        $changed = false;
        foreach ($this->sessions as $s) {
            if (!$s->isLoggedIn()) {
                continue;
            }
            if ($s->lastPhase !== $phase || $s->lastRoundId !== $roundId) {
                $changed = true;
                break;
            }
        }

        if (!$changed) {
            return;
        }

        $params = SfsObject::create()
            ->putInt('code', 200)
            ->putInt('newStateId', SfsGameHandler::stageId($phase))
            ->putInt('roundId', (int)($roundId ?? 0))
            ->putDouble('currentMultiplier', (float)$snapshot['multiplier'])
            ->putLong('betStateEndTime', SfsGameHandler::betStateEndTime($snapshot))
            ->putLong('serverTime', (int)(microtime(true) * 1000))
            ->putInt('onlinePlayers', $this->onlineCount());

        if ($phase === 'crashed' && $snapshot['crash_point'] !== null) {
            $params->putDouble('crashPoint', (float)$snapshot['crash_point']);
        }

        foreach ($this->sessions as $s) {
            if (!$s->isLoggedIn()) {
                continue;
            }
            $this->sendExtension($s, 'changeState', $params);
            $s->lastPhase = $phase;
            $s->lastRoundId = $roundId;
        }

        Logger::info('sfs changeState broadcast', [
            'phase' => $phase,
            'round' => $roundId,
            'clients' => $this->onlineCount(),
        ]);
    }

    /** Push the current bet list to every logged-in client. */
    public function broadcastCurrentBets(): void
    {
        $arr = SfsArray::create();
        foreach ($this->engine->activeBets() as $bet) {
            $arr->addSfsObject(SfsGameHandler::betToSfs($bet));
        }

        $params = SfsObject::create()
            ->putInt('code', 200)
            ->putSfsArray('bets', $arr);

        foreach ($this->sessions as $s) {
            if ($s->isLoggedIn()) {
                $this->sendExtension($s, 'currentBetsInfo', $params);
            }
        }
    }

    /** Push a chat message to every logged-in client. */
    public function broadcastChat(SfsObject $message): void
    {
        $params = SfsObject::create()
            ->putInt('code', 200)
            ->putSfsArray('messages', SfsArray::create()->addSfsObject($message));

        foreach ($this->sessions as $s) {
            if ($s->isLoggedIn()) {
                $this->sendExtension($s, 'AddChatMessages', $params);
            }
        }
    }
}
