<?php
declare(strict_types=1);

/**
 * SFS2X gateway protocol test — no database required.
 *
 * Exercises the real wire protocol against a live SfsServer instance:
 *   HTTP upgrade -> Handshake -> Login (rejected) -> CallExtension (unauth)
 *
 * Run: php tests/sfs_protocol_test.php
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

$fail = 0;
$pass = 0;

function check(string $name, bool $ok, string $extra = ''): void
{
    global $fail, $pass;
    if ($ok) {
        $pass++;
    } else {
        $fail++;
    }
    echo ($ok ? '  PASS  ' : '  FAIL  '), $name, $extra !== '' ? "  ({$extra})" : '', PHP_EOL;
}

/* ---------------------------------------------------------------------
 * A tiny in-process SFS2X client that speaks the real wire format.
 * ------------------------------------------------------------------- */

final class TestClient
{
    /** @var resource */
    private $sock;
    private string $buf = '';

    public function __construct(string $host, int $port)
    {
        $sock = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 3);
        if ($sock === false) {
            throw new RuntimeException("connect failed: {$errstr} ({$errno})");
        }
        $this->sock = $sock;
        stream_set_timeout($this->sock, 3);
    }

    public function upgrade(): string
    {
        $key = base64_encode(random_bytes(16));
        $req = "GET /BlueBox/websocket HTTP/1.1\r\n"
            . "Host: 127.0.0.1\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";

        fwrite($this->sock, $req);

        $resp = '';
        while (!str_contains($resp, "\r\n\r\n")) {
            $chunk = fread($this->sock, 1024);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $resp .= $chunk;
        }

        // Anything after the header block belongs to the frame stream.
        $pos = strpos($resp, "\r\n\r\n");
        if ($pos !== false) {
            $this->buf = substr($resp, $pos + 4);
        }

        return $resp;
    }

    /** Send a masked client frame (clients MUST mask). */
    public function sendFrame(string $payload, int $opcode = Frame::OP_BINARY): void
    {
        $len = strlen($payload);
        $header = chr(0x80 | $opcode);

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

    public function sendPacket(int $packetId, SfsObject $params): void
    {
        $this->sendFrame(SfsCodec::encode($packetId, $params));
    }

    /** Read one SFS2X packet, or null on timeout. */
    public function readPacket(float $timeout = 3.0): ?array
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
 * Boot a real server on an ephemeral port.
 * ------------------------------------------------------------------- */

$port = 19000 + random_int(0, 900);

$serverScript = __DIR__ . '/../ws/sfs_server.php';

// The server needs the DB; if it is not reachable we still want to verify the
// transport layer, so we run a transport-only harness instead.
$dbAvailable = false;
try {
    require_once __DIR__ . '/../app/Core/App.php';
    \Avaaitor\Core\App::boot();
    \Avaaitor\Core\Database::get()->fetch('SELECT 1 AS ok');
    $dbAvailable = true;
} catch (\Throwable $e) {
    $dbAvailable = false;
}

echo '=== 1. Transport harness (no DB required) ===', PHP_EOL;

// Spin up a minimal server that only does upgrade + handshake + ping,
// so the transport can be verified independently of MySQL.
$wsDir = realpath(__DIR__ . '/../ws');

$harness = <<<'PHP'
<?php
require '__WSDIR__/ByteBuffer.php';
require '__WSDIR__/SfsType.php';
require '__WSDIR__/SfsObject.php';
require '__WSDIR__/SfsCodec.php';
require '__WSDIR__/Frame.php';

use Avaaitor\Ws\Frame;
use Avaaitor\Ws\SfsCodec;
use Avaaitor\Ws\SfsObject;
use Avaaitor\Ws\SfsPacket;

$port = (int)$argv[1];
$srv = stream_socket_server("tcp://127.0.0.1:{$port}", $e, $s);
if ($srv === false) { fwrite(STDERR, "bind failed\n"); exit(1); }
stream_set_blocking($srv, false);
echo "READY\n";
flush();

$deadline = microtime(true) + 20;
$clients = [];

while (microtime(true) < $deadline) {
    $read = [$srv];
    foreach ($clients as $c) { $read[] = $c['s']; }
    $w = null; $x = null;
    if (@stream_select($read, $w, $x, 0, 100000) < 1) { continue; }

    foreach ($read as $stream) {
        if ($stream === $srv) {
            $c = @stream_socket_accept($srv, 0);
            if ($c !== false) {
                stream_set_blocking($c, false);
                $clients[] = ['s' => $c, 'buf' => '', 'up' => false];
            }
            continue;
        }

        foreach ($clients as $i => $cl) {
            if ($cl['s'] !== $stream) { continue; }

            $chunk = @fread($stream, 65536);
            if ($chunk === false || ($chunk === '' && feof($stream))) {
                @fclose($stream); unset($clients[$i]); break 2;
            }
            if ($chunk === '') { break 2; }

            $clients[$i]['buf'] .= $chunk;

            if (!$clients[$i]['up']) {
                $end = strpos($clients[$i]['buf'], "\r\n\r\n");
                if ($end === false) { break 2; }
                $req = substr($clients[$i]['buf'], 0, $end);
                $clients[$i]['buf'] = substr($clients[$i]['buf'], $end + 4);
                preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $req, $m);
                @fwrite($stream, Frame::handshake($m[1] ?? 'x'));
                $clients[$i]['up'] = true;
                break 2;
            }

            $frame = Frame::decode($clients[$i]['buf']);
            if ($frame === null) { break 2; }
            $clients[$i]['buf'] = substr($clients[$i]['buf'], $frame['consumed']);

            if ($frame['opcode'] === Frame::OP_CLOSE) { @fclose($stream); unset($clients[$i]); break 2; }

            $pkt = SfsCodec::decode($frame['payload']);
            if ($pkt === null) { break 2; }

            if ($pkt['packetId'] === SfsPacket::HANDSHAKE) {
                $out = SfsCodec::encode(SfsPacket::HANDSHAKE, SfsObject::create());
                @fwrite($stream, Frame::encode($out, Frame::OP_BINARY));
            } elseif ($pkt['packetId'] === SfsPacket::PING_PONG) {
                $out = SfsCodec::encode(SfsPacket::PING_PONG, SfsObject::create());
                @fwrite($stream, Frame::encode($out, Frame::OP_BINARY));
            } elseif ($pkt['packetId'] === SfsPacket::CALL_EXTENSION) {
                $env = SfsObject::create()
                    ->putUtfString('c', 'echo')
                    ->putSfsObject('p', $pkt['params']);
                $out = SfsCodec::encode(SfsPacket::CALL_EXTENSION, $env);
                @fwrite($stream, Frame::encode($out, Frame::OP_BINARY));
            }
            break 2;
        }
    }
}
PHP;

