<?php

declare(strict_types=1);

namespace Everrond\Http;

/**
 * Immutable HTTP request abstraction for the pure PHP REST API.
 */
final readonly class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $params
     * @param array<string, mixed> $files
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query,
        public array $body,
        public array $headers,
        public string $clientIp,
        public array $params = [],
        public array $files = [],
    ) {}

    public static function fromGlobals(): self
    {
        $method = strtoupper(is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET');
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        $parsedPath = parse_url($uri, PHP_URL_PATH);
        $path = is_string($parsedPath) ? $parsedPath : '/';

        // Normalize /api/... and /public/api.php/... prefixes
        $path = preg_replace('#^(/public)?/api(\.php)?#', '', $path) ?? $path;
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        $path = rtrim($path, '/') ?: '/';

        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $query[$k] = (string) $v;
            }
        }

        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (is_string($k) && is_string($v) && str_starts_with($k, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($k, 5)));
                $headers[$name] = $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && !isset($headers['authorization'])) {
            $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $body = [];
        $contentType = $headers['content-type'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $body = $decoded;
                }
            }
        } else {
            foreach ($_POST as $k => $v) {
                if (is_string($k)) {
                    $body[$k] = $v;
                }
            }
        }

        $ip = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1';

        /** @var array<string, mixed> $files */
        $files = $_FILES;

        return new self($method, $path, $query, $body, $headers, $ip, [], $files);
    }

    /**
     * @param array<string, string> $params
     */
    public function withParams(array $params): self
    {
        return new self(
            $this->method,
            $this->path,
            $this->query,
            $this->body,
            $this->headers,
            $this->clientIp,
            $params,
            $this->files,
        );
    }

    public function bearerToken(): ?string
    {
        $auth = $this->headers['authorization'] ?? '';
        if (str_starts_with($auth, 'Bearer ')) {
            $token = trim(substr($auth, 7));
            return $token !== '' ? $token : null;
        }
        return null;
    }

    public function bodyString(string $key, string $default = ''): string
    {
        $val = $this->body[$key] ?? null;
        return is_scalar($val) ? trim((string) $val) : $default;
    }

    public function bodyInt(string $key, int $default = 0): int
    {
        $val = $this->body[$key] ?? null;
        return is_numeric($val) ? (int) $val : $default;
    }

    public function bodyBool(string $key, bool $default = false): bool
    {
        $val = $this->body[$key] ?? null;
        if (is_bool($val)) {
            return $val;
        }
        if (is_int($val) || is_string($val)) {
            return in_array((string) $val, ['1', 'true', 'yes'], true);
        }
        return $default;
    }

    public function paramInt(string $key, int $default = 0): int
    {
        $val = $this->params[$key] ?? null;
        return is_numeric($val) ? (int) $val : $default;
    }

    public function queryInt(string $key, int $default = 0): int
    {
        $val = $this->query[$key] ?? null;
        return is_numeric($val) ? (int) $val : $default;
    }
}
