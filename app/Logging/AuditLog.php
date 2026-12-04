<?php

declare(strict_types=1);

namespace App\Logging;

/**
 * Append-only audit log in JSON Lines format with size-based rotation:
 * audit.log -> audit.log.1 -> ... -> audit.log.N (oldest is dropped).
 *
 * Secrets never reach the log: keys that look like credentials or file payloads are redacted,
 * long strings are truncated.
 */
final class AuditLog
{
    private const REDACT_KEYS = ['content', 'data', 'password', 'token', 'secret', 'authorization', 'api_key', 'raw'];

    public function __construct(private string $dir, private int $maxBytes = 5242880, private int $keepFiles = 5)
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
        $this->maxBytes = max(65536, $this->maxBytes);
        $this->keepFiles = max(1, min(50, $this->keepFiles));
    }

    /**
     * @param array<string,mixed> $context
     */
    public function record(string $action, string $status, array $context = []): void
    {
        $entry = [
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'action' => $action,
            'status' => $status,
        ] + self::sanitize($context);

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        $file = $this->dir . '/audit.log';
        $handle = @fopen($file, 'ab');
        if ($handle === false) {
            error_log('[mcp-gateway] cannot write audit log');
            return;
        }
        try {
            if (flock($handle, LOCK_EX)) {
                clearstatcache(true, $file);
                if (@filesize($file) >= $this->maxBytes) {
                    $this->rotate();
                    flock($handle, LOCK_UN);
                    fclose($handle);
                    $handle = @fopen($file, 'ab');
                    if ($handle === false || !flock($handle, LOCK_EX)) {
                        return;
                    }
                }
                fwrite($handle, $line);
                fflush($handle);
                flock($handle, LOCK_UN);
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    private function rotate(): void
    {
        $base = $this->dir . '/audit.log';
        @unlink($base . '.' . $this->keepFiles);
        for ($i = $this->keepFiles - 1; $i >= 1; $i--) {
            if (is_file($base . '.' . $i)) {
                @rename($base . '.' . $i, $base . '.' . ($i + 1));
            }
        }
        @rename($base, $base . '.1');
    }

    /**
     * Search newest first.
     *
     * @param array{q?:string,token?:string,ip?:string,action?:string,status?:string} $filters
     * @return list<array<string,mixed>>
     */
    public function search(array $filters = [], int $limit = 200): array
    {
        $results = [];
        $files = [$this->dir . '/audit.log'];
        for ($i = 1; $i <= $this->keepFiles; $i++) {
            $files[] = $this->dir . '/audit.log.' . $i;
        }
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            for ($j = count($lines) - 1; $j >= 0; $j--) {
                $entry = json_decode($lines[$j], true);
                if (!is_array($entry) || !$this->matches($entry, $lines[$j], $filters)) {
                    continue;
                }
                $results[] = $entry;
                if (count($results) >= $limit) {
                    return $results;
                }
            }
        }
        return $results;
    }

    /** @param array<string,mixed> $entry @param array<string,string> $filters */
    private function matches(array $entry, string $raw, array $filters): bool
    {
        foreach (['token' => 'token_id', 'ip' => 'ip', 'action' => 'action', 'status' => 'status'] as $filter => $field) {
            $want = trim((string) ($filters[$filter] ?? ''));
            if ($want !== '' && (string) ($entry[$field] ?? '') !== $want) {
                return false;
            }
        }
        $q = trim((string) ($filters['q'] ?? ''));
        return $q === '' || stripos($raw, $q) !== false;
    }

    /** @return array{files:int,bytes:int} */
    public function stats(): array
    {
        $files = 0;
        $bytes = 0;
        foreach (glob($this->dir . '/audit.log*') ?: [] as $f) {
            $files++;
            $bytes += (int) @filesize($f);
        }
        return ['files' => $files, 'bytes' => $bytes];
    }

    public function clear(): void
    {
        foreach (glob($this->dir . '/audit.log*') ?: [] as $f) {
            @unlink($f);
        }
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    public static function sanitize(array $data, int $depth = 0): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $lk = strtolower((string) $key);
            foreach (self::REDACT_KEYS as $secret) {
                if ($lk === $secret || str_ends_with($lk, '_' . $secret)) {
                    $out[$key] = is_string($value) ? '[redacted ' . strlen($value) . ' bytes]' : '[redacted]';
                    continue 2;
                }
            }
            if (is_array($value)) {
                $out[$key] = $depth >= 3 ? '[nested]' : self::sanitize($value, $depth + 1);
            } elseif (is_string($value)) {
                if (strlen($value) > 300) {
                    $value = (function_exists('mb_strcut') ? mb_strcut($value, 0, 300, 'UTF-8') : substr($value, 0, 300)) . '...';
                }
                $out[$key] = $value;
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
