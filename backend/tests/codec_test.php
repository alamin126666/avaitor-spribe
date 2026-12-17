<?php
declare(strict_types=1);

/**
 * SFS2X codec round-trip test suite.
 *
 * Run: php tests/codec_test.php
 * Exit code 0 = all passed.
 */

require __DIR__ . '/../ws/ByteBuffer.php';
require __DIR__ . '/../ws/SfsType.php';
require __DIR__ . '/../ws/SfsObject.php';
require __DIR__ . '/../ws/SfsCodec.php';

use Avaaitor\Ws\ByteReader;
use Avaaitor\Ws\SfsArray;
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

echo '=== 1. SfsObject scalar round-trip ===', PHP_EOL;
$o = SfsObject::create();
$o->putBool('b', true);
$o->putByte('by', 100);          // BYTE is a *signed* int8 in SFS2X
$o->putShort('sh', 30000);
$o->putInt('i', 1234567);
$o->putLong('l', 9007199254740993);
$o->putFloat('f', 1.5);
$o->putDouble('d', 3.14159265358979);
$o->putUtfString('s', 'hello world');
$o->putNull('n');

$back = SfsObject::fromReader(new ByteReader($o->toBinary()));

check('bool',   $back->getBool('b') === true);
check('byte',   $back->getInt('by') === 100, (string) $back->getInt('by'));
check('short',  $back->getInt('sh') === 30000);
check('int',    $back->getInt('i') === 1234567);
check('long',   $back->getInt('l') === 9007199254740993);
check('float',  abs($back->getFloat('f') - 1.5) < 1e-6);
check('double', abs($back->getFloat('d') - 3.14159265358979) < 1e-12);
check('string', $back->getString('s') === 'hello world');
check('null',   $back->get('n') === null);
check('keys',   count($back->keys()) === 9, 'got ' . count($back->keys()));

echo PHP_EOL, '=== 2. Nested object + array ===', PHP_EOL;
$inner = SfsObject::create();
$inner->putUtfString('name', 'player1');
$inner->putInt('balance', 5000);

$arr = SfsArray::create();
$arr->addInt(1);
$arr->addUtfString('two');
$arr->addBool(false);
$arr->addSfsObject($inner);

$outer = SfsObject::create();
$outer->putSfsObject('user', $inner);
$outer->putSfsArray('list', $arr);
$outer->putIntArray('nums', [1, 2, 3, 4, 5]);
$outer->putUtfStringArray('strs', ['a', 'b', 'c']);
$outer->putByteArray('raw', "\x00\x01\x02\xff");

$back2 = SfsObject::fromReader(new ByteReader($outer->toBinary()));

$u = $back2->getSfsObject('user');
check('nested obj name',    $u !== null && $u->getString('name') === 'player1');
check('nested obj balance', $u !== null && $u->getInt('balance') === 5000);

$l = $back2->getSfsArray('list');
check('array size',   $l !== null && $l->size() === 4, 'got ' . ($l ? $l->size() : -1));
check('array[0] int', $l !== null && $l->get(0) === 1);
check('array[1] str', $l !== null && $l->get(1) === 'two');
check('array[2] bool', $l !== null && $l->get(2) === false);
check('array[3] obj', $l !== null && $l->getSfsObject(3) !== null);

check('int array',  $back2->get('nums') === [1, 2, 3, 4, 5], json_encode($back2->get('nums')));
check('str array',  $back2->get('strs') === ['a', 'b', 'c'], json_encode($back2->get('strs')));
check('byte array', $back2->get('raw') === "\x00\x01\x02\xff");

