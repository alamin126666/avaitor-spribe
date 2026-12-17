<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

/**
 * STOMP 1.2 frame parser / serializer.
 *
 * Frame layout:
 *   COMMAND\n
 *   header:value\n
 *   \n
 *   body\0
 */
final class Stomp
{
    /**
     * Parse all complete frames out of a buffer.
     *
     * @return array{0: array<int,array{command:string,headers:array<string,string>,body:string}>, 1: string}
     *         [frames, remaining buffer]
     */
    public static function parse(string $buffer): array
    {
        $frames = [];

        while (true) {
            $nul = strpos($buffer, "\0");
            if ($nul === false) {
                break;
            }

            $raw    = substr($buffer, 0, $nul);
            $buffer = substr($buffer, $nul + 1);

            // Skip leading EOLs (heart-beats)
            $raw = ltrim($raw, "\r\n");
            if ($raw === '') {
                continue;
            }

            $split = strpos($raw, "\n\n");
            if ($split === false) {
                $head = $raw;
                $body = '';
            } else {
                $head = substr($raw, 0, $split);
                $body = substr($raw, $split + 2);
            }

            $lines   = explode("\n", str_replace("\r", '', $head));
            $command = strtoupper(trim(array_shift($lines) ?? ''));
            if ($command === '') {
                continue;
            }

            $headers = [];
            foreach ($lines as $line) {
                if ($line === '' || !str_contains($line, ':')) {
                    continue;
                }
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }

            $frames[] = [
                'command' => $command,
                'headers' => $headers,
                'body'    => $body,
            ];
        }

        return [$frames, $buffer];
    }

    /**
     * Serialize a server frame.
     */
    public static function frame(string $command, array $headers = [], string $body = ''): string
    {
        $out = $command . "\n";
        foreach ($headers as $key => $value) {
            $out .= $key . ':' . $value . "\n";
        }
        $out .= "\n" . $body . "\0";

        return $out;
    }

    public static function connected(string $version = '1.2'): string
    {
        return self::frame('CONNECTED', [
            'version'         => $version,
            'heart-beat'      => '10000,10000',
            'session'         => bin2hex(random_bytes(8)),
            'server'          => 'AVAAITOR/1.0',
            'content-length'  => '0',
        ]);
    }

    public static function message(string $destination, string $body, array $extra = []): string
    {
        return self::frame('MESSAGE', array_merge([
            'destination'    => $destination,
            'message-id'     => bin2hex(random_bytes(8)),
            'content-type'   => 'application/json',
            'content-length' => (string)strlen($body),
        ], $extra), $body);
    }

    public static function error(string $message, array $extra = []): string
    {
        return self::frame('ERROR', array_merge([
            'message'        => $message,
            'content-type'   => 'text/plain',
            'content-length' => (string)strlen($message),
        ], $extra), $message);
    }

    public static function receipt(string $id): string
    {
        return self::frame('RECEIPT', ['receipt-id' => $id]);
    }
}
