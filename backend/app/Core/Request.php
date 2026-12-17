<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Immutable-ish HTTP request wrapper.
 */
final class Request
{
    public string $method;
    public string $path;
    public array $query;
    public array $body;
    public array $headers;
    public array $files;
    public array $params = [];
    public ?array $user = null;

    public function __construct()
    {
        $this->method  = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri           = $_SERVER['REQUEST_URI'] ?? '/';
        $this->path    = '/' . trim(parse_url($uri, PHP_URL_PATH) ?: '/', '/');
        $this->query   = $_GET ?? [];
        $this->headers = $this->collectHeaders();
        $this->files   = $_FILES ?? [];
        $this->body    = $this->parseBody();
    }

    private function collectHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', '-', strtolower(substr($key, 5)));
                $headers[$name] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = $_SERVER['CONTENT_LENGTH'];
        }
        return $headers;
    }

    private function parseBody(): array
    {
        $contentType = strtolower($this->headers['content-type'] ?? '');

        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input') ?: '';
            if ($raw === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
            $raw = file_get_contents('php://input') ?: '';
            if ($raw !== '') {
                parse_str($raw, $parsed);
                return is_array($parsed) ? $parsed : [];
            }
        }

        if (!empty($_POST)) {
            return $_POST;
        }

        return [];
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth && preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            return trim($m[1]);
        }
        $token = $this->query['token'] ?? $this->body['token'] ?? null;
        return is_string($token) && $token !== '' ? $token : null;
    }

    public function ip(): string
    {
        foreach (['x-forwarded-for', 'x-real-ip', 'cf-connecting-ip'] as $h) {
            $val = $this->header($h);
            if ($val) {
                return trim(explode(',', $val)[0]);
            }
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    public function userAgent(): string
    {
        return substr($this->header('user-agent', '') ?? '', 0, 255);
    }

    public function isJson(): bool
    {
        return str_contains(strtolower($this->headers['content-type'] ?? ''), 'application/json');
    }
}
