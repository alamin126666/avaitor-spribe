<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * HS256 JWT implementation (no external dependency).
 */
final class Jwt
{
    public static function encode(array $payload, ?int $ttl = null): string
    {
        $secret = (string)Config::get('jwt.secret');
        $ttl    = $ttl ?? (int)Config::get('jwt.ttl', 604800);
        $now    = time();

        $payload = array_merge([
            'iss' => Config::get('jwt.issuer', 'avaaitor'),
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(12)),
        ], $payload);

        $header    = ['typ' => 'JWT', 'alg' => 'HS256'];
        $segments  = [
            self::b64(json_encode($header, JSON_UNESCAPED_SLASHES)),
            self::b64(json_encode($payload, JSON_UNESCAPED_SLASHES)),
        ];
        $signature = hash_hmac('sha256', implode('.', $segments), $secret, true);
        $segments[] = self::b64($signature);

        return implode('.', $segments);
    }

    /**
     * @return array|null Decoded payload, or null when invalid/expired.
     */
    public static function decode(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$h, $p, $s] = $parts;
        $secret      = (string)Config::get('jwt.secret');
        $expected    = self::b64(hash_hmac('sha256', $h . '.' . $p, $secret, true));

        if (!hash_equals($expected, $s)) {
            return null;
        }

        $payload = json_decode(self::unb64($p), true);
        if (!is_array($payload)) {
            return null;
        }

        $now = time();
        if (isset($payload['exp']) && $now >= (int)$payload['exp']) {
            return null;
        }
        if (isset($payload['nbf']) && $now < (int)$payload['nbf']) {
            return null;
        }

        return $payload;
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $encoded): string
    {
        $padded = str_pad(strtr($encoded, '-_', '+/'), (int)(ceil(strlen($encoded) / 4) * 4), '=');
        return (string)base64_decode($padded, true);
    }
}
