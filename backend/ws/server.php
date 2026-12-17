<?php
declare(strict_types=1);

/**
 * AVAAITOR — STOMP-over-WebSocket gateway (pure PHP, no extensions beyond sockets)
 *
 * Start:
 *   php ws/server.php
 *   php ws/server.php --port=8090 --host=0.0.0.0
 *
 * The gateway is stateless: it reads the authoritative game state from MySQL
 * (written by cron/engine.php) and pushes it to every subscribed client.
 * That means the WS process can be restarted at any time without losing a round.
 */

use Avaaitor\Core\App;
use Avaaitor\Core\Config;
use Avaaitor\Core\Database;
use Avaaitor\Core\Logger;
use Avaaitor\Game\RoundEngine;
use Avaaitor\Ws\Frame;
use Avaaitor\Ws\Stomp;

require_once dirname(__DIR__) . '/app/Core/App.php';
require_once __DIR__ . '/Frame.php';
require_once __DIR__ . '/Stomp.php';

App::boot();

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

/* ---------------------------------------------------------------------
 * Options
 * ------------------------------------------------------------------- */
$host = (string)Config::get('ws.host', '0.0.0.0');
$port = (int)Config::get('ws.port', 8090);

foreach ($_SERVER['argv'] ?? [] as $arg) {
    if (str_starts_with($arg, '--host=')) {
        $host = substr($arg, 7);
    } elseif (str_starts_with($arg, '--port=')) {
        $port = (int)substr($arg, 7);
    }
}

$server = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "Cannot bind {$host}:{$port} — {$errstr} ({$errno})\n");
    exit(1);
}
stream_set_blocking($server, false);

Logger::info('ws gateway listening', ['host' => $host, 'port' => $port]);
echo "AVAAITOR WS gateway listening on ws://{$host}:{$port}/BlueBox/websocket\n";

/* ---------------------------------------------------------------------
 * Client registry
 * --------------------------------------------------------------------- */
/** @var array<int, array<string,mixed>> $clients */
$clients = [];
$nextId  = 1;

$engine = new RoundEngine();
$db     = Database::get();

$lastBroadcast = 0.0;
$broadcastMs   = 100;   // 10 Hz state push
$lastSnapshot  = null;
$lastPhase     = null;
$lastRoundId   = null;

/* ---------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------- */
$send = static function (int $id, string $data) use (&$clients): void {
    if (!isset($clients[$id])) {
        return;
    }
    $sock = $clients[$id]['sock'];
    if (!is_resource($sock)) {
        return;
    }
    @fwrite($sock, Frame::encode($data, Frame::OP_TEXT));
};

$closeClient = static function (int $id, string $reason = '') use (&$clients): void {
    if (!isset($clients[$id])) {
        return;
    }
    $sock = $clients[$id]['sock'];
    if (is_resource($sock)) {
        @fwrite($sock, Frame::encode(pack('n', 1000) . $reason, Frame::OP_CLOSE));
        @fclose($sock);
    }
    unset($clients[$id]);
};

/**
 * Send a STOMP MESSAGE to every client subscribed to a destination.
 */
$publish = static function (string $destination, array $payload, ?int $onlyClient = null) use (&$clients, $send): void {
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        return;
    }
    $frame = Stomp::message($destination, $body);

    foreach ($clients as $id => $client) {
        if ($onlyClient !== null && $id !== $onlyClient) {
            continue;
        }
        if (!isset($client['subs'][$destination])) {
            continue;
        }
        $send($id, $frame);
    }
};

/* ---------------------------------------------------------------------
 * Main loop
 * ------------------------------------------------------------------- */
