<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * JSON response helper + CORS.
 */
final class Response
{
    public static function cors(): void
    {
        $origins = Config::get('security.cors_origins', ['*']);
        $origin  = $_SERVER['HTTP_ORIGIN'] ?? '';

        if (in_array('*', $origins, true)) {
            header('Access-Control-Allow-Origin: *');
        } elseif ($origin !== '' && in_array($origin, $origins, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
        }

        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Request-Id');
        header('Access-Control-Max-Age: 86400');
        header('Access-Control-Allow-Credentials: false');
    }

    public static function json(mixed $data, int $status = 200, array $extraHeaders = []): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Powered-By: AVAAITOR');
        foreach ($extraHeaders as $k => $v) {
            header("{$k}: {$v}");
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function ok(mixed $data = null, array $meta = []): void
    {
        $payload = ['success' => true, 'data' => $data];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }
        self::json($payload, 200);
    }

    public static function created(mixed $data = null): void
    {
        self::json(['success' => true, 'data' => $data], 201);
    }

    public static function error(string $message, int $status = 400, string $code = 'BAD_REQUEST', array $details = []): void
    {
        $payload = [
            'success' => false,
            'error'   => [
                'code'    => $code,
                'message' => $message,
            ],
        ];
        if ($details !== []) {
            $payload['error']['details'] = $details;
        }
        self::json($payload, $status);
    }

    public static function noContent(): void
    {
        http_response_code(204);
    }

    public static function text(string $body, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
    }
}
