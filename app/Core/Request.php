<?php

declare(strict_types=1);

namespace App\Core;

use App\Helpers\Ip;

/**
 * Immutable view of an HTTP request. Built from PHP globals in production, from arrays in tests.
 */
final class Request
{
    /** @var array<string,string> lower-case header name => value */
    private array $headers = [];

    /**
     * @param array<string,mixed> $server
     * @param array<string,mixed> $query
     */
    public function __construct(private array $server, private ?string $body = null, private array $query = [])
    {
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $this->headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $this->headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        // Apache CGI/FastCGI often strips Authorization; .htaccess re-exports it under these names.
        if (!isset($this->headers['authorization'])) {
            foreach (['REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_MCP_AUTHORIZATION'] as $alt) {
                if (!empty($server[$alt]) && is_string($server[$alt])) {
                    $this->headers['authorization'] = $server[$alt];
                    break;
                }
            }
        }
    }

    public static function fromGlobals(): self
    {
        $server = $_SERVER;
        if (!isset($server['HTTP_AUTHORIZATION']) && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $server['HTTP_AUTHORIZATION'] = (string) $value;
                }
            }
        }
        return new self($server, null, $_GET);
    }

    public function method(): string
    {
        return strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET'));
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** @return array<string,string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function query(string $key): ?string
    {
        $v = $this->query[$key] ?? null;
        return is_string($v) ? $v : null;
    }

    public function server(string $key): mixed
    {
        return $this->server[$key] ?? null;
    }

    /** @return array<string,mixed> */
    public function serverParams(): array
    {
        return $this->server;
    }

    public function contentLength(): ?int
    {
        $len = $this->header('content-length');
        return ($len !== null && ctype_digit($len)) ? (int) $len : null;
    }

    /**
     * Read the request body, refusing anything larger than $maxBytes.
     * Returns null when the limit is exceeded.
     */
    public function body(int $maxBytes): ?string
    {
        if ($this->body !== null) {
            return strlen($this->body) > $maxBytes ? null : $this->body;
        }
        $declared = $this->contentLength();
        if ($declared !== null && $declared > $maxBytes) {
            return null;
        }
        $in = fopen('php://input', 'rb');
        if ($in === false) {
            return '';
        }
        $data = stream_get_contents($in, $maxBytes + 1);
        fclose($in);
        if ($data === false) {
            return '';
        }
        if (strlen($data) > $maxBytes) {
            return null;
        }
        $this->body = $data;
        return $data;
    }

    /** @param list<string> $trustedProxies */
    public function ip(array $trustedProxies = []): string
    {
        return Ip::client($this->server, $trustedProxies);
    }

    /** @param list<string> $trustedProxies */
    public function isHttps(array $trustedProxies = []): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if ((string) ($this->server['SERVER_PORT'] ?? '') === '443') {
            return true;
        }
        if (strtolower((string) ($this->server['REQUEST_SCHEME'] ?? '')) === 'https') {
            return true;
        }
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        if ($trustedProxies !== [] && Ip::matchesAny($remote, $trustedProxies)) {
            $proto = strtolower((string) ($this->header('x-forwarded-proto') ?? ''));
            if ($proto === 'https') {
                return true;
            }
            $cfVisitor = (string) ($this->header('cf-visitor') ?? '');
            if (str_contains($cfVisitor, '"https"')) {
                return true;
            }
        }
        return false;
    }

    /** Host header without port, lower-case. */
    public function host(): string
    {
        $host = strtolower((string) ($this->header('host') ?? ($this->server['SERVER_NAME'] ?? '')));
        if (str_starts_with($host, '[')) { // IPv6 literal
            $end = strpos($host, ']');
            return $end === false ? $host : substr($host, 0, $end + 1);
        }
        return preg_replace('/:\d+$/', '', $host) ?? $host;
    }

    public function hostWithPort(): string
    {
        return strtolower((string) ($this->header('host') ?? ($this->server['SERVER_NAME'] ?? 'localhost')));
    }

    /** True for requests made directly on the loopback interface to a loopback host (local development / tests). */
    public function isLocalDevelopment(): bool
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        $host = $this->host();
        return Ip::isLoopback($remote) && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** Public base path of the "public" directory, e.g. "" or "/mcp-gateway/public". */
    public function basePath(int $depth = 0): string
    {
        $script = str_replace('\\', '/', (string) ($this->server['SCRIPT_NAME'] ?? '/index.php'));
        $dir = dirname($script);
        for ($i = 0; $i < $depth; $i++) {
            $dir = dirname($dir);
        }
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        return $dir === '.' ? '' : $dir;
    }
}
