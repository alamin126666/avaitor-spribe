<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * File-based sliding-window rate limiter.
 */
final class RateLimiter
{
    public static function check(string $key, ?int $max = null, ?int $window = null): bool
    {
        $max    = $max ?? (int)Config::get('security.rate_limit.max', 120);
        $window = $window ?? (int)Config::get('security.rate_limit.window', 60);

        $dir = (string)Config::get('logging.path', sys_get_temp_dir()) . '/ratelimit';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $file = $dir . '/' . hash('sha256', $key) . '.json';
        $now  = time();

        $hits = [];
        if (is_file($file)) {
            $raw  = @file_get_contents($file);
            $data = $raw ? json_decode($raw, true) : null;
            if (is_array($data)) {
                $hits = array_values(array_filter($data, static fn($t) => is_int($t) && $t > $now - $window));
            }
        }

        if (count($hits) >= $max) {
            return false;
        }

        $hits[] = $now;
        @file_put_contents($file, json_encode($hits), LOCK_EX);

        return true;
    }

    public static function middleware(): callable
    {
        return static function (Request $req, callable $next): void {
            $key = $req->ip() . '|' . $req->path;
            if (!self::check($key)) {
                Response::error('Too many requests — slow down', 429, 'RATE_LIMITED');
                return;
            }
            $next($req);
        };
    }
}
