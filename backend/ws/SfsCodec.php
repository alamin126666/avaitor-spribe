<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

/**
 * SFS2X packet framing.
 *
 * Verified against the client bundle's `onPacketWrite` / `onPacketRead`:
 *
 *   WRITE:
 *     body   = SFSObject{ c: BYTE(controller), a: SHORT(action), p: SFS_OBJECT(params) }
 *     header = 0x80
 *              | 0x20 when the body is compressed (zlib)
 *              | 0x08 when the body length needs 4 bytes instead of 2
 *     packet = u8 header | u16|u32 bodyLen | body
 *
 *   READ:
 *     header = u8
 *     compressed = (header & 0x20) !== 0
 *     bigLen     = (header & 0x08) !== 0
 *     bodyLen    = bigLen ? u32 : u16
 *     body       = next bodyLen bytes  (inflate when compressed)
 *     packet     = SFSObject parsed from body
 */
final class SfsCodec
{
    public const HEADER_BASE        = 0x80;
    public const FLAG_COMPRESSED    = 0x20;
    public const FLAG_LONG_LENGTH   = 0x08;

    /** Bodies larger than this are zlib-compressed, matching the client. */
    public const COMPRESSION_THRESHOLD = 1024;

    /** Hard cap so a malicious peer cannot exhaust memory. */
    public const MAX_BODY = 4 * 1024 * 1024;

    /**
     * Build a complete SFS2X packet.
     *
     * @param int       $packetId  One of SfsPacket::* (Handshake, Login, ...)
     * @param SfsObject $params    The `p` payload
     * @param int       $controller Controller id (defaults to the extension controller)
     */
    public static function encode(int $packetId, SfsObject $params, int $controller = SfsPacket::CTRL_EXTENSION): string
    {
        $body = (new SfsObject())
            ->putByte(SfsPacket::KEY_CONTROLLER, $controller)
            ->putShort(SfsPacket::KEY_ACTION, $packetId)
            ->putSfsObject(SfsPacket::KEY_PARAMS, $params)
            ->toBinary();

        $header = self::HEADER_BASE;

        if (strlen($body) > self::COMPRESSION_THRESHOLD) {
            $compressed = gzcompress($body, 6);
            if ($compressed !== false && strlen($compressed) < strlen($body)) {
                $body = $compressed;
                $header |= self::FLAG_COMPRESSED;
            }
        }

        $len = strlen($body);
        if ($len > 0xFFFF) {
            $header |= self::FLAG_LONG_LENGTH;
            return chr($header) . pack('N', $len) . $body;
        }

        return chr($header) . pack('n', $len) . $body;
    }

    /**
     * Try to decode one packet from the front of $buffer.
     *
     * @return array{packetId:int, controller:int, params:SfsObject, consumed:int}|null
     *         null when more bytes are required.
     */
    public static function decode(string $buffer): ?array
    {
        $len = strlen($buffer);
        if ($len < 3) {
            return null;
        }

        $header = ord($buffer[0]);

        if (($header & self::HEADER_BASE) === 0) {
            throw new \RuntimeException(
                'SfsCodec: bad header 0x' . dechex($header) . ' (0x80 bit not set)'
            );
        }

        $compressed = ($header & self::FLAG_COMPRESSED) !== 0;
        $longLength = ($header & self::FLAG_LONG_LENGTH) !== 0;

        if ($longLength) {
            if ($len < 5) {
                return null;
            }
            $bodyLen = unpack('N', substr($buffer, 1, 4))[1];
            $offset  = 5;
        } else {
            $bodyLen = unpack('n', substr($buffer, 1, 2))[1];
            $offset  = 3;
        }

        if ($bodyLen > self::MAX_BODY) {
            throw new \RuntimeException('SfsCodec: body too large (' . $bodyLen . ' bytes)');
        }

        if ($len < $offset + $bodyLen) {
            return null;
        }

        $body = substr($buffer, $offset, $bodyLen);

        if ($compressed) {
            $inflated = @gzuncompress($body);
            if ($inflated === false) {
                throw new \RuntimeException('SfsCodec: failed to inflate compressed body');
            }
            $body = $inflated;
        }

        $reader = new ByteReader($body);
        $packet = SfsObject::fromReader($reader);

        $controller = (int)$packet->get(SfsPacket::KEY_CONTROLLER, 0);
        $packetId   = (int)$packet->get(SfsPacket::KEY_ACTION, 0);
        $params     = $packet->getSfsObject(SfsPacket::KEY_PARAMS) ?? new SfsObject();

        return [
            'packetId'   => $packetId,
            'controller' => $controller,
            'params'     => $params,
            'consumed'   => $offset + $bodyLen,
        ];
    }

    /**
     * Decode every complete packet currently in $buffer.
     *
     * @return array{packets:list<array{packetId:int,controller:int,params:SfsObject}>, rest:string}
     */
    public static function decodeAll(string $buffer): array
    {
        $packets = [];
        $rest    = $buffer;

        while (true) {
            $decoded = self::decode($rest);
            if ($decoded === null) {
                break;
            }
            $packets[] = [
                'packetId'   => $decoded['packetId'],
                'controller' => $decoded['controller'],
                'params'     => $decoded['params'],
            ];
            $rest = substr($rest, $decoded['consumed']);
        }

        return ['packets' => $packets, 'rest' => $rest];
    }

    /** Hex dump helper for logging. */
    public static function hexDump(string $bytes, int $max = 96): string
    {
        $slice = substr($bytes, 0, $max);
        $hex   = strtoupper(implode(' ', str_split(bin2hex($slice), 2)));
        return strlen($bytes) > $max ? $hex . ' …' : $hex;
    }
}
