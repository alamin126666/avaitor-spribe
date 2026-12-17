<?php
declare(strict_types=1);

namespace Avaaitor\Core;

/**
 * Minimal regex router with middleware support.
 */
final class Router
{
    /** @var array<int, array{method:string, pattern:string, regex:string, keys:array, handler:callable, middleware:array}> */
    private array $routes = [];
    private array $groupMiddleware = [];
    private string $groupPrefix = '';
    private array $globalMiddleware = [];

    public function use(callable $middleware): self
    {
        $this->globalMiddleware[] = $middleware;
        return $this;
    }

    public function group(string $prefix, callable $callback, array $middleware = []): void
    {
        $prevPrefix = $this->groupPrefix;
        $prevMw     = $this->groupMiddleware;

        $this->groupPrefix     = rtrim($prevPrefix . '/' . trim($prefix, '/'), '/');
        $this->groupMiddleware = array_merge($prevMw, $middleware);

        $callback($this);

        $this->groupPrefix     = $prevPrefix;
        $this->groupMiddleware = $prevMw;
    }

    public function add(string $method, string $path, callable $handler, array $middleware = []): void
    {
        $full = $this->groupPrefix . '/' . trim($path, '/');
        $full = '/' . trim($full, '/');
        if ($full === '//') {
            $full = '/';
        }

        $keys  = [];
        $regex = preg_replace_callback(
            '#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#',
            static function (array $m) use (&$keys): string {
                $keys[] = $m[1];
                return '([^/]+)';
            },
            $full
        );
        $regex = '#^' . $regex . '$#';

        $this->routes[] = [
            'method'     => strtoupper($method),
            'pattern'    => $full,
            'regex'      => $regex,
            'keys'       => $keys,
            'handler'    => $handler,
            'middleware' => array_merge($this->groupMiddleware, $middleware),
        ];
    }

    public function get(string $p, callable $h, array $mw = []): void    { $this->add('GET', $p, $h, $mw); }
    public function post(string $p, callable $h, array $mw = []): void   { $this->add('POST', $p, $h, $mw); }
    public function put(string $p, callable $h, array $mw = []): void    { $this->add('PUT', $p, $h, $mw); }
    public function patch(string $p, callable $h, array $mw = []): void  { $this->add('PATCH', $p, $h, $mw); }
    public function delete(string $p, callable $h, array $mw = []): void { $this->add('DELETE', $p, $h, $mw); }

    public function dispatch(Request $request): void
    {
        $method = $request->method;
        $path   = $request->path;

        if ($method === 'OPTIONS') {
            Response::cors();
            Response::noContent();
            return;
        }

        $allowedMethods = [];

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }

            if ($route['method'] !== $method) {
                $allowedMethods[] = $route['method'];
                continue;
            }

            array_shift($matches);
            $params = [];
            foreach ($route['keys'] as $i => $key) {
                $params[$key] = $matches[$i] ?? null;
            }
            $request->params = $params;

            $pipeline = array_merge($this->globalMiddleware, $route['middleware']);
            $this->runPipeline($pipeline, $request, $route['handler']);
            return;
        }

        if ($allowedMethods !== []) {
            Response::error('Method not allowed', 405, 'METHOD_NOT_ALLOWED', ['allowed' => array_values(array_unique($allowedMethods))]);
            return;
        }

        Response::error('Endpoint not found: ' . $path, 404, 'NOT_FOUND');
    }

    private function runPipeline(array $middleware, Request $request, callable $handler): void
    {
        $runner = static function (Request $req) use ($handler): void {
            $handler($req);
        };

        foreach (array_reverse($middleware) as $mw) {
            $next   = $runner;
            $runner = static function (Request $req) use ($mw, $next): void {
                $mw($req, $next);
            };
        }

        $runner($request);
    }
}
