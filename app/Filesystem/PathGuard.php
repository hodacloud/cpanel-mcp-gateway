<?php

declare(strict_types=1);

namespace App\Filesystem;

use App\Helpers\Fs;

/**
 * Resolves a user supplied (root, relative path) pair to an absolute path that is guaranteed
 * to lie inside the root, or throws AccessDenied.
 *
 * Defence layers:
 *  1. Lexical: NUL/control characters rejected, ".." segments rejected outright, absolute
 *     paths, drive letters, UNC and stream wrappers ("phar://", "php://") rejected.
 *  2. Canonical: realpath() of the target (or of its nearest existing parent for new files)
 *     must equal the root or start with root + "/". This defeats symlink and junction escapes.
 *  3. Policy: the gateway's own directories and denied names (.ssh, .htpasswd, ...) are refused.
 */
final class PathGuard
{
    /**
     * @param list<string> $protectedPaths canonical absolute paths that are always off limits
     * @param list<string> $deniedNames    lower-case file/dir names that are always off limits
     */
    public function __construct(private array $protectedPaths, private array $deniedNames)
    {
        $this->deniedNames = array_map('strtolower', $deniedNames);
    }

    /**
     * @param array<string,mixed> $root
     * @param bool $mustExist  the target must already exist
     */
    public function resolve(array $root, string $relative, bool $mustExist = true): ResolvedPath
    {
        $rootReal = realpath((string) $root['path']);
        if ($rootReal === false || !is_dir($rootReal)) {
            throw new AccessDenied('Root directory is not available');
        }
        $rootReal = RootManager::canonical($rootReal);

        $segments = $this->segments($relative);
        $rel = implode('/', $segments);
        $lexical = $rel === '' ? $rootReal : $rootReal . '/' . $rel;

        foreach ($segments as $seg) {
            if (in_array(strtolower($seg), $this->deniedNames, true)) {
                throw new AccessDenied('Access to "' . $seg . '" is blocked by policy');
            }
        }

        clearstatcache(true, $lexical);
        $exists = file_exists($lexical) || Fs::isLink($lexical);

        if ($exists) {
            $real = realpath($lexical);
            if ($real === false) {
                // Dangling symlink: allow only operations on the link itself, never through it.
                $parent = realpath(dirname($lexical));
                if ($parent === false || !$this->inside(RootManager::canonical($parent), $rootReal)) {
                    throw new AccessDenied('Path escapes the root directory');
                }
                $this->checkProtected(RootManager::canonical($parent) . '/' . basename($lexical));
                return new ResolvedPath($lexical, $rel, $rootReal, true, true);
            }
            $real = RootManager::canonical($real);
            if (!$this->inside($real, $rootReal)) {
                throw new AccessDenied('Path escapes the root directory (symbolic link?)');
            }
            $this->checkProtected($real);
            return new ResolvedPath($real, $rel, $rootReal, true, Fs::isLink($lexical));
        }

        if ($mustExist) {
            throw new NotFound('Path not found: ' . ($rel === '' ? '/' : $rel));
        }

        // New path: the nearest existing ancestor must be inside the root.
        $ancestor = dirname($lexical);
        while (!file_exists($ancestor) && $ancestor !== dirname($ancestor)) {
            $ancestor = dirname($ancestor);
        }
        $ancestorReal = realpath($ancestor);
        if ($ancestorReal === false || !$this->inside(RootManager::canonical($ancestorReal), $rootReal)) {
            throw new AccessDenied('Path escapes the root directory');
        }
        $suffix = substr($lexical, strlen(RootManager::canonical($ancestor)));
        $target = RootManager::canonical($ancestorReal) . $suffix;
        $this->checkProtected($target);
        return new ResolvedPath($target, $rel, $rootReal, false, false);
    }

    /** @return list<string> */
    private function segments(string $relative): array
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $relative)) {
            throw new AccessDenied('Path contains control characters');
        }
        if (strlen($relative) > 4096) {
            throw new AccessDenied('Path is too long');
        }
        $p = str_replace('\\', '/', trim($relative));
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*://#', $p) || preg_match('#^[A-Za-z]:#', $p) || str_starts_with($p, '//')) {
            throw new AccessDenied('Only paths relative to the root are accepted');
        }
        $out = [];
        foreach (explode('/', $p) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                throw new AccessDenied('Parent directory references ("..") are not allowed');
            }
            if (rtrim($seg, '. ') !== $seg && DIRECTORY_SEPARATOR === '\\') {
                // Windows silently strips trailing dots/spaces, which could alias protected names.
                throw new AccessDenied('Invalid path segment');
            }
            $out[] = $seg;
        }
        return $out;
    }

    private function inside(string $path, string $root): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $root = strtolower($root);
        }
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    private function checkProtected(string $path): void
    {
        foreach ($this->protectedPaths as $protected) {
            if ($this->inside($path, $protected)) {
                throw new AccessDenied('This location belongs to the gateway and is protected');
            }
        }
    }
}
