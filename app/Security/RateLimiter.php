<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Fixed-window rate limiter backed by small files in storage/cache/ratelimit.
 * Each bucket file is updated under flock(), so concurrent PHP workers count correctly.
 */
final class RateLimiter
{
    public function __construct(private string $dir)
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
    }

    /**
     * Count one hit. Returns [allowed, remaining, retryAfterSeconds].
     *
     * @return array{0:bool,1:int,2:int}
     */
    public function hit(string $key, int $limit, int $windowSeconds = 60): array
    {
        if ($limit <= 0) {
            return [true, PHP_INT_MAX, 0];
        }
        $now = time();
        $window = intdiv($now, $windowSeconds);
        $file = $this->dir . '/' . hash('sha256', $key) . '.rl';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            // Fail open on storage problems, but leave a trace for the admin.
            error_log('[mcp-gateway] rate limiter storage not writable');
            return [true, $limit, 0];
        }
        try {
            flock($handle, LOCK_EX);
            $raw = stream_get_contents($handle) ?: '';
            [$storedWindow, $count] = array_map('intval', explode(':', $raw . ':0:0'));
            if ($storedWindow !== $window) {
                $count = 0;
            }
            $count++;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $window . ':' . $count);
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        $retry = ($window + 1) * $windowSeconds - $now;
        return [$count <= $limit, max(0, $limit - $count), $count <= $limit ? 0 : max(1, $retry)];
    }

    /** Current count without incrementing. */
    public function peek(string $key, int $windowSeconds = 60): int
    {
        $file = $this->dir . '/' . hash('sha256', $key) . '.rl';
        if (!is_file($file)) {
            return 0;
        }
        [$storedWindow, $count] = array_map('intval', explode(':', ((string) @file_get_contents($file)) . ':0:0'));
        return $storedWindow === intdiv(time(), $windowSeconds) ? $count : 0;
    }

    /** Delete bucket files older than a day. */
    public function gc(): void
    {
        foreach (glob($this->dir . '/*.rl') ?: [] as $f) {
            if (@filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
    }
}