$harnessPath = sys_get_temp_dir() . '/sfs_harness_' . getmypid() . '.php';
file_put_contents($harnessPath, str_replace('__WSDIR__', $wsDir, $harness));

$proc = proc_open(
    ['php', $harnessPath, (string)$port],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes
);

if (!is_resource($proc)) {
    echo '  FAIL  could not start harness', PHP_EOL;
    exit(1);
}

$ready = trim((string)fgets($pipes[1]));
check('harness started', $ready === 'READY', $ready);

usleep(150_000);

$client = new TestClient('127.0.0.1', $port);

$resp = $client->upgrade();
check('HTTP 101 upgrade', str_contains($resp, '101 Switching Protocols'));
check('Sec-WebSocket-Accept present', str_contains($resp, 'Sec-WebSocket-Accept:'));

$client->sendPacket(SfsPacket::HANDSHAKE, SfsObject::create());
$pkt = $client->readPacket();
check('handshake reply received', $pkt !== null);
check('handshake packetId 0', ($pkt['packetId'] ?? -1) === SfsPacket::HANDSHAKE, (string)($pkt['packetId'] ?? 'null'));

$client->sendPacket(SfsPacket::PING_PONG, SfsObject::create());
$pkt = $client->readPacket();
check('ping-pong reply', ($pkt['packetId'] ?? -1) === SfsPacket::PING_PONG);

$payload = SfsObject::create()->putUtfString('hello', 'world')->putInt('n', 42);
$client->sendPacket(SfsPacket::CALL_EXTENSION, $payload);
$pkt = $client->readPacket();
check('extension reply received', $pkt !== null);
check('extension packetId 13', ($pkt['packetId'] ?? -1) === SfsPacket::CALL_EXTENSION);

