<?php

declare(strict_types=1);

namespace App\Filesystem;

use App\Authorization\AccessContext;
use App\Authorization\Permission;
use App\Helpers\Fs;

/**
 * File operations behind the MCP filesystem tools. Every public method:
 *  - resolves the root and checks the token's effective permission on it,
 *  - resolves the path through PathGuard (never touches anything outside the root),
 *  - returns plain arrays containing only root-relative paths (absolute server paths are never disclosed).
 */
final class FilesystemService
{
    public function __construct(private AccessContext $ctx)
    {
    }

    private function guard(): PathGuard
    {
        return new PathGuard(
            $this->ctx->roots()->protectedPaths(),
            (array) $this->ctx->setting('denied_names', [])
        );
    }

    /** @return array{0:array<string,mixed>,1:ResolvedPath} */
    private function open(string $rootRef, string $path, string $permission, bool $mustExist = true): array
    {
        $root = $this->ctx->requireRoot($rootRef, $permission);
        return [$root, $this->guard()->resolve($root, $path, $mustExist)];
    }

    // ------------------------------------------------------------------ roots

    /** @return array<string,mixed> */
    public function listRoots(): array
    {
        $out = [];
        foreach ($this->ctx->accessibleRoots() as $root) {
            $out[] = [
                'id' => $root['id'],
                'name' => $root['name'],
                'permissions' => $root['effective'],
                'max_read_bytes' => $this->ctx->limit($root, 'max_read_bytes', 'max_read_bytes'),
                'max_upload_bytes' => $this->ctx->limit($root, 'max_upload_bytes', 'max_upload_bytes'),
            ];
        }
        return ['roots' => $out];
    }

    // ------------------------------------------------------------------ list

    /** @return array<string,mixed> */
    public function listFiles(string $rootRef, string $path, bool $recursive, int $maxDepth, bool $includeHidden): array
    {
        [, $target] = $this->open($rootRef, $path, Permission::READ);
        if (!is_dir($target->absolute)) {
            throw new \InvalidArgumentException('Not a directory: ' . $target->display());
        }
        $limit = max(1, (int) $this->ctx->setting('max_list_entries', 1000));
        $maxDepth = $recursive ? max(1, min(10, $maxDepth)) : 1;
        $entries = [];
        $truncated = false;
        $this->walk($target->absolute, $target->relative, 1, $maxDepth, $includeHidden, $limit, $entries, $truncated);
        return [
            'root' => $rootRef,
            'path' => $target->display(),
            'entries' => $entries,
            'count' => count($entries),
            'truncated' => $truncated,
        ];
    }