echo PHP_EOL, '=== 3. PHP array -> SfsObject -> PHP ===', PHP_EOL;
$php = [
    'action'  => 'init',
    'stateId' => 1,
    'players' => [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']],
    'balance' => 1234.56,
    'ok'      => true,
];
$rt = SfsObject::fromPhp($php)->toPhp();
check('fromPhp/toPhp action',  $rt['action'] === 'init');
check('fromPhp/toPhp stateId', $rt['stateId'] === 1);
check('fromPhp/toPhp nested',  is_array($rt['players']) && count($rt['players']) === 2);
check('fromPhp/toPhp balance', abs($rt['balance'] - 1234.56) < 1e-6);
check('fromPhp/toPhp bool',    $rt['ok'] === true);

echo PHP_EOL, '=== 4. Packet framing (SfsCodec) ===', PHP_EOL;
$payload = SfsObject::create();
$payload->putUtfString('cmd', 'ping');
$frame = SfsCodec::encode(SfsPacket::CALL_EXTENSION, $payload);

check('frame not empty', strlen($frame) > 0, strlen($frame) . ' bytes');
check('header 0x80',     ord($frame[0]) === 0x80, 'got 0x' . dechex(ord($frame[0])));

$bodyLen = unpack('n', substr($frame, 1, 2))[1];
check('length prefix matches', $bodyLen === strlen($frame) - 3, "len={$bodyLen} actual=" . (strlen($frame) - 3));

$decoded = SfsCodec::decode($frame);
check('decode returns array', is_array($decoded));
check('decoded packetId',   ($decoded['packetId'] ?? null) === SfsPacket::CALL_EXTENSION, var_export($decoded['packetId'] ?? null, true));
check('decoded controller', ($decoded['controller'] ?? null) === SfsPacket::CTRL_EXTENSION, var_export($decoded['controller'] ?? null, true));

$params = $decoded['params'] ?? null;
check('decoded params is SfsObject', $params instanceof SfsObject);
check('decoded params cmd', $params instanceof SfsObject && $params->getString('cmd') === 'ping');
check('consumed == frame length', ($decoded['consumed'] ?? -1) === strlen($frame), (string) ($decoded['consumed'] ?? -1));

echo PHP_EOL, '=== 5. Partial buffer returns null ===', PHP_EOL;
check('empty buffer', SfsCodec::decode('') === null);
check('header only',  SfsCodec::decode("\x80") === null);
check('truncated body', SfsCodec::decode(substr($frame, 0, strlen($frame) - 1)) === null);

echo PHP_EOL, '=== 6. decodeAll splits two packets ===', PHP_EOL;
$two = $frame . $frame;
$all = SfsCodec::decodeAll($two);
check('two packets', count($all['packets']) === 2, 'got ' . count($all['packets']));
check('no remainder', $all['rest'] === '', strlen($all['rest']) . ' bytes left');

// A realistic partial read: one whole frame followed by the start of the next.
$tail = substr($frame, 0, 10);
$all2 = SfsCodec::decodeAll($frame . $tail);
check('one packet + rest', count($all2['packets']) === 1 && $all2['rest'] === $tail, strlen($all2['rest']) . ' bytes left');

// A corrupt header must be reported, not silently swallowed.
$threw = false;
try {
    SfsCodec::decode("\x70corrupt");
} catch (\RuntimeException $e) {
    $threw = true;
}
check('corrupt header throws', $threw);

echo PHP_EOL, '=== 7. UTF-8 multibyte ===', PHP_EOL;
$u8 = SfsObject::create();
$u8->putUtfString('bn', 'আয়ান এজেন্ট');
$u8->putUtfString('emoji', '🚀✈️');
$rb = SfsObject::fromReader(new ByteReader($u8->toBinary()));
check('bengali utf8', $rb->getString('bn') === 'আয়ান এজেন্ট', $rb->getString('bn'));
check('emoji utf8',   $rb->getString('emoji') === '🚀✈️', $rb->getString('emoji'));

echo PHP_EOL, '=== 8. Empty object / array ===', PHP_EOL;
check('empty object', SfsObject::fromReader(new ByteReader(SfsObject::create()->toBinary()))->count() === 0);
check('empty array',  SfsArray::fromReader(new ByteReader(SfsArray::create()->toBinary()))->size() === 0);

echo PHP_EOL, '=== 9. Compression path (>1KB body) ===', PHP_EOL;
$big = SfsObject::create();
$big->putUtfString('blob', str_repeat('AVIATOR-', 400)); // 3200 bytes
$bigFrame = SfsCodec::encode(SfsPacket::CALL_EXTENSION, $big);
$bigHeader = ord($bigFrame[0]);
check('compression flag set', ($bigHeader & SfsCodec::FLAG_COMPRESSED) !== 0, 'header 0x' . dechex($bigHeader));
$bigDecoded = SfsCodec::decode($bigFrame);
check('compressed round-trip', ($bigDecoded['params'] ?? null) instanceof SfsObject
    && $bigDecoded['params']->getString('blob') === str_repeat('AVIATOR-', 400));

echo PHP_EOL, '=== 10. Handshake packet shape ===', PHP_EOL;
$hs = SfsCodec::encode(SfsPacket::HANDSHAKE, SfsObject::create());
$hsDecoded = SfsCodec::decode($hs);
check('handshake id 0', ($hsDecoded['packetId'] ?? -1) === SfsPacket::HANDSHAKE);
check('handshake empty params', ($hsDecoded['params'] ?? null) instanceof SfsObject
    && $hsDecoded['params']->count() === 0);

echo PHP_EOL, str_repeat('-', 52), PHP_EOL;
echo $fail === 0
    ? "ALL {$pass} TESTS PASSED"
    : "{$fail} TEST(S) FAILED, {$pass} passed";
echo PHP_EOL;

exit($fail === 0 ? 0 : 1);
