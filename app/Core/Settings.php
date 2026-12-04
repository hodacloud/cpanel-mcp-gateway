<?php

declare(strict_types=1);

namespace App\Core;

use App\Storage\StoreInterface;

/**
 * Runtime settings editable from the admin panel. Stored in the "settings" collection
 * under the id "main" and merged over the shipped defaults.
 */
final class Settings
{
    /** @var array<string,mixed>|null */
    private ?array $cache = null;

    /** @param array<string,mixed> $defaults */
    public function __construct(private StoreInterface $store, private array $defaults)
    {
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        if ($this->cache === null) {
            $saved = $this->store->get('settings', 'main') ?? [];
            $this->cache = array_replace($this->defaults, $saved);
        }
        return $this->cache;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    /** @param array<string,mixed> $changes */
    public function update(array $changes): void
    {
        $unknown = array_diff(array_keys($changes), array_keys($this->defaults));
        if ($unknown) {
            throw new \InvalidArgumentException('Unknown setting(s): ' . implode(', ', $unknown));
        }
        $this->store->update('settings', function (array $items) use ($changes): array {
            $items['main'] = array_replace($items['main'] ?? [], $changes);
            return $items;
        });
        $this->cache = null;
    }

    /** @return array<string,mixed> */
    public function defaults(): array
    {
        return $this->defaults;
    }
}