while (true) {
    $read   = [$server];
    $write  = null;
    $except = null;

    foreach ($clients as $client) {
        if (is_resource($client['sock'])) {
            $read[] = $client['sock'];
        }
    }

    $ready = @stream_select($read, $write, $except, 0, 100_000);

    if ($ready === false) {
        usleep(50_000);
        continue;
    }

    foreach ($read as $sock) {
        /* ---------------- new TCP connection ---------------- */
        if ($sock === $server) {
            $conn = @stream_socket_accept($server, 0);
            if (!$conn) {
                continue;
            }
            stream_set_blocking($conn, false);

            $id = $nextId++;
            $clients[$id] = [
                'sock'      => $conn,
                'handshake' => false,
                'buffer'    => '',
                'subs'      => [],
                'user'      => null,
                'connected' => false,
                'last_pong' => time(),
            ];
            continue;
        }

        /* ---------------- existing connection ---------------- */
        $id = null;
        foreach ($clients as $cid => $client) {
            if ($client['sock'] === $sock) {
                $id = $cid;
                break;
            }
        }
        if ($id === null) {
            continue;
        }

        $chunk = @fread($sock, 65536);
        if ($chunk === false || ($chunk === '' && feof($sock))) {
            $closeClient($id, 'peer closed');
            continue;
        }
        if ($chunk === '') {
            continue;
        }

        $clients[$id]['buffer'] .= $chunk;

        /* ---- HTTP upgrade handshake ---- */
        if (!$clients[$id]['handshake']) {
            $buf = $clients[$id]['buffer'];
            if (!str_contains($buf, "\r\n\r\n")) {
                if (strlen($buf) > 8192) {
                    $closeClient($id, 'handshake too large');
                }
                continue;
            }

            if (!preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $buf, $m)) {
                @fwrite($sock, "HTTP/1.1 400 Bad Request\r\n\r\n");
                $closeClient($id, 'missing key');
                continue;
            }

            @fwrite($sock, Frame::handshake($m[1]));
            $clients[$id]['handshake'] = true;
            $clients[$id]['buffer']    = substr($buf, strpos($buf, "\r\n\r\n") + 4);
            continue;
        }

        /* ---- WebSocket frames ---- */
        while (true) {
            $frame = Frame::decode($clients[$id]['buffer']);
            if ($frame === null) {
                break;
            }
            $clients[$id]['buffer'] = substr($clients[$id]['buffer'], $frame['consumed']);

            switch ($frame['opcode']) {
                case Frame::OP_CLOSE:
                    $closeClient($id, 'client close');
                    continue 3;

                case Frame::OP_PING:
                    @fwrite($sock, Frame::encode($frame['payload'], Frame::OP_PONG));
                    continue 2;

                case Frame::OP_PONG:
                    $clients[$id]['last_pong'] = time();
                    continue 2;

                case Frame::OP_TEXT:
                case Frame::OP_BINARY:
                    break;

                default:
                    continue 2;
            }

            /* ---- STOMP frames ---- */
            [$stompFrames] = Stomp::parse($frame['payload']);

            foreach ($stompFrames as $sf) {
                $command = $sf['command'];
                $headers = $sf['headers'];
                $body    = $sf['body'];

                switch ($command) {
                    case 'CONNECT':
                    case 'STOMP':
                        $clients[$id]['connected'] = true;
                        $send($id, Stomp::connected());
                        break;

                    case 'SUBSCRIBE':
                        $dest = $headers['destination'] ?? '';
                        if ($dest !== '') {
                            $clients[$id]['subs'][$dest] = $headers['id'] ?? $dest;
                        }
                        if (isset($headers['receipt'])) {
                            $send($id, Stomp::receipt($headers['receipt']));
                        }
                        break;

                    case 'UNSUBSCRIBE':
                        $dest = $headers['destination'] ?? '';
                        if ($dest !== '') {
                            unset($clients[$id]['subs'][$dest]);
                        }
                        break;

                    case 'SEND':
                        $dest    = $headers['destination'] ?? '';
                        $payload = json_decode($body, true);
                        $payload = is_array($payload) ? $payload : [];

                        $result = handleSend($dest, $payload, $clients[$id]['user'] ?? null, $db, $engine);

                        if ($result !== null) {
                            $send($id, Stomp::message($dest . '.reply', json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
                        }
                        if (isset($headers['receipt'])) {
                            $send($id, Stomp::receipt($headers['receipt']));
                        }
                        break;

                    case 'DISCONNECT':
                        $closeClient($id, 'disconnect');
                        continue 3;

                    default:
                        break;
                }
            }
        }
    }

    /* ---------------- periodic state broadcast ---------------- */
    $now = microtime(true);
    if ($now - $lastBroadcast >= $broadcastMs / 1000) {
        $lastBroadcast = $now;

        try {
            $snapshot = $engine->snapshot();
            $phase    = $snapshot['phase'];
            $roundId  = $snapshot['round_id'];

            // Always push the live tick
            $publish('/topic/game.state', $snapshot);

            // Phase transitions -> operator-style events
            if ($phase !== $lastPhase) {
                if ($phase === RoundEngine::PHASE_BETTING) {
                    $publish('/topic/game.betting', [
                        'event'     => 'ifc.start.bet.timer',
                        'round_no'  => $snapshot['round_no'],
                        'duration'  => $snapshot['countdown'],
                        'state'     => $snapshot,
                    ]);
                } elseif ($phase === RoundEngine::PHASE_RUNNING) {
                    $publish('/topic/game.start', [
                        'event'    => 'ifc.start.round',
                        'round_no' => $snapshot['round_no'],
                        'state'    => $snapshot,
                    ]);
                } elseif ($phase === RoundEngine::PHASE_CRASHED) {
                    $publish('/topic/game.crash', [
                        'event'       => 'ifc.end.round',
                        'round_no'    => $snapshot['round_no'],
                        'crash_point' => $snapshot['crash_point'],
                        'server_seed' => $snapshot['server_seed'],
                        'state'       => $snapshot,
                    ]);
                }
                $lastPhase = $phase;
            }

            // New round -> refresh history + live bets
            if ($roundId !== $lastRoundId) {
                $lastRoundId = $roundId;
                $publish('/topic/game.history', ['history' => $engine->history(30)]);
                $publish('/topic/game.bets', ['bets' => $engine->activeBets()]);
            }

            $lastSnapshot = $snapshot;
        } catch (\Throwable $e) {
            Logger::error('ws broadcast failed', ['error' => $e->getMessage()]);
        }

        // Drop dead sockets
        foreach ($clients as $id => $client) {
            if (!is_resource($client['sock'])) {
                unset($clients[$id]);
                continue;
            }
            if (time() - (int)$client['last_pong'] > 300) {
                $closeClient($id, 'idle timeout');
            }
        }
    }
}

/* ---------------------------------------------------------------------
 * STOMP SEND handler
 * ------------------------------------------------------------------- */
function handleSend(string $destination, array $payload, ?array $user, Database $db, RoundEngine $engine): ?array
{
    switch ($destination) {
        case '/app/init':
        case '/app/game.init':
            return [
                'code'    => 200,
                'config'  => [
                    'currency'        => (string)Config::get('game.currency', 'BDT'),
                    'min_bet'         => (float)Config::get('game.min_bet', 10),
                    'max_bet'         => (float)Config::get('game.max_bet', 10000),
                    'betting_seconds' => (int)Config::get('game.betting_seconds', 7),
                    'growth_rate'     => (float)Config::get('game.growth_rate', 0.06),
                ],
                'state'   => $engine->snapshot(),
                'history' => $engine->history(30),
                'bets'    => $engine->activeBets(),
            ];

        case '/app/game.state':
            return ['code' => 200, 'state' => $engine->snapshot()];

        case '/app/chat.message.send':
            if ($user === null) {
                return ['code' => 401, 'message' => 'Unauthorized'];
            }
            $text = trim((string)($payload['text'] ?? $payload['message'] ?? ''));
            if ($text === '' || mb_strlen($text) > 500) {
                return ['code' => 422, 'message' => 'Invalid message'];
            }
            $id = $db->insert('chat_messages', [
                'user_id'  => (int)$user['id'],
                'username' => (string)$user['username'],
                'message'  => $text,
                'type'     => 'text',
            ]);
            return ['code' => 200, 'message_id' => $id];

        default:
            return ['code' => 404, 'message' => 'Unknown destination: ' . $destination];
    }
}