    /** @param list<array<string,mixed>> $entries */
    private function walk(string $abs, string $rel, int $depth, int $maxDepth, bool $hidden, int $limit, array &$entries, bool &$truncated): void
    {
        $names = @scandir($abs);
        if ($names === false) {
            return;
        }
        $denied = array_map('strtolower', (array) $this->ctx->setting('denied_names', []));
        $protected = $this->ctx->roots()->protectedPaths();
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (!$hidden && str_starts_with($name, '.')) {
                continue;
            }
            if (in_array(strtolower($name), $denied, true)) {
                continue;
            }
            $childAbs = $abs . '/' . $name;
            $canon = RootManager::canonical($childAbs);
            foreach ($protected as $p) {
                if (strcasecmp($canon, $p) === 0) {
                    continue 2;
                }
            }
            if (count($entries) >= $limit) {
                $truncated = true;
                return;
            }
            $childRel = $rel === '' ? $name : $rel . '/' . $name;
            $entries[] = $this->describe($childAbs, $childRel, false);
            $isLink = Fs::isLink($childAbs);
            if ($depth < $maxDepth && !$isLink && is_dir($childAbs)) {
                $this->walk($childAbs, $childRel, $depth + 1, $maxDepth, $hidden, $limit, $entries, $truncated);
                if ($truncated) {
                    return;
                }
            }
        }
    }

    /** @return array<string,mixed> */
    private function describe(string $abs, string $rel, bool $extended): array
    {
        $isLink = Fs::isLink($abs);
        $stat = @lstat($abs) ?: [];
        $type = $isLink ? 'symlink' : (is_dir($abs) ? 'directory' : (is_file($abs) ? 'file' : 'other'));
        $info = [
            'name' => basename($abs),
            'path' => $rel,
            'type' => $type,
            'size' => $type === 'file' ? (int) @filesize($abs) : null,
            'modified' => isset($stat['mtime']) ? gmdate('Y-m-d\TH:i:s\Z', (int) $stat['mtime']) : null,
            'permissions' => isset($stat['mode']) ? substr(sprintf('%o', $stat['mode']), -4) : null,
        ];
        if ($extended) {
            $info['created_or_changed'] = isset($stat['ctime']) ? gmdate('Y-m-d\TH:i:s\Z', (int) $stat['ctime']) : null;
            $info['accessed'] = isset($stat['atime']) ? gmdate('Y-m-d\TH:i:s\Z', (int) $stat['atime']) : null;
            $info['readable'] = is_readable($abs);
            $info['writable'] = is_writable($abs);
            if ($type === 'file') {
                $info['mime_type'] = self::mime($abs);
                $info['extension'] = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
                if ((int) $info['size'] <= 64 * 1024 * 1024) {
                    $info['sha256'] = @hash_file('sha256', $abs) ?: null;
                }
            }
            if ($isLink) {
                $info['link_points_inside_root'] = true; // PathGuard already refused anything else
            }
        }
        return $info;
    }

    // ------------------------------------------------------------------ read

    /** @return array<string,mixed> */
    public function readFile(string $rootRef, string $path, int $offset, ?int $length, string $encoding): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::READ);
        if (!is_file($target->absolute)) {
            throw new \InvalidArgumentException('Not a regular file: ' . $target->display());
        }
        $size = (int) filesize($target->absolute);
        $max = $this->ctx->limit($root, 'max_read_bytes', 'max_read_bytes');
        $offset = max(0, $offset);
        $want = $length === null ? $size - $offset : max(0, $length);
        $truncated = false;
        if ($want > $max) {
            $want = $max;
            $truncated = true;
        }
        $handle = @fopen($target->absolute, 'rb');
        if ($handle === false) {
            throw new AccessDenied('File is not readable by the PHP user');
        }
        try {
            flock($handle, LOCK_SH);
            if ($offset > 0) {
                fseek($handle, $offset);
            }
            $data = $want > 0 ? (string) stream_get_contents($handle, $want) : '';
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        $isBinary = str_contains($data, "\0") || (function_exists('mb_check_encoding') ? !mb_check_encoding($data, 'UTF-8') : preg_match('//u', $data) !== 1);
        if ($encoding === 'auto') {
            $encoding = $isBinary ? 'base64' : 'text';
        }
        if ($encoding === 'text' && $isBinary) {
            throw new \InvalidArgumentException('File is binary; use encoding "base64"');
        }
        return [
            'root' => $root['name'],
            'path' => $target->display(),
            'size' => $size,
            'offset' => $offset,
            'bytes_returned' => strlen($data),
            'truncated' => $truncated || ($offset + strlen($data) < $size),
            'encoding' => $encoding,
            'mime_type' => self::mime($target->absolute),
            'content' => $encoding === 'base64' ? base64_encode($data) : $data,
        ];
    }

    // ------------------------------------------------------------------ write

    /** @return array<string,mixed> */
    public function writeFile(string $rootRef, string $path, string $content, string $encoding, string $mode, bool $createDirs, ?string $expectedSha256): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::WRITE, false);
        $bytes = $this->decode($content, $encoding);
        $max = (int) $this->ctx->setting('max_write_bytes', 5242880);
        if (strlen($bytes) > $max) {
            throw new \InvalidArgumentException('Content exceeds the write limit of ' . Fs::humanBytes($max));
        }
        $this->checkExecutable($root, $target->relative, $bytes, 'write');
        if ($target->exists && is_dir($target->absolute)) {
            throw new \InvalidArgumentException('Target is a directory: ' . $target->display());
        }
        if ($target->isLink) {
            throw new AccessDenied('Refusing to write through a symbolic link');
        }
        if ($mode === 'create' && $target->exists) {
            throw new \InvalidArgumentException('File already exists (mode "create")');
        }
        if ($expectedSha256 !== null) {
            $current = $target->exists ? (string) hash_file('sha256', $target->absolute) : '';
            if (!hash_equals(strtolower($expectedSha256), $current)) {
                throw new \InvalidArgumentException('File changed since it was read (sha256 mismatch); read it again before writing');
            }
        }
        $this->ensureParent($root, $target, $createDirs);

        if ($mode === 'append' && $target->exists) {
            $existing = (string) file_get_contents($target->absolute);
            if (strlen($existing) + strlen($bytes) > $max) {
                throw new \InvalidArgumentException('Resulting file exceeds the write limit of ' . Fs::humanBytes($max));
            }
            $bytes = $existing . $bytes;
        }
        Fs::atomicWrite($target->absolute, $bytes, $target->exists ? null : 0644);
        $this->recheck($root, $target);
        return [
            'root' => $root['name'],
            'path' => $target->display(),
            'bytes_written' => strlen($bytes),
            'created' => !$target->exists,
            'sha256' => hash('sha256', $bytes),
        ];
    }

    /** @return array<string,mixed> */
    public function uploadFile(string $rootRef, string $path, string $base64, bool $overwrite, bool $createDirs): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::UPLOAD, false);
        $limit = $this->ctx->limit($root, 'max_upload_bytes', 'max_upload_bytes');
        // Cheap size check before decoding: base64 is ~4/3 of the payload.
        if ((int) floor(strlen($base64) * 3 / 4) > $limit + 3) {
            throw new \InvalidArgumentException('Upload exceeds the limit of ' . Fs::humanBytes($limit));
        }
        $bytes = $this->decode($base64, 'base64');
        if (strlen($bytes) > $limit) {
            throw new \InvalidArgumentException('Upload exceeds the limit of ' . Fs::humanBytes($limit));
        }
        $name = basename($target->relative);
        if ($name === '' || $target->isRoot()) {
            throw new \InvalidArgumentException('Destination must include a file name');
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $allowed = array_map('strtolower', (array) $this->ctx->setting('upload_allowed_extensions', []));
        if ($allowed !== [] && !in_array($ext, $allowed, true)) {
            throw new AccessDenied('Extension ".' . $ext . '" is not in the upload allowlist');
        }
        $this->checkExecutable($root, $target->relative, $bytes, 'upload');
        if ($target->exists && is_dir($target->absolute)) {
            throw new \InvalidArgumentException('Target is a directory');
        }
        if ($target->isLink) {
            throw new AccessDenied('Refusing to write through a symbolic link');
        }
        if ($target->exists && !$overwrite) {
            throw new \InvalidArgumentException('File already exists; set overwrite=true to replace it');
        }
        $this->ensureParent($root, $target, $createDirs);
        Fs::atomicWrite($target->absolute, $bytes, $target->exists ? null : 0644);
        $this->recheck($root, $target);
        return [
            'root' => $root['name'],
            'path' => $target->display(),
            'size' => strlen($bytes),
            'mime_type' => self::mimeOfBuffer($bytes),
            'sha256' => hash('sha256', $bytes),
            'replaced' => $target->exists,
        ];
    }

    // ------------------------------------------------------------------ download

    /** @return array<string,mixed> */
    public function downloadFile(string $rootRef, string $path, string $mode): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::DOWNLOAD);
        if (!is_file($target->absolute)) {
            throw new \InvalidArgumentException('Not a regular file: ' . $target->display());
        }
        $size = (int) filesize($target->absolute);
        $max = (int) $this->ctx->setting('max_download_bytes', 10485760);
        if ($size > $max) {
            throw new \InvalidArgumentException('File is larger than the download limit of ' . Fs::humanBytes($max));
        }
        $mime = self::mime($target->absolute);
        $base = [
            'root' => $root['name'],
            'path' => $target->display(),
            'name' => basename($target->absolute),
            'size' => $size,
            'mime_type' => $mime,
            'sha256' => (string) hash_file('sha256', $target->absolute),
        ];
        if ($mode === 'link') {
            if ($this->ctx->baseUrl === '') {
                throw new \RuntimeException('Download links are unavailable: base URL unknown');
            }
            $link = (new DownloadLinks(\App\Core\App::store()))->create($root['id'], $target->relative, $this->ctx->tokenId(), $base['sha256']);
            return $base + [
                'mode' => 'link',
                'url' => $this->ctx->baseUrl . '/download.php?id=' . $link['id'],
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $link['expires_at']),
                'single_use' => true,
            ];
        }
        return $base + ['mode' => 'inline', 'content_base64' => base64_encode((string) file_get_contents($target->absolute))];
    }

    // ------------------------------------------------------------------ copy / move

    /** @return array<string,mixed> */
    public function copy(string $rootRef, string $source, string $destination, ?string $destRootRef, bool $overwrite, bool $createDirs = false): array
    {
        [$srcRoot, $src] = $this->open($rootRef, $source, Permission::READ);
        [$dstRoot, $dst] = $this->open($destRootRef ?: $rootRef, $destination, Permission::WRITE, false);
        if ($dst->isRoot()) {
            throw new \InvalidArgumentException('Destination must not be the root itself');
        }
        if ($src->isLink) {
            throw new AccessDenied('Copying symbolic links is not supported');
        }
        $this->checkExecutable($dstRoot, $dst->relative, null, 'copy');
        if ($dst->exists && !$overwrite) {
            throw new \InvalidArgumentException('Destination exists; set overwrite=true to replace it');
        }
        if (is_dir($src->absolute) && $this->isInside($dst->absolute, $src->absolute)) {
            throw new \InvalidArgumentException('Cannot copy a directory into itself');
        }
        $this->ensureParent($dstRoot, $dst, $createDirs);
        $limit = (int) $this->ctx->setting('max_files_per_request', 50) * 100;
        $count = 0;
        if (is_dir($src->absolute)) {
            $this->copyTree($src->absolute, $dst->absolute, $dstRoot, $dst->relative, $count, $limit);
        } else {
            $this->copyOne($src->absolute, $dst->absolute);
            $count = 1;
        }
        $this->recheck($dstRoot, $dst);
        return ['source' => $src->display(), 'destination' => $dst->display(), 'destination_root' => $dstRoot['name'], 'files_copied' => $count];
    }

    private function copyOne(string $from, string $to): void
    {
        $tmp = dirname($to) . '/.' . basename($to) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (!@copy($from, $tmp)) {
            throw new \RuntimeException('Copy failed (permissions or disk quota)');
        }
        @chmod($tmp, fileperms($from) & 0777);
        if (!@rename($tmp, $to)) {
            if (!(DIRECTORY_SEPARATOR === '\\' && @unlink($to) && @rename($tmp, $to))) {
                @unlink($tmp);
                throw new \RuntimeException('Copy failed while replacing destination');
            }
        }
    }

    /** @param array<string,mixed> $dstRoot */
    private function copyTree(string $from, string $to, array $dstRoot, string $dstRel, int &$count, int $limit): void
    {
        if (!is_dir($to) && !@mkdir($to, 0755)) {
            throw new \RuntimeException('Cannot create directory ' . $dstRel);
        }
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $s = $from . '/' . $name;
            $d = $to . '/' . $name;
            if (Fs::isLink($s)) {
                continue; // never follow or replicate symlinks
            }
            if (++$count > $limit) {
                throw new \RuntimeException('Too many files to copy in one request (limit ' . $limit . ')');
            }
            if (is_dir($s)) {
                $this->copyTree($s, $d, $dstRoot, $dstRel . '/' . $name, $count, $limit);
            } else {
                $this->checkExecutable($dstRoot, $dstRel . '/' . $name, null, 'copy');
                $this->copyOne($s, $d);
            }
        }
    }

    /** @return array<string,mixed> */
    public function move(string $rootRef, string $source, string $destination, ?string $destRootRef, bool $overwrite, bool $createDirs = false): array
    {
        [$srcRoot, $src] = $this->open($rootRef, $source, Permission::WRITE);
        [$dstRoot, $dst] = $this->open($destRootRef ?: $rootRef, $destination, Permission::WRITE, false);
        if ($src->isRoot() || $dst->isRoot()) {
            throw new AccessDenied('A root directory itself cannot be moved or replaced');
        }
        $this->assertNotRootContainer($src->absolute);
        $this->checkExecutable($dstRoot, $dst->relative, null, 'move');
        if ($dst->exists && !$overwrite) {
            throw new \InvalidArgumentException('Destination exists; set overwrite=true to replace it');
        }
        if ($dst->exists && is_dir($dst->absolute)) {
            throw new \InvalidArgumentException('Destination is an existing directory');
        }
        if (is_dir($src->absolute) && !$src->isLink && $this->isInside($dst->absolute, $src->absolute)) {
            throw new \InvalidArgumentException('Cannot move a directory into itself');
        }
        $this->ensureParent($dstRoot, $dst, $createDirs);
        $from = $src->isLink ? $src->rootPath . '/' . $src->relative : $src->absolute;
        if (!@rename($from, $dst->absolute)) {
            if (DIRECTORY_SEPARATOR === '\\' && is_file($dst->absolute) && $overwrite && @unlink($dst->absolute) && @rename($from, $dst->absolute)) {
                // replaced
            } else {
                throw new \RuntimeException('Move failed (permissions, or source and destination are on different filesystems)');
            }
        }
        return ['source' => $src->display(), 'destination' => $dst->display(), 'destination_root' => $dstRoot['name'], 'moved' => true];
    }

    // ------------------------------------------------------------------ delete

    /** @return array<string,mixed> */
    public function deleteFile(string $rootRef, string $path): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::DELETE);
        if ($target->isRoot()) {
            throw new AccessDenied('A root directory cannot be deleted');
        }
        $lexical = $target->rootPath . '/' . $target->relative;
        if ($target->isLink) {
            if (!@unlink($lexical) && !@rmdir($lexical)) {
                throw new \RuntimeException('Could not delete the link');
            }
            return ['root' => $root['name'], 'path' => $target->display(), 'deleted' => 'symlink'];
        }
        if (is_dir($target->absolute)) {
            throw new \InvalidArgumentException('Path is a directory; use delete_directory');
        }
        if (!@unlink($target->absolute)) {
            throw new \RuntimeException('Could not delete the file (permissions?)');
        }
        return ['root' => $root['name'], 'path' => $target->display(), 'deleted' => 'file'];
    }

    /** @return array<string,mixed> */
    public function deleteDirectory(string $rootRef, string $path, bool $recursive): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::DELETE);
        if ($target->isRoot()) {
            throw new AccessDenied('A root directory cannot be deleted');
        }
        if ($target->isLink || !is_dir($target->absolute)) {
            throw new \InvalidArgumentException('Not a directory: ' . $target->display());
        }
        $this->assertNotRootContainer($target->absolute);
        $home = getenv('HOME') ?: (function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
        if ($home !== '' && ($rh = realpath($home)) !== false && strcasecmp(RootManager::canonical($rh), $target->absolute) === 0) {
            throw new AccessDenied('The home directory can never be deleted');
        }
        $entries = array_diff(scandir($target->absolute) ?: [], ['.', '..']);
        if ($entries !== [] && !$recursive) {
            throw new \InvalidArgumentException('Directory is not empty; set recursive=true to delete its contents');
        }
        $count = 0;
        $limit = 20000;
        if ($recursive) {
            $this->removeTree($target->absolute, $count, $limit);
        } elseif (!@rmdir($target->absolute)) {
            throw new \RuntimeException('Could not delete the directory');
        }
        return ['root' => $root['name'], 'path' => $target->display(), 'deleted' => 'directory', 'items_removed' => $count];
    }

    private function removeTree(string $dir, int &$count, int $limit): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (++$count > $limit) {
                throw new \RuntimeException('Too many items to delete in one request (limit ' . $limit . '); delete subdirectories first');
            }
            $p = $dir . '/' . $name;
            if (Fs::isLink($p) || Fs::isJunction($p)) {
                @unlink($p) || @rmdir($p); // remove the link, never its target
            } elseif (is_dir($p)) {
                $this->removeTree($p, $count, $limit);
            } elseif (!@unlink($p)) {
                throw new \RuntimeException('Could not delete ' . $name);
            }
        }
        if (!@rmdir($dir)) {
            throw new \RuntimeException('Could not delete directory');
        }
    }

    /** @return array<string,mixed> */
    public function createDirectory(string $rootRef, string $path, bool $recursive): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::WRITE, false);
        if ($target->exists) {
            if (is_dir($target->absolute)) {
                return ['root' => $root['name'], 'path' => $target->display(), 'created' => false, 'message' => 'Directory already exists'];
            }
            throw new \InvalidArgumentException('A file with this name already exists');
        }
        if (!is_dir(dirname($target->absolute)) && !$recursive) {
            throw new \InvalidArgumentException('Parent directory does not exist; set recursive=true');
        }
        if (!@mkdir($target->absolute, 0755, $recursive)) {
            if (!self::dirAppeared($target->absolute)) {
                throw new \RuntimeException('Could not create the directory (permissions?)');
            }
            $this->recheck($root, $target);
            return ['root' => $root['name'], 'path' => $target->display(), 'created' => false, 'message' => 'Directory already exists'];
        }
        $this->recheck($root, $target);
        return ['root' => $root['name'], 'path' => $target->display(), 'created' => true];
    }

    /**
     * After a failed mkdir: true when the directory exists anyway (created by a concurrent request).
     * A recursive mkdir can fail half-way when another process creates one of the parents, so retry once.
     */
    private static function dirAppeared(string $dir): bool
    {
        clearstatcache(true, $dir);
        if (is_dir($dir)) {
            return true;
        }
        @mkdir($dir, 0755, true);
        clearstatcache(true, $dir);
        return is_dir($dir);
    }

    // ------------------------------------------------------------------ search

    /** @return array<string,mixed> */
    public function search(string $rootRef, string $path, ?string $namePattern, ?string $contains, bool $caseSensitive, int $maxResults): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::READ);
        if (!is_dir($target->absolute)) {
            throw new \InvalidArgumentException('Not a directory: ' . $target->display());
        }
        if (($namePattern === null || $namePattern === '') && ($contains === null || $contains === '')) {
            throw new \InvalidArgumentException('Provide name_pattern and/or contains');
        }
        $maxResults = max(1, min($maxResults, (int) $this->ctx->setting('max_search_results', 200)));
        $maxScanned = (int) $this->ctx->setting('max_search_files_scanned', 20000);
        $maxContentBytes = min(2 * 1024 * 1024, $this->ctx->limit($root, 'max_read_bytes', 'max_read_bytes'));
        $denied = array_map('strtolower', (array) $this->ctx->setting('denied_names', []));
        $protected = $this->ctx->roots()->protectedPaths();
        $flags = 0; // case-insensitive matching is done by lower-casing both sides (FNM_CASEFOLD is not portable)

        $results = [];
        $scanned = 0;
        $truncated = false;
        $stack = [[$target->absolute, $target->relative]];
        while ($stack) {
            [$dir, $rel] = array_pop($stack);
            foreach (@scandir($dir) ?: [] as $name) {
                if ($name === '.' || $name === '..' || in_array(strtolower($name), $denied, true)) {
                    continue;
                }
                $abs = $dir . '/' . $name;
                $childRel = $rel === '' ? $name : $rel . '/' . $name;
                foreach ($protected as $p) {
                    if (strcasecmp(RootManager::canonical($abs), $p) === 0) {
                        continue 2;
                    }
                }
                if (Fs::isLink($abs)) {
                    continue;
                }
                if (++$scanned > $maxScanned) {
                    $truncated = true;
                    break 2;
                }
                $isDir = is_dir($abs);
                if ($isDir) {
                    $stack[] = [$abs, $childRel];
                }
                $nameOk = $namePattern === null || $namePattern === ''
                    || fnmatch($caseSensitive ? $namePattern : strtolower($namePattern), $caseSensitive ? $name : strtolower($name), $flags);
                if (!$nameOk) {
                    continue;
                }
                if ($contains !== null && $contains !== '') {
                    if ($isDir || (int) @filesize($abs) > $maxContentBytes) {
                        continue;
                    }
                    $data = @file_get_contents($abs);
                    if ($data === false || str_contains($data, "\0")) {
                        continue;
                    }
                    $pos = $caseSensitive ? strpos($data, $contains) : stripos($data, $contains);
                    if ($pos === false) {
                        continue;
                    }
                    $lineNo = substr_count($data, "\n", 0, $pos) + 1;
                    $lineStart = strrpos(substr($data, 0, $pos), "\n");
                    $lineStart = $lineStart === false ? 0 : $lineStart + 1;
                    $lineEnd = strpos($data, "\n", $pos);
                    $line = substr($data, $lineStart, ($lineEnd === false ? strlen($data) : $lineEnd) - $lineStart);
                    $results[] = ['path' => $childRel, 'type' => 'file', 'line' => $lineNo, 'match' => mb_strcut(trim($line), 0, 200, 'UTF-8')];
                } else {
                    $results[] = ['path' => $childRel, 'type' => $isDir ? 'directory' : 'file'];
                }
                if (count($results) >= $maxResults) {
                    $truncated = true;
                    break 2;
                }
            }
        }
        return ['root' => $root['name'], 'path' => $target->display(), 'results' => $results, 'count' => count($results), 'files_scanned' => $scanned, 'truncated' => $truncated];
    }

    // ------------------------------------------------------------------ info

    /** @return array<string,mixed> */
    public function info(string $rootRef, string $path): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::READ);
        return ['root' => $root['name']] + $this->describe($target->absolute, $target->display(), true);
    }

    /** @return array<string,mixed> */
    public function permissions(string $rootRef, string $path): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::READ);
        $mode = (int) @fileperms($target->absolute);
        $owner = @fileowner($target->absolute);
        $group = @filegroup($target->absolute);
        $ownerName = null;
        $groupName = null;
        if (function_exists('posix_getpwuid') && $owner !== false) {
            $ownerName = (posix_getpwuid($owner) ?: [])['name'] ?? null;
        }
        if (function_exists('posix_getgrgid') && $group !== false) {
            $groupName = (posix_getgrgid($group) ?: [])['name'] ?? null;
        }
        return [
            'root' => $root['name'],
            'path' => $target->display(),
            'octal' => substr(sprintf('%o', $mode), -4),
            'symbolic' => self::symbolic($mode),
            'owner' => $ownerName ?? ($owner === false ? null : (string) $owner),
            'group' => $groupName ?? ($group === false ? null : (string) $group),
            'readable' => is_readable($target->absolute),
            'writable' => is_writable($target->absolute),
            'executable' => is_executable($target->absolute),
            'token_permissions' => $this->ctx->permissionsFor($root),
        ];
    }

    /** @return array<string,mixed> */
    public function diskUsage(string $rootRef, string $path): array
    {
        [$root, $target] = $this->open($rootRef, $path, Permission::READ);
        $usage = is_dir($target->absolute) ? Fs::dirUsage($target->absolute) : ['bytes' => (int) filesize($target->absolute), 'files' => 1, 'dirs' => 0, 'truncated' => false];
        $free = function_exists('disk_free_space') ? @disk_free_space($target->absolute) : false;
        $total = function_exists('disk_total_space') ? @disk_total_space($target->absolute) : false;
        return [
            'root' => $root['name'],
            'path' => $target->display(),
            'bytes' => $usage['bytes'],
            'human' => Fs::humanBytes($usage['bytes']),
            'files' => $usage['files'],
            'directories' => $usage['dirs'],
            'truncated' => $usage['truncated'],
            'filesystem_free_bytes' => $free === false ? null : (int) $free,
            'filesystem_total_bytes' => $total === false ? null : (int) $total,
            'note' => 'Filesystem totals describe the shared server disk, not your cPanel quota. Check cPanel > Disk Usage for your quota.',
        ];
    }

    // ------------------------------------------------------------------ helpers

    private function decode(string $content, string $encoding): string
    {
        if ($encoding !== 'base64') {
            return $content;
        }
        $decoded = base64_decode(preg_replace('/\s+/', '', $content) ?? '', true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('Content is not valid base64');
        }
        return $decoded;
    }

    /**
     * Block creation of server-executable files (PHP, CGI, .htaccess, ...) unless the root explicitly allows it.
     * Checks every extension in the name (shell.php.jpg) and sniffs content for PHP/ELF/script payloads.
     *
     * @param array<string,mixed> $root
     */
    private function checkExecutable(array $root, string $relative, ?string $content, string $operation): void
    {
        if (!empty($root['allow_executable_writes'])) {
            return;
        }
        $name = strtolower(basename($relative));
        $exts = array_map('strtolower', (array) $this->ctx->setting('executable_extensions', []));
        $parts = explode('.', $name);
        array_shift($parts);
        foreach ($exts as $ext) {
            if ($ext === '') {
                continue;
            }
            if (in_array($ext, $parts, true) || $name === '.' . $ext || str_ends_with($name, '.' . $ext)) {
                throw new AccessDenied('Creating executable or server-config files (".' . $ext . '") via ' . $operation
                    . ' is disabled for root "' . $root['name'] . '". An administrator can enable "Allow executable files" on this root.');
            }
        }
        if ($content !== null && $content !== '') {
            $head = substr($content, 0, 4096);
            if (preg_match('/<\?(php|=)/i', $head) || str_starts_with($head, "\x7fELF") || str_starts_with($head, '#!')
                || in_array(self::mimeOfBuffer($content), ['text/x-php', 'application/x-php', 'application/x-executable', 'application/x-sharedlib', 'application/x-sh', 'text/x-shellscript'], true)) {
                throw new AccessDenied('Content looks like executable code (PHP/ELF/script); refused for root "' . $root['name'] . '"');
            }
        }
    }

    /** Create the parent directory if requested, then re-validate it is still inside the root. */
    private function ensureParent(array $root, ResolvedPath $target, bool $create): void
    {
        $parent = dirname($target->absolute);
        if (!is_dir($parent)) {
            if (!$create) {
                throw new \InvalidArgumentException('Parent directory does not exist; set create_dirs=true');
            }
            // A concurrent request may create the same directories at the same moment: a failed
            // recursive mkdir is only an error if the directory still does not exist (retry once).
            if (!@mkdir($parent, 0755, true) && !self::dirAppeared($parent)) {
                throw new \RuntimeException('Could not create parent directory');
            }
        }
        $real = realpath($parent);
        if ($real === false || !$this->isInside(RootManager::canonical($real), $target->rootPath)) {
            throw new AccessDenied('Path escapes the root directory');
        }
    }

    /** After a write, verify the result did not end up outside the root (race with a planted symlink). */
    private function recheck(array $root, ResolvedPath $target): void
    {
        clearstatcache(true);
        $real = realpath($target->absolute);
        if ($real !== false && !$this->isInside(RootManager::canonical($real), $target->rootPath)) {
            throw new AccessDenied('Path escaped the root directory during the operation');
        }
    }

    private function isInside(string $path, string $root): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $root = strtolower($root);
        }
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    /** A directory that is (or contains) a configured root cannot be deleted or moved. */
    private function assertNotRootContainer(string $absolute): void
    {
        foreach ($this->ctx->roots()->all() as $r) {
            $rp = realpath((string) $r['path']);
            if ($rp !== false && $this->isInside(RootManager::canonical($rp), $absolute)) {
                throw new AccessDenied('This directory is, or contains, a configured root directory and is protected');
            }
        }
    }

    public static function mime(string $file): string
    {
        if (function_exists('finfo_open')) {
            $f = @finfo_open(FILEINFO_MIME_TYPE);
            if ($f) {
                $m = @finfo_file($f, $file);
                finfo_close($f);
                if (is_string($m) && $m !== '') {
                    return $m;
                }
            }
        }
        return 'application/octet-stream';
    }

    public static function mimeOfBuffer(string $data): string
    {
        if (function_exists('finfo_open')) {
            $f = @finfo_open(FILEINFO_MIME_TYPE);
            if ($f) {
                $m = @finfo_buffer($f, $data);
                finfo_close($f);
                if (is_string($m) && $m !== '') {
                    return $m;
                }
            }
        }
        return 'application/octet-stream';
    }

    private static function symbolic(int $mode): string
    {
        $type = match ($mode & 0xF000) {
            0x4000 => 'd', 0xA000 => 'l', 0x8000 => '-', default => '?',
        };
        $s = $type;
        foreach ([[0x0100, 0x0080, 0x0040], [0x0020, 0x0010, 0x0008], [0x0004, 0x0002, 0x0001]] as [$r, $w, $x]) {
            $s .= ($mode & $r ? 'r' : '-') . ($mode & $w ? 'w' : '-') . ($mode & $x ? 'x' : '-');
        }
        return $s;
    }
}
