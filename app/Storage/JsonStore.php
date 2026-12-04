<?php

declare(strict_types=1);

namespace App\Storage;

use App\Helpers\Fs;

/**
 * JSON file backend. One file per collection, guarded by flock() on a sidecar .lock file.
 * Writes go to a temporary file that is renamed over the original (atomic on POSIX).
 */
final class JsonStore implements StoreInterface
{
    public function __construct(private string $dir)
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
    }

    public function driver(): string
    {
        return 'json';
    }

    public function all(string $collection): array
    {
        $file = $this->file($collection);
        $lock = $this->lock($collection, LOCK_SH);
        try {
            return $this->read($file);
        } finally {
            $this->unlock($lock);
        }
    }

    public function get(string $collection, string $id): ?array
    {
        return $this->all($collection)[$id] ?? null;
    }

    public function put(string $collection, string $id, array $record): void
    {
        $this->update($collection, static function (array $items) use ($id, $record): array {
            $items[$id] = $record;
            return $items;
        });
    }

    public function delete(string $collection, string $id): bool
    {
        $found = false;
        $this->update($collection, static function (array $items) use ($id, &$found): array {
            if (array_key_exists($id, $items)) {
                $found = true;
                unset($items[$id]);
            }
            return $items;
        });
        return $found;
    }

    public function update(string $collection, callable $mutator): void
    {
        $file = $this->file($collection);
        $lock = $this->lock($collection, LOCK_EX);
        try {
            $items = $this->read($file);
            $new = $mutator($items);
            Fs::atomicWrite($file, json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 0600);
        } finally {
            $this->unlock($lock);
        }
    }

    private function file(string $collection): string
    {
        if (!preg_match('/^[a-z0-9_]+$/', $collection)) {
            throw new \InvalidArgumentException('Invalid collection name');
        }
        return $this->dir . '/' . $collection . '.json';
    }

    /** @return array<string,array<string,mixed>> */
    private function read(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $raw = file_get_contents($file);
        if ($raw === false || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Corrupted data file: ' . basename($file));
        }
        return $data;
    }

    /** @return resource */
    private function lock(string $collection, int $mode)
    {
        $handle = fopen($this->dir . '/' . $collection . '.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open lock file for ' . $collection);
        }
        if (!flock($handle, $mode)) {
            fclose($handle);
            throw new \RuntimeException('Cannot lock ' . $collection);
        }
        return $handle;
    }

    /** @param resource $handle */
    private function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
