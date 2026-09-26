<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Small router: "GET /employees/{id}" style patterns, per-route middleware,
 * and route groups sharing a prefix + middleware.
 */
final class Router
{
    /** @var list<array{method:string,pattern:string,regex:string,handler:array{0:class-string,1:string}|callable,middleware:list<string>}> */
    private array $routes = [];
    /** @var list<array{prefix:string,middleware:list<string>}> */
    private array $groupStack = [];

    public function get(string $path, array|callable $handler, array $middleware = []): void
    {
        $this->add('GET', $path, $handler, $middleware);
    }

    public function post(string $path, array|callable $handler, array $middleware = []): void
    {
        $this->add('POST', $path, $handler, $middleware);
    }

    /** @param list<string> $middleware */
    public function group(string $prefix, array $middleware, callable $callback): void
    {
        $this->groupStack[] = ['prefix' => $prefix, 'middleware' => $middleware];
        $callback($this);
        array_pop($this->groupStack);
    }

    /** @param list<string> $middleware */
    public function add(string $method, string $path, array|callable $handler, array $middleware = []): void
    {
        $prefix = '';
        $stackMiddleware = [];
        foreach ($this->groupStack as $group) {
            $prefix .= $group['prefix'];
            $stackMiddleware = array_merge($stackMiddleware, $group['middleware']);
        }
        $pattern = '/' . trim($prefix . $path, '/');
        $regex = '#^' . preg_replace('#\{([a-z_]+)\}#', '(?P<$1>[A-Za-z0-9_.\-]+)', $pattern) . '$#';
        $this->routes[] = [
            'method' => $method,
            'pattern' => $pattern,
            'regex' => $regex,
            'handler' => $handler,
            'middleware' => array_merge($stackMiddleware, $middleware),
        ];
    }

    /**
     * @return array{handler:array|callable,middleware:list<string>,params:array<string,string>}
     */
    public function match(string $method, string $path): array
    {
        $methodMismatch = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            if ($route['method'] !== $method && !($method === 'HEAD' && $route['method'] === 'GET')) {
                $methodMismatch = true;
                continue;
            }
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            return ['handler' => $route['handler'], 'middleware' => $route['middleware'], 'params' => $params];
        }
        throw new HttpException($methodMismatch ? 405 : 404);
    }
}