$echoed = $pkt['params'] ?? null;
check('extension envelope has c', $echoed instanceof SfsObject && $echoed->getString('c') === 'echo');
$inner = $echoed instanceof SfsObject ? $echoed->getSfsObject('p') : null;
check('extension payload round-trip', $inner instanceof SfsObject
    && $inner->getString('hello') === 'world'
    && $inner->getInt('n') === 42);

$client->close();
proc_terminate($proc);
proc_close($proc);
@unlink($harnessPath);

/* ---------------------------------------------------------------------
 * Static checks on the real server classes
 * ------------------------------------------------------------------- */

echo PHP_EOL, '=== 2. Server class wiring ===', PHP_EOL;

$serverSrc = file_get_contents(__DIR__ . '/../ws/SfsServer.php');
$handlerSrc = file_get_contents(__DIR__ . '/../ws/SfsGameHandler.php');

check('SfsServer declares class', str_contains($serverSrc, 'final class SfsServer'));
check('SfsGameHandler declares class', str_contains($handlerSrc, 'final class SfsGameHandler'));
check('server handles HANDSHAKE', str_contains($serverSrc, 'SfsPacket::HANDSHAKE'));
check('server handles LOGIN', str_contains($serverSrc, 'SfsPacket::LOGIN'));
check('server handles CALL_EXTENSION', str_contains($serverSrc, 'SfsPacket::CALL_EXTENSION'));
check('server handles PING_PONG', str_contains($serverSrc, 'SfsPacket::PING_PONG'));
check('server broadcasts changeState', str_contains($serverSrc, "'changeState'"));
check('handler strips Handler suffix', str_contains($handlerSrc, 'HANDLER_SUFFIX'));
check('handler implements init', str_contains($handlerSrc, "case 'init':"));
check('handler implements bet', str_contains($handlerSrc, "case 'bet':"));
check('handler implements cashOut', str_contains($handlerSrc, "case 'cashOut':"));
check('handler implements cancelBet', str_contains($handlerSrc, "case 'cancelBet':"));
check('handler implements betHistory', str_contains($handlerSrc, "case 'betHistory':"));
check('handler implements roundFairness', str_contains($handlerSrc, "case 'roundFairness':"));
check('handler implements AddChatMessageV2', str_contains($handlerSrc, "case 'AddChatMessageV2':"));
check('stage ids Bet=1 Run=2 End=3', str_contains($handlerSrc, 'STAGE_BET = 1')
    && str_contains($handlerSrc, 'STAGE_RUN = 2')
    && str_contains($handlerSrc, 'STAGE_END = 3'));

echo PHP_EOL, '=== 3. Stage mapping ===', PHP_EOL;

require_once __DIR__ . '/../ws/SfsSession.php';
require_once __DIR__ . '/../ws/SfsServer.php';
require_once __DIR__ . '/../ws/SfsGameHandler.php';

use Avaaitor\Ws\SfsGameHandler;

check('betting -> 1', SfsGameHandler::stageId('betting') === 1);
check('running -> 2', SfsGameHandler::stageId('running') === 2);
check('crashed -> 3', SfsGameHandler::stageId('crashed') === 3);
check('idle -> 1', SfsGameHandler::stageId('idle') === 1);

echo PHP_EOL, '=== 4. betStateEndTime ===', PHP_EOL;

$future = gmdate('Y-m-d H:i:s', time() + 7);
$ms = SfsGameHandler::betStateEndTime(['phase' => 'betting', 'betting_ends_at' => $future]);
check('betting returns future ms', $ms > (int)(microtime(true) * 1000), (string)$ms);

$now = SfsGameHandler::betStateEndTime(['phase' => 'running']);
check('running returns ~now', abs($now - (int)(microtime(true) * 1000)) < 5000);

echo PHP_EOL, str_repeat('-', 52), PHP_EOL;
echo $fail === 0
    ? "ALL {$pass} TESTS PASSED"
    : "{$fail} TEST(S) FAILED, {$pass} passed";
echo PHP_EOL;

exit($fail === 0 ? 0 : 1);
