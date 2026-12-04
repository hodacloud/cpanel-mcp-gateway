<?php

declare(strict_types=1);

namespace App\Authentication;

use App\Authorization\Permission;
use App\Storage\StoreInterface;

/**
 * API tokens for the MCP endpoint.
 *
 * - Tokens are 256-bit random values from random_bytes(), shown to the admin exactly once.
 * - Only an HMAC-SHA256 of the token (keyed with the installation's app key) is stored.
 * - Verification compares hashes with hash_equals() (constant time).
 *
 * Token record:
 *   id, name, hash, prefix, created_at, expires_at|null, revoked_at|null,
 *   last_used_at|null, last_ip|null, use_count,
 *   rate_limit (requests/minute, 0 = global default),
 *   roots: {rootId: [permissions]}, terminal: bool, system_info: bool
 */
final class TokenManager
{
    public const PREFIX = 'mcpgw_';
    private const COLLECTION = 'tokens';

    public function __construct(private StoreInterface $store, private string $appKey)
    {
    }

    /**
     * @param array<string,list<string>> $roots
     * @return array{token:string,record:array<string,mixed>}
     */
    public function create(string $name, array $roots, bool $terminal = false, ?int $expiresAt = null, int $rateLimit = 0, bool $systemInfo = true): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new \InvalidArgumentException('Token name must be 1-80 characters');
        }
        if ($expiresAt !== null && $expiresAt <= time()) {
            throw new \InvalidArgumentException('Expiration must be in the future');
        }
        $raw = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = bin2hex(random_bytes(8));
        $record = [
            'id' => $id,
            'name' => $name,
            'hash' => $this->hash($raw),
            'prefix' => substr($raw, 0, strlen(self::PREFIX) + 4),
            'created_at' => time(),
            'expires_at' => $expiresAt,
            'revoked_at' => null,
            'last_used_at' => null,
            'last_ip' => null,
            'use_count' => 0,
            'rate_limit' => max(0, $rateLimit),
            'roots' => $this->normalizeRoots($roots),
            'terminal' => $terminal,
            'system_info' => $systemInfo,
        ];
        $this->store->put(self::COLLECTION, $id, $record);
        return ['token' => $raw, 'record' => $record];
    }

    public function hash(string $raw): string
    {
        return hash_hmac('sha256', $raw, $this->appKey);
    }

    /**
     * Find the token record for a presented raw token.
     * Returns [record, reason] where reason is null on success or one of: invalid, revoked, expired.
     *
     * @return array{0:?array<string,mixed>,1:?string}
     */
    public function verify(string $raw): array
    {
        if (!str_starts_with($raw, self::PREFIX) || strlen($raw) < 20 || strlen($raw) > 200) {
            return [null, 'invalid'];
        }
        $presented = $this->hash($raw);
        $match = null;
        // Compare against every record so timing does not depend on where (or whether) a match is.
        foreach ($this->store->all(self::COLLECTION) as $record) {
            if (hash_equals((string) ($record['hash'] ?? ''), $presented)) {
                $match = $record;
            }
        }
        if ($match === null) {
            return [null, 'invalid'];
        }
        if (!empty($match['revoked_at'])) {
            return [$match, 'revoked'];
        }
        if (!empty($match['expires_at']) && (int) $match['expires_at'] <= time()) {
            return [$match, 'expired'];
        }
        return [$match, null];
    }

    public function touch(string $id, string $ip): void
    {
        $this->store->update(self::COLLECTION, static function (array $items) use ($id, $ip): array {
            if (isset($items[$id])) {
                $items[$id]['last_used_at'] = time();
                $items[$id]['last_ip'] = $ip;
                $items[$id]['use_count'] = (int) ($items[$id]['use_count'] ?? 0) + 1;
            }
            return $items;
        });
    }

    /** @return array<string,array<string,mixed>> */
    public function all(): array
    {
        return $this->store->all(self::COLLECTION);
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        return $this->store->get(self::COLLECTION, $id);
    }

    public function revoke(string $id): bool
    {
        $found = false;
        $this->store->update(self::COLLECTION, static function (array $items) use ($id, &$found): array {
            if (isset($items[$id]) && empty($items[$id]['revoked_at'])) {
                $items[$id]['revoked_at'] = time();
                $found = true;
            }
            return $items;
        });
        return $found;
    }

    public function delete(string $id): bool
    {
        return $this->store->delete(self::COLLECTION, $id);
    }

    /**
     * @param array<string,mixed> $changes name, roots, terminal, system_info, expires_at, rate_limit
     */
    public function updatePermissions(string $id, array $changes): void
    {
        $self = $this;
        $this->store->update(self::COLLECTION, static function (array $items) use ($id, $changes, $self): array {
            if (!isset($items[$id])) {
                throw new \InvalidArgumentException('Token not found');
            }
            if (array_key_exists('roots', $changes)) {
                $items[$id]['roots'] = $self->normalizeRoots((array) $changes['roots']);
            }
            foreach (['terminal', 'system_info'] as $flag) {
                if (array_key_exists($flag, $changes)) {
                    $items[$id][$flag] = (bool) $changes[$flag];
                }
            }
            if (array_key_exists('expires_at', $changes)) {
                $items[$id]['expires_at'] = $changes['expires_at'] === null ? null : (int) $changes['expires_at'];
            }
            if (array_key_exists('rate_limit', $changes)) {
                $items[$id]['rate_limit'] = max(0, (int) $changes['rate_limit']);
            }
            if (array_key_exists('name', $changes) && trim((string) $changes['name']) !== '') {
                $items[$id]['name'] = mb_substr(trim((string) $changes['name']), 0, 80);
            }
            return $items;
        });
    }

    /** Remove a root from every token (called when a root is deleted). */
    public function forgetRoot(string $rootId): void
    {
        $this->store->update(self::COLLECTION, static function (array $items) use ($rootId): array {
            foreach ($items as $id => $record) {
                unset($items[$id]['roots'][$rootId]);
            }
            return $items;
        });
    }

    /** @param array<string,mixed> $roots @return array<string,list<string>> */
    public function normalizeRoots(array $roots): array
    {
        $out = [];
        foreach ($roots as $rootId => $perms) {
            // PHP turns all-digit array keys (a hex id such as "48213907") into integers: accept them as strings.
            $rootId = is_int($rootId) ? (string) $rootId : $rootId;
            if (!is_string($rootId) || !preg_match('/^[a-f0-9]{8,32}$/', $rootId)) {
                continue;
            }
            $perms = Permission::normalize($perms);
            if ($perms !== []) {
                $out[$rootId] = $perms;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $record */
    public static function status(array $record): string
    {
        if (!empty($record['revoked_at'])) {
            return 'revoked';
        }
        if (!empty($record['expires_at']) && (int) $record['expires_at'] <= time()) {
            return 'expired';
        }
        return 'active';
    }
}
