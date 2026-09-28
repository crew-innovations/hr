<?php

declare(strict_types=1);

namespace App\Core;

final class Request
{
    /** @var array<string,string> route parameters */
    public array $params = [];

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,mixed> $files
     * @param array<string,mixed> $server
     * @param array<string,string> $cookies
     */
    public function __construct(
        private string $method,
        private string $path,
        private array $query = [],
        private array $post = [],
        private array $files = [],
        private array $server = [],
        private array $cookies = [],
        private ?string $rawBody = null,
    ) {
    }

    public static function capture(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        // Support installs in a sub-directory (e.g. /hr/public)
        $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if ($scriptDir !== '' && $scriptDir !== '/' && (str_starts_with($path, $scriptDir . '/') || $path === $scriptDir)) {
            $path = substr($path, strlen($scriptDir)) ?: '/';
        } elseif (str_ends_with($scriptDir, '/public')) {
            // project root used as document root; .htaccess rewrites to /public internally
            $parent = substr($scriptDir, 0, -7);
            if ($parent !== '' && str_starts_with($path, $parent . '/')) {
                $path = substr($path, strlen($parent)) ?: '/';
            }
        }
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $post = $_POST;
        $raw = null;
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $raw = file_get_contents('php://input') ?: '';
            if (str_contains($contentType, 'application/json')) {
                $decoded = json_decode($raw, true);
                $post = is_array($decoded) ? $decoded : [];
            }
        }
        return new self($method, '/' . trim($path, '/'), $_GET, $post, $_FILES, $_SERVER, $_COOKIE, $raw);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path === '/' ? '/' : rtrim($this->path, '/');
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function query(string $key, mixed $default = null): mixed
    {
        $value = $this->query[$key] ?? $default;
        return is_string($value) ? trim($value) : $value;
    }

    /** @return array<string,mixed> */
    public function allQuery(): array
    {
        return $this->query;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $value = $this->post[$key] ?? $this->query[$key] ?? $default;
        return is_string($value) ? trim($value) : $value;
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return array_merge($this->query, $this->post);
    }

    /**
     * @param list<string> $keys
     * @return array<string,mixed>
     */
    public function only(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $this->input($key);
        }
        return $out;
    }

    /** @return array<int|string,mixed> */
    public function array(string $key): array
    {
        $value = $this->post[$key] ?? $this->query[$key] ?? [];
        return is_array($value) ? $value : [];
    }

    /** @return array<string,mixed>|null */
    public function file(string $key): ?array
    {
        $file = $this->files[$key] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return $file;
    }

    /**
     * Multiple files from one input (name="field[]"), normalised to a list of
     * $_FILES-style entries. Empty slots are dropped.
     *
     * @return list<array<string,mixed>>
     */
    public function files(string $key): array
    {
        $raw = $this->files[$key] ?? null;
        if (!is_array($raw) || !isset($raw['name'])) {
            return [];
        }
        if (!is_array($raw['name'])) {
            return ($raw['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? [] : [$raw];
        }
        $out = [];
        foreach (array_keys($raw['name']) as $i) {
            $file = [];
            foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $k) {
                $file[$k] = $raw[$k][$i] ?? null;
            }
            if (is_scalar($file['name']) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $out[] = $file;
            }
        }
        return $out;
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $this->server[$key] ?? null;
        if ($value === null && strtolower($name) === 'content-type') {
            $value = $this->server['CONTENT_TYPE'] ?? null;
        }
        return $value === null ? null : (string) $value;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    private static function isPublicIp(string $ip): bool
    {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /**
     * Forwarding headers are only believed when the request reaches PHP through a proxy we trust:
     * TRUST_PROXY=true in .env, or the direct peer is a private/loopback address (the host's own
     * internal front server, as on many shared hosts). A visitor on the internet can never be a
     * private address, so they cannot use this to fake their IP.
     */
    public function viaTrustedProxy(): bool
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        return (bool) Env::get('TRUST_PROXY', false) || ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) && !self::isPublicIp($remote));
    }

    /** Right-most public address in X-Forwarded-For (the one written by the proxy itself; left entries can be forged). */
    public function forwardedClientIp(): ?string
    {
        $list = array_reverse(array_map('trim', explode(',', (string) ($this->server['HTTP_X_FORWARDED_FOR'] ?? ''))));
        foreach ($list as $candidate) {
            if (self::isPublicIp($candidate)) {
                return $candidate;
            }
        }
        $real = trim((string) ($this->server['HTTP_X_REAL_IP'] ?? ''));
        return self::isPublicIp($real) ? $real : null;
    }

    public function ip(): string
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
        if ($this->viaTrustedProxy()) {
            return $this->forwardedClientIp() ?? $remote;
        }
        return $remote;
    }

    /**
     * True when the site appears to sit behind a CDN/proxy we do not trust: the direct peer is a
     * public address but the forwarding headers name a different client. Hostinger's own servers
     * add X-Forwarded-For / X-Real-IP with the same address, which is not a problem.
     *
     * @return array{warning:bool,remote:string,forwarded_for:string,real_ip:string,cf_ip:string,detected:string}
     */
    public function proxyDiagnostics(): array
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        $cf = trim((string) ($this->server['HTTP_CF_CONNECTING_IP'] ?? ''));
        $other = $this->forwardedClientIp();
        $warning = !$this->viaTrustedProxy() && self::isPublicIp($remote)
            && (($cf !== '' && $cf !== $remote) || ($other !== null && $other !== $remote));
        return [
            'warning' => $warning,
            'remote' => $remote,
            'forwarded_for' => (string) ($this->server['HTTP_X_FORWARDED_FOR'] ?? ''),
            'real_ip' => (string) ($this->server['HTTP_X_REAL_IP'] ?? ''),
            'cf_ip' => $cf,
            'detected' => $this->ip(),
        ];
    }

    public function userAgent(): string
    {
        return mb_substr((string) ($this->server['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public function isAjax(): bool
    {
        return strtolower($this->header('X-Requested-With') ?? '') === 'xmlhttprequest';
    }

    public function wantsJson(): bool
    {
        return $this->isAjax()
            || str_contains($this->header('Accept') ?? '', 'application/json')
            || str_starts_with($this->path(), '/api/');
    }

    public function isSecure(): bool
    {
        if (!empty($this->server['HTTPS']) && $this->server['HTTPS'] !== 'off') {
            return true;
        }
        return $this->viaTrustedProxy() && ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    public function rawBody(): string
    {
        return $this->rawBody ?? '';
    }

    public function param(string $key): ?string
    {
        return $this->params[$key] ?? null;
    }
}
