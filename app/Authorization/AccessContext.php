<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Filesystem\AccessDenied;
use App\Filesystem\RootManager;

/**
 * Everything a single MCP request is allowed to do: the authenticated token plus the roots
 * it can reach. Effective permission = root permission AND token grant AND root enabled.
 */
final class AccessContext
{
    /**
     * @param array<string,mixed> $token
     * @param array<string,mixed> $settings
     */
    public function __construct(
        public readonly array $token,
        private RootManager $roots,
        public readonly array $settings,
        public readonly string $ip = '',
        public readonly string $baseUrl = '',
    ) {
    }

    public function tokenId(): string
    {
        return (string) ($this->token['id'] ?? '');
    }

    /** @return list<string> effective permissions on a root */
    public function permissionsFor(array $root): array
    {
        if (empty($root['enabled'])) {
            return [];
        }
        $granted = $this->token['roots'][$root['id']] ?? [];
        $out = [];
        foreach (Permission::ALL as $p) {
            if (!empty($root['permissions'][$p]) && in_array($p, (array) $granted, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> roots this token can use, each with "effective" permissions */
    public function accessibleRoots(): array
    {
        $out = [];
        foreach ($this->roots->all() as $root) {
            $eff = $this->permissionsFor($root);
            if ($eff !== []) {
                $root['effective'] = $eff;
                $out[] = $root;
            }
        }
        return $out;
    }

    /**
     * Resolve a root reference (id or name) and require a permission on it.
     *
     * @return array<string,mixed>
     */
    public function requireRoot(string $ref, string $permission): array
    {
        $root = $ref === '' ? null : $this->roots->findByRef($ref);
        // Same message for "does not exist" and "not yours" so tokens cannot enumerate roots.
        if ($root === null || $this->permissionsFor($root) === []) {
            throw new AccessDenied('Unknown root "' . $ref . '". Call list_roots to see the roots available to this token.');
        }
        if (!in_array($permission, $this->permissionsFor($root), true)) {
            throw new AccessDenied('This token does not have "' . $permission . '" permission on root "' . $root['name'] . '"');
        }
        return $root;
    }

    public function hasAny(string $permission): bool
    {
        foreach ($this->accessibleRoots() as $root) {
            if (in_array($permission, $root['effective'], true)) {
                return true;
            }
        }
        return false;
    }

    public function canUseTerminal(): bool
    {
        return !empty($this->token['terminal']);
    }

    public function canSeeSystemInfo(): bool
    {
        return !array_key_exists('system_info', $this->token) || !empty($this->token['system_info']);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    /** Smaller of the global and root limit (0 on the root = use global). */
    public function limit(array $root, string $rootKey, string $globalKey): int
    {
        $global = (int) $this->setting($globalKey, 0);
        $local = (int) ($root[$rootKey] ?? 0);
        if ($local > 0 && ($global <= 0 || $local < $global)) {
            return $local;
        }
        return $global;
    }

    public function roots(): RootManager
    {
        return $this->roots;
    }
}
