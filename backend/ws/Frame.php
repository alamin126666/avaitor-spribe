<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

/**
 * Minimal RFC6455 WebSocket frame codec.
 */
final class Frame
{
    public const OP_CONT   = 0x0;
    public const OP_TEXT   = 0x1;
    public const OP_BINARY = 0x2;
    public const OP_CLOSE  = 0x8;
    public const OP_PING   = 0x9;
    public const OP_PONG   = 0xA;

    /**
     * Encode a server->client frame (never masked).
     */
    public static function encode(string $payload, int $opcode = self::OP_TEXT): string
    {
        $length = strlen($payload);
        $header = chr(0x80 | ($opcode & 0x0F));

        if ($length < 126) {
            $header .= chr($length);
        } elseif ($length < 65536) {
            $header .= chr(126) . pack('n', $length);
        } else {
            $header .= chr(127) . pack('J', $length);
        }

        return $header . $payload;
    }

    /**
     * Try to decode one client frame from the buffer.
     *
     * @return array{opcode:int, payload:string, consumed:int}|null
     *         null when more bytes are needed.
     */
    public static function decode(string $buffer): ?array
    {
        $len = strlen($buffer);
        if ($len < 2) {
            return null;
        }

        $first  = ord($buffer[0]);
        $second = ord($buffer[1]);

        $opcode = $first & 0x0F;
        $masked = ($second & 0x80) !== 0;
        $length = $second & 0x7F;
        $offset = 2;

        if ($length === 126) {
            if ($len < 4) {
                return null;
            }
            $length = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            if ($len < 10) {
                return null;
            }
            $length = unpack('J', substr($buffer, 2, 8))[1];
            $offset = 10;
        }

        $maskKey = '';
        if ($masked) {
            if ($len < $offset + 4) {
                return null;
            }
            $maskKey = substr($buffer, $offset, 4);
            $offset += 4;
        }

        if ($len < $offset + $length) {
            return null;
        }

        $payload = substr($buffer, $offset, $length);

        if ($masked && $maskKey !== '') {
            $unmasked = '';
            for ($i = 0; $i < $length; $i++) {
                $unmasked .= $payload[$i] ^ $maskKey[$i % 4];
            }
            $payload = $unmasked;
        }

        return [
            'opcode'   => $opcode,
            'payload'  => $payload,
            'consumed' => $offset + $length,
        ];
    }

    /**
     * Build the 101 Switching Protocols handshake response.
     */
    public static function handshake(string $key): string
    {
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));

        return "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";
    }
}
