<?php

declare(strict_types=1);

namespace Everrond\Http;

use Everrond\Domain\DomainException;
use Throwable;

/**
 * Lightweight regex REST router with zero external dependencies.
 */
final class Router
{
    /**
     * @var list<array{method: string, pattern: string, handler: callable(Request): Response}>
     */
    private array $routes = [];

    /**
     * @param callable(Request): Response $handler
     */
    public function add(string $method, string $path, callable $handler): void
    {
        $pattern = preg_replace('#\{([a-zA-Z0-9_]+)\}#', '(?P<$1>[^/]+)', $path);
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => '#^' . ($pattern ?? $path) . '$#',
            'handler' => $handler,
        ];
    }

    public function dispatch(Request $request, bool $debug = false): Response
    {
        if ($request->method === 'OPTIONS') {
            return new Response(204, '', [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
                'Access-Control-Allow-Headers' => 'Authorization, Content-Type',
            ]);
        }

        foreach ($this->routes as $route) {
            if ($route['method'] !== $request->method) {
                continue;
            }
            if (preg_match($route['pattern'], $request->path, $matches) === 1) {
                $params = [];
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = $value;
                    }
                }
                try {
                    return ($route['handler'])($request->withParams($params));
                } catch (DomainException $e) {
                    return Response::error($e->getMessage(), $e->errorCode, $e->statusCode);
                } catch (Throwable $e) {
                    error_log(sprintf(
                        '[Everrond API 500] %s %s -> %s: %s in %s:%d',
                        $request->method,
                        $request->path,
                        $e::class,
                        $e->getMessage(),
                        $e->getFile(),
                        $e->getLine(),
                    ));
                    $message = $debug ? $e->getMessage() : 'Internal server error.';
                    return Response::error($message, 'internal_error', 500);
                }
            }
        }

        return Response::error('Endpoint not found.', 'not_found', 404);
    }
}
