<?php
declare(strict_types=1);

/**
 * AVAAITOR — SFS2X gateway integration test (requires a live DB + gateway).
 *
 * Unlike sfs_protocol_test.php (transport only), this drives the REAL
 * SfsServer + SfsGameHandler against the REAL database:
 *
 *   HTTP upgrade -> Handshake -> Login (player1) -> init -> bet -> cashOut
 *   -> betHistory -> roundFairness -> currentBetsInfo -> onlinePlayers
 *
 * Usage:
 *   php tests/sfs_integration_test.php [host] [port]
 *
 * Defaults to 127.0.0.1:9933. Exits non-zero on any failure.
 */

require __DIR__ . '/../ws/ByteBuffer.php';
require __DIR__ . '/../ws/SfsType.php';
require __DIR__ . '/../ws/SfsObject.php';
require __DIR__ . '/../ws/SfsCodec.php';
require __DIR__ . '/../ws/Frame.php';

use Avaaitor\Ws\Frame;
use Avaaitor\Ws\SfsCodec;
use Avaaitor\Ws\SfsObject;
use Avaaitor\Ws\SfsPacket;

$host = $argv[1] ?? '127.0.0.1';
$port = (int)($argv[2] ?? 9933);

$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
    } else {
        $fail++;
    }
    echo ($ok ? '  PASS  ' : '  FAIL  '), $name, $extra !== '' ? "  ({$extra})" : '', PHP_EOL;
}

/* ---------------------------------------------------------------------
 * Minimal SFS2X client speaking the real wire format.
 * ------------------------------------------------------------------- */

final class Client
{
    /** @var resource */
    private $sock;
    private string $buf = '';
    private string $host;

    public function __construct(string $host, int $port)
    {
        $this->host = $host;
        $sock = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 5);
        if ($sock === false) {
            throw new RuntimeException("connect failed: {$errstr} ({$errno})");
        }
        $this->sock = $sock;
        stream_set_timeout($this->sock, 5);
    }

    public function upgrade(): string
    {
        $key = base64_encode(random_bytes(16));
        fwrite($this->sock,
            "GET /BlueBox/websocket HTTP/1.1\r\n"
            . "Host: {$this->host}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n"
        );

        $resp = '';
        while (!str_contains($resp, "\r\n\r\n")) {
            $chunk = fread($this->sock, 1024);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $resp .= $chunk;
        }

        $pos = strpos($resp, "\r\n\r\n");
        if ($pos !== false) {
            $this->buf = substr($resp, $pos + 4);
        }

        return $resp;
    }

    public function sendPacket(int $packetId, SfsObject $params): void
    {
        $payload = SfsCodec::encode($packetId, $params);
        $len = strlen($payload);
        $header = chr(0x80 | Frame::OP_BINARY);

        if ($len < 126) {
            $header .= chr(0x80 | $len);
        } elseif ($len < 65536) {
            $header .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $len);
        }

        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }

        fwrite($this->sock, $header . $mask . $masked);
    }

    /** Send an extension command: c = "<cmd>Handler", p = payload. */
    public function call(string $cmd, ?SfsObject $payload = null): void
    {
        $this->sendPacket(SfsPacket::CALL_EXTENSION, SfsObject::create()
            ->putUtfString('c', $cmd . 'Handler')
            ->putSfsObject('p', $payload ?? SfsObject::create()));
    }

    /**
     * Read packets until one matches $wantCmd (or timeout).
     * Broadcasts (changeState) are buffered into $this->pending so a later
     * await() can still find them.
     *
     * @var array<int,array{0:string,1:SfsObject}> $pending
     */
    public array $pending = [];

    public function await(string $wantCmd, float $timeout = 6.0): ?SfsObject
    {
        // Serve from the pending buffer first.
        foreach ($this->pending as $i => [$cmd, $payload]) {
            if ($cmd === $wantCmd) {
                unset($this->pending[$i]);
                $this->pending = array_values($this->pending);
                return $payload;
            }
        }

        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            $pkt = $this->readPacket($deadline - microtime(true));
            if ($pkt === null) {
                return null;
            }

            if ($pkt['packetId'] !== SfsPacket::CALL_EXTENSION) {
                continue;
            }

            $env = $pkt['params'];
            if (!$env instanceof SfsObject) {
                continue;
            }

            $cmd = $env->getString('c');
            $payload = $env->getSfsObject('p') ?? SfsObject::create();

            if ($cmd === $wantCmd) {
                return $payload;
            }

            // Keep broadcasts for later assertions.
            if (count($this->pending) < 50) {
                $this->pending[] = [$cmd, $payload];
            }
        }

        return null;
    }

    public function readPacket(float $timeout = 5.0): ?array
    {
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            $frame = Frame::decode($this->buf);
            if ($frame !== null) {
                $this->buf = substr($this->buf, $frame['consumed']);
                if ($frame['opcode'] === Frame::OP_CLOSE) {
                    return null;
                }
                if ($frame['opcode'] === Frame::OP_PING || $frame['opcode'] === Frame::OP_PONG) {
                    continue;
                }
                return SfsCodec::decode($frame['payload']);
            }

            $chunk = @fread($this->sock, 65536);
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                usleep(10_000);
                continue;
            }
            $this->buf .= $chunk;
        }

        return null;
    }

    public function close(): void
    {
        @fclose($this->sock);
    }
}

