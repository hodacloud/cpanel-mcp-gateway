<?php

declare(strict_types=1);

namespace App\Helpers;

final class Ip
{
    /** Does $ip match a single address or CIDR range (IPv4 or IPv6)? */
    public static function matches(string $ip, string $rule): bool
    {
        $rule = trim($rule);
        if ($rule === '') {
            return false;
        }
        if (!str_contains($rule, '/')) {
            $a = @inet_pton($ip);
            $b = @inet_pton($rule);
            return $a !== false && $b !== false && $a === $b;
        }
        [$subnet, $bits] = explode('/', $rule, 2);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($subnet);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin) || !ctype_digit($bits)) {
            return false;
        }
        $bits = (int) $bits;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        if (strncmp($ipBin, $netBin, $fullBytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
    }

    /** @param list<string> $rules */
    public static function matchesAny(string $ip, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (self::matches($ip, (string) $rule)) {
                return true;
            }
        }
        return false;
    }

    public static function isValidRule(string $rule): bool
    {
        $rule = trim($rule);
        if (str_contains($rule, '/')) {
            [$subnet, $bits] = explode('/', $rule, 2);
            $bin = @inet_pton($subnet);
            return $bin !== false && ctype_digit($bits) && (int) $bits <= strlen($bin) * 8;
        }
        return @inet_pton($rule) !== false;
    }

    public static function isLoopback(string $ip): bool
    {
        return self::matches($ip, '127.0.0.0/8') || $ip === '::1';
    }

    /**
     * Client IP. X-Forwarded-For / CF-Connecting-IP are only honoured when REMOTE_ADDR is a trusted proxy.
     *
     * @param array<string,mixed> $server
     * @param list<string> $trustedProxies
     */
    public static function client(array $server, array $trustedProxies): string
    {
        $remote = (string) ($server['REMOTE_ADDR'] ?? '0.0.0.0');
        if ($trustedProxies === [] || !self::matchesAny($remote, $trustedProxies)) {
            return $remote;
        }
        $cf = (string) ($server['HTTP_CF_CONNECTING_IP'] ?? '');
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }
        $xff = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            // Walk from the right, skipping our own trusted proxies.
            $parts = array_reverse(array_map('trim', explode(',', $xff)));
            foreach ($parts as $candidate) {
                if (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                    break;
                }
                if (!self::matchesAny($candidate, $trustedProxies)) {
                    return $candidate;
                }
            }
        }
        return $remote;
    }
}
