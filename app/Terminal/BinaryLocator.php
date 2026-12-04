<?php

declare(strict_types=1);

namespace App\Terminal;

/**
 * Finds the absolute path of an allowed binary. Programs are always started by absolute path
 * from well-known system directories, never from the user's own directories.
 */
final class BinaryLocator
{
    private const DIRS = ['/usr/local/bin', '/usr/bin', '/bin'];

    /** @var array<string,?string> */
    private static array $cache = [];

    public static function find(string $program, string $phpOverride = ''): ?string
    {
        $key = $program . '|' . $phpOverride;
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        return self::$cache[$key] = $program === 'php' ? self::php($phpOverride) : self::search($program);
    }

    public static function reset(): void
    {
        self::$cache = [];
    }

    private static function search(string $program): ?string
    {
        if (!preg_match('/^[a-z0-9_\-]+$/', $program)) {
            return null;
        }
        $dirs = self::DIRS;
        if (DIRECTORY_SEPARATOR === '\\') {
            // Development on Windows: use PATH (e.g. Git for Windows' usr/bin).
            $dirs = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')));
        }
        foreach ($dirs as $dir) {
            foreach (DIRECTORY_SEPARATOR === '\\' ? ['.exe'] : [''] as $suffix) {
                $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $program . $suffix;
                if (@is_file($candidate) && @is_executable($candidate)) {
                    return $candidate;
                }
            }
        }
        return null;
    }

    /**
     * The PHP CLI binary. PHP_BINARY is usually php-fpm / lsphp under a web server, which is not a CLI,
     * so prefer a CLI next to the running PHP (same version), then cPanel EA-PHP / CloudLinux alt-php paths.
     */
    private static function php(string $override): ?string
    {
        $candidates = [];
        if ($override !== '') {
            $candidates[] = $override;
        }
        $mm = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
        if (PHP_SAPI === 'cli') {
            $candidates[] = PHP_BINARY;
        }
        $candidates[] = PHP_BINDIR . '/php';
        $candidates[] = '/opt/cpanel/ea-php' . $mm . '/root/usr/bin/php';
        $candidates[] = '/opt/alt/php' . $mm . '/usr/bin/php';
        $candidates[] = '/usr/local/bin/php';
        $candidates[] = '/usr/bin/php';
        if (DIRECTORY_SEPARATOR === '\\') {
            $candidates[] = PHP_BINDIR . '\\php.exe';
            $candidates[] = dirname(PHP_BINARY) . '\\php.exe';
        }
        foreach ($candidates as $c) {
            if ($c !== '' && @is_file($c) && @is_executable($c) && !preg_match('/(fpm|lsphp|cgi)[^\/\\\\]*$/i', basename($c))) {
                return $c;
            }
        }
        return null;
    }
}
