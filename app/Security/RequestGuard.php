<?php

declare(strict_types=1);

namespace App\Security;

use App\Core\Request;
use App\Helpers\Ip;

/**
 * Transport-level checks shared by the MCP endpoint and the admin panel:
 * HTTPS enforcement, Host allowlist (DNS rebinding), Origin validation and IP allowlist.
 */
final class RequestGuard
{
    /** @param array<string,mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    /** @return list<string> */
    private function list(string $key): array
    {
        $v = $this->settings[$key] ?? [];
        return is_array($v) ? array_values(array_filter(array_map('strval', $v), static fn ($s) => trim($s) !== '')) : [];
    }

    public function trustedProxies(): array
    {
        return $this->list('trusted_proxies');
    }

    /** @return string|null reason when the request must be refused */
    public function checkHttps(Request $request): ?string
    {
        if (empty($this->settings['force_https'])) {
            return null;
        }
        if ($request->isHttps($this->trustedProxies()) || $request->isLocalDevelopment()) {
            return null;
        }
        return 'HTTPS is required';
    }

    /**
     * DNS rebinding protection: when an allowlist of hosts is configured, the Host header must match.
     */
    public function checkHost(Request $request): ?string
    {
        $allowed = array_map('strtolower', $this->list('allowed_hosts'));
        if ($allowed === [] || $request->isLocalDevelopment()) {
            return null;
        }
        $host = $request->host();
        foreach ($allowed as $rule) {
            $rule = trim($rule);
            if ($rule === $host) {
                return null;
            }
            if (str_starts_with($rule, '*.') && str_ends_with($host, substr($rule, 1))) {
                return null;
            }
        }
        return 'Host not allowed';
    }

    /**
     * Origin validation (MCP spec: servers MUST validate Origin). Requests without an Origin header
     * (native and server-side MCP clients) are allowed. Browser requests must come from the same
     * origin or from an origin in the allowlist.
     */
    public function checkOrigin(Request $request): ?string
    {
        $origin = $request->header('origin');
        if ($origin === null || $origin === '') {
            return null;
        }
        $origin = rtrim(strtolower(trim($origin)), '/');
        if ($origin === 'null') {
            return 'Origin not allowed';
        }
        $scheme = $request->isHttps($this->trustedProxies()) ? 'https' : 'http';
        $self = $scheme . '://' . $request->hostWithPort();
        if ($origin === $self || $origin === preg_replace('/:(443|80)$/', '', $self)) {
            return null;
        }
        foreach ($this->list('allowed_origins') as $allowed) {
            if (rtrim(strtolower(trim($allowed)), '/') === $origin) {
                return null;
            }
        }
        return 'Origin not allowed';
    }

    public function checkIp(Request $request, string $listKey): ?string
    {
        $rules = $this->list($listKey);
        if ($rules === []) {
            return null;
        }
        $ip = $request->ip($this->trustedProxies());
        return Ip::matchesAny($ip, $rules) ? null : 'IP address not allowed';
    }
}
