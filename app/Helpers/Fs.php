<?php

declare(strict_types=1);

namespace App\Helpers;

final class Fs
{
    /**
     * Atomic write: write to a temporary file in the same directory, fsync, then rename over the target.
     * The target is never observed half-written. Existing permissions are preserved unless $mode is given.
     */
    public static function atomicWrite(string $target, string $content, ?int $mode = null): void
    {
        $dir = dirname($target);
        if (!is_dir($dir)) {
            throw new \RuntimeException('Directory does not exist');
        }
        $tmp = $dir . '/.' . basename($target) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($tmp, 'xb'); // x = fail if exists, never follows a pre-planted file
        if ($handle === false) {
            throw new \RuntimeException('Cannot create temporary file (check directory permissions)');
        }
        try {
            $len = strlen($content);
            $written = 0;
            while ($written < $len) {
                $n = fwrite($handle, substr($content, $written, 1 << 20));
                if ($n === false || $n === 0) {
                    throw new \RuntimeException('Write failed (disk quota?)');
                }
                $written += $n;
            }
            fflush($handle);
            if (function_exists('fsync')) {
                @fsync($handle);
            }
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($tmp);
            throw $e;
        }
        fclose($handle);

        if ($mode === null && is_file($target)) {
            $mode = fileperms($target) & 0777;
        }
        @chmod($tmp, $mode ?? 0644);

        if (!@rename($tmp, $target)) {
            // Windows cannot rename over an existing file that is open elsewhere; retry once after unlink.
            if (DIRECTORY_SEPARATOR === '\\' && is_file($target) && @unlink($target) && @rename($tmp, $target)) {
                return;
            }
            @unlink($tmp);
            throw new \RuntimeException('Cannot replace file');
        }
    }

    public static function humanBytes(int|float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return ($i === 0 ? (string) (int) $bytes : number_format((float) $bytes, 1)) . ' ' . $units[$i];
    }

    /** Recursively compute size and file count, bounded by $maxFiles. @return array{bytes:int,files:int,dirs:int,truncated:bool} */
    public static function dirUsage(string $dir, int $maxFiles = 200000): array
    {
        $bytes = 0;
        $files = 0;
        $dirs = 0;
        $truncated = false;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($it as $item) {
                /** @var \SplFileInfo $item */
                if ($item->isLink()) {
                    continue;
                }
                if ($item->isDir()) {
                    $dirs++;
                } else {
                    $files++;
                    $bytes += (int) @$item->getSize();
                }
                if ($files + $dirs >= $maxFiles) {
                    $truncated = true;
                    break;
                }
            }
        } catch (\Throwable) {
            $truncated = true;
        }
        return ['bytes' => $bytes, 'files' => $files, 'dirs' => $dirs, 'truncated' => $truncated];
    }

    /** Remove a directory tree that belongs to the application (storage cleanup, tests). Does not follow symlinks. */
    public static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_link($path) || (DIRECTORY_SEPARATOR === '\\' && self::isJunction($path))) {
                @unlink($path) || @rmdir($path);
            } elseif (is_dir($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Windows directory junctions are not reported by is_link() (and is_dir() returns false for them),
     * so detect them by comparing the resolved path with the lexical path.
     */
    public static function isJunction(string $path): bool
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }
        $real = @realpath($path);
        $parent = @realpath(dirname($path));
        if ($real === false || $parent === false) {
            return false;
        }
        $lexical = rtrim($parent, '\\') . '\\' . basename(str_replace('/', '\\', $path));
        return strcasecmp(rtrim($real, '\\'), $lexical) !== 0;
    }

    /** Symbolic link (any OS) or junction (Windows). */
    public static function isLink(string $path): bool
    {
        return is_link($path) || self::isJunction($path);
    }
}