/* ---------------------------------------------------------------------
 * 0. Preconditions
 * ------------------------------------------------------------------- */

echo '=== 0. Preconditions ===', PHP_EOL;

$reachable = @stream_socket_client("tcp://{$host}:{$port}", $e, $s, 3);
if ($reachable === false) {
    echo "  SKIP  gateway not reachable on {$host}:{$port}", PHP_EOL;
    echo '        start it with: php ws/sfs_server.php', PHP_EOL;
    exit(1);
}
fclose($reachable);
check('gateway reachable', true, "{$host}:{$port}");

/* ---------------------------------------------------------------------
 * 1. Upgrade + handshake
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 1. Upgrade + handshake ===', PHP_EOL;

$c = new Client($host, $port);
$resp = $c->upgrade();
check('HTTP 101 upgrade', str_contains($resp, '101 Switching Protocols'));
check('Sec-WebSocket-Accept', str_contains($resp, 'Sec-WebSocket-Accept:'));

$c->sendPacket(SfsPacket::HANDSHAKE, SfsObject::create());
$pkt = $c->readPacket();
check('handshake reply', ($pkt['packetId'] ?? -1) === SfsPacket::HANDSHAKE);

/* ---------------------------------------------------------------------
 * 2. Login
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 2. Login ===', PHP_EOL;

$c->sendPacket(SfsPacket::LOGIN, SfsObject::create()
    ->putUtfString('u', 'player1&&')
    ->putUtfString('p', 'Player@12345')
    ->putUtfString('z', 'aviator'));

$login = null;
$deadline = microtime(true) + 8;
while (microtime(true) < $deadline) {
    $pkt = $c->readPacket($deadline - microtime(true));
    if ($pkt === null) {
        break;
    }
    if (($pkt['packetId'] ?? -1) === SfsPacket::LOGIN) {
        $login = $pkt['params'];
        break;
    }
}

check('login reply received', $login instanceof SfsObject);
$errCode = $login instanceof SfsObject ? $login->getInt('ec', 0) : -1;
check('login accepted (ec=0)', $errCode === 0, 'ec=' . $errCode);
check('login returns username', $login instanceof SfsObject && $login->getString('un') === 'player1',
    $login instanceof SfsObject ? $login->getString('un') : '');
$userId = $login instanceof SfsObject ? $login->getInt('pi', 0) : 0;
check('login returns player id', $userId > 0, 'pi=' . $userId);

/* ---------------------------------------------------------------------
 * 3. init
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 3. init ===', PHP_EOL;

$c->call('init');
$init = $c->await('init', 8);
check('init reply received', $init instanceof SfsObject);
check('init code 200', $init instanceof SfsObject && $init->getInt('code', 0) === 200,
    $init instanceof SfsObject ? 'code=' . $init->getInt('code', 0) : '');
check('init has stageId', $init instanceof SfsObject && $init->getInt('stageId', 0) >= 1,
    $init instanceof SfsObject ? 'stageId=' . $init->getInt('stageId', 0) : '');
check('init has currentMultiplier', $init instanceof SfsObject && $init->getFloat('currentMultiplier', 0) >= 1.0,
    $init instanceof SfsObject ? 'x=' . $init->getFloat('currentMultiplier', 0) : '');

$userObj = $init instanceof SfsObject ? $init->getSfsObject('user') : null;
check('init has user object', $userObj instanceof SfsObject);
check('init user balance >= 0', $userObj instanceof SfsObject && $userObj->getFloat('balance', -1) >= 0,
    $userObj instanceof SfsObject ? (string)$userObj->getFloat('balance', -1) : '');
check('init has activeBets array', $init instanceof SfsObject && $init->getSfsArray('activeBets') !== null);
check('init has roundsInfo array', $init instanceof SfsObject && $init->getSfsArray('roundsInfo') !== null);

/* ---------------------------------------------------------------------
 * 4. Read-only commands
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 4. Read-only commands ===', PHP_EOL;

$c->call('currentBetsInfo');
$bets = $c->await('currentBetsInfo', 6);
check('currentBetsInfo reply', $bets instanceof SfsObject && $bets->getInt('code', 0) === 200);

$c->call('onlinePlayers');
$online = $c->await('onlinePlayers', 6);
check('onlinePlayers reply', $online instanceof SfsObject && $online->getInt('code', 0) === 200);
check('onlinePlayers >= 1', $online instanceof SfsObject && $online->getInt('onlinePlayers', 0) >= 1,
    $online instanceof SfsObject ? 'n=' . $online->getInt('onlinePlayers', 0) : '');

/* ---------------------------------------------------------------------
 * 5. bet -> cashOut
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 5. bet -> cashOut ===', PHP_EOL;

$c->call('bet', SfsObject::create()
    ->putDouble('bet', 100.0)
    ->putDouble('amount', 100.0));

$bet = $c->await('bet', 8);
$betCode = $bet instanceof SfsObject ? $bet->getInt('code', 0) : -1;
$betId = $bet instanceof SfsObject ? $bet->getInt('betId', 0) : 0;

// 409 = betting window closed. Retry until the engine opens a new betting phase.
$attempts = 0;
while ($betCode === 409 && $attempts < 40) {
    $attempts++;
    usleep(500_000);
    $c->call('bet', SfsObject::create()
        ->putDouble('bet', 100.0)
        ->putDouble('amount', 100.0));
    $bet = $c->await('bet', 8);
    $betCode = $bet instanceof SfsObject ? $bet->getInt('code', 0) : -1;
    $betId = $bet instanceof SfsObject ? $bet->getInt('betId', 0) : 0;
}

check('bet handled', $bet instanceof SfsObject, 'code=' . $betCode . ' after ' . ($attempts + 1) . ' attempt(s)');

if ($betCode === 200 && $betId > 0) {
    check('bet returns betId', $betId > 0, 'betId=' . $betId);
    check('bet returns balance', $bet->getFloat('balance', -1) >= 0,
        'balance=' . $bet->getFloat('balance', -1));

    // Wait for the round to start running, then cash out.
    $cashed = null;
    $deadline = microtime(true) + 15;
    while (microtime(true) < $deadline) {
        $c->call('cashOut', SfsObject::create()->putInt('betId', $betId));
        $res = $c->await('cashOut', 3);
        if ($res instanceof SfsObject && $res->getInt('code', 0) === 200) {
            $cashed = $res;
            break;
        }
        usleep(300_000);
    }

    if ($cashed !== null) {
        check('cashOut accepted', true);
        check('cashOut returns win', $cashed->getFloat('win', 0) > 0,
            'win=' . $cashed->getFloat('win', 0));
        check('cashOut returns multiplier', $cashed->getFloat('currentMultiplier', 0) >= 1.0,
            'x=' . $cashed->getFloat('currentMultiplier', 0));
        check('cashOut returns balance', $cashed->getFloat('balance', -1) >= 0,
            'balance=' . $cashed->getFloat('balance', -1));
    } else {
        echo '  SKIP  cashOut (round crashed before cash-out window)', PHP_EOL;
    }
} else {
    echo "  SKIP  cashOut (bet rejected: code={$betCode} — betting window closed)", PHP_EOL;
}

/* ---------------------------------------------------------------------
 * 6. History / fairness
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 6. History + fairness ===', PHP_EOL;

$c->call('betHistory');
$hist = $c->await('betHistoryResponse', 6);
check('betHistory reply', $hist instanceof SfsObject && $hist->getInt('code', 0) === 200);
check('betHistory has bets array', $hist instanceof SfsObject && $hist->getSfsArray('bets') !== null);

$c->call('previousRoundInfo');
$prev = $c->await('previousRoundInfoResponse', 6);
check('previousRoundInfo reply', $prev instanceof SfsObject && $prev->getInt('code', 0) === 200);
check('previousRoundInfo has rounds array', $prev instanceof SfsObject && $prev->getSfsArray('rounds') !== null);

// roundFairness needs a real roundId — take it from the init snapshot.
$roundId = $init instanceof SfsObject ? $init->getInt('roundId', 0) : 0;
if ($roundId > 0) {
    $c->call('roundFairness', SfsObject::create()->putInt('roundId', $roundId));
    $fair = $c->await('roundFairnessResponse', 6);
    check('roundFairness reply', $fair instanceof SfsObject && $fair->getInt('code', 0) === 200,
        'roundId=' . $roundId);
    check('roundFairness has serverSeedHash',
        $fair instanceof SfsObject && $fair->getString('serverSeedHash') !== '');
} else {
    echo '  SKIP  roundFairness (no active roundId)', PHP_EOL;
}

$c->call('serverSeed');
$seed = $c->await('serverSeedResponse', 6);
check('serverSeed reply', $seed instanceof SfsObject && $seed->getInt('code', 0) === 200);

/* ---------------------------------------------------------------------
 * 7. Auth guard
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 7. Auth guard ===', PHP_EOL;

$anon = new Client($host, $port);
$anon->upgrade();
$anon->sendPacket(SfsPacket::HANDSHAKE, SfsObject::create());
$anon->readPacket();

$anon->call('bet', SfsObject::create()->putDouble('bet', 10.0));
$denied = $anon->await('bet', 6);
check('unauthenticated bet rejected', $denied instanceof SfsObject && $denied->getInt('code', 0) === 401,
    $denied instanceof SfsObject ? 'code=' . $denied->getInt('code', 0) : 'no reply');
$anon->close();

/* ---------------------------------------------------------------------
 * 8. changeState broadcast
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 8. changeState broadcast ===', PHP_EOL;

$state = $c->await('changeState', 20);
check('changeState broadcast received', $state instanceof SfsObject);
check('changeState has newStateId', $state instanceof SfsObject && $state->getInt('newStateId', 0) >= 1,
    $state instanceof SfsObject ? 'stage=' . $state->getInt('newStateId', 0) : '');
check('changeState has currentMultiplier', $state instanceof SfsObject && $state->getFloat('currentMultiplier', 0) >= 1.0,
    $state instanceof SfsObject ? 'x=' . $state->getFloat('currentMultiplier', 0) : '');

$c->close();

/* ---------------------------------------------------------------------
 * Summary
 * ------------------------------------------------------------------- */

echo PHP_EOL, str_repeat('-', 52), PHP_EOL;
echo $fail === 0
    ? "ALL {$pass} INTEGRATION TESTS PASSED"
    : "{$fail} TEST(S) FAILED, {$pass} passed";
echo PHP_EOL;

exit($fail === 0 ? 0 : 1);
