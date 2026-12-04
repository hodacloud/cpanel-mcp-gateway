<?php

declare(strict_types=1);

namespace App\Filesystem;

use App\Authorization\Permission;
use App\Core\Config;
use App\Storage\StoreInterface;

/**
 * Root directories: the only places the MCP tools can ever touch.
 *
 * Root record:
 *   id, name, path (canonical realpath), enabled, permissions {read,write,upload,download,delete,execute},
 *   max_upload_bytes, max_read_bytes (0 = global default), allow_executable_writes, created_at
 */
final class RootManager
{
    private const COLLECTION = 'roots';

    /** System locations that can never be (or contain) a root. */
    private const FORBIDDEN = ['/etc', '/bin', '/sbin', '/usr', '/lib', '/lib32', '/lib64', '/boot', '/dev',
        '/proc', '/sys', '/root', '/run', '/var/lib', '/var/log', '/var/cpanel', '/var/spool', '/var/run',
        '/tmp', '/var/tmp', '/opt', '/srv', '/mnt', '/media', '/snap', '/scripts', '/usr/local/cpanel'];

    public function __construct(private StoreInterface $store, private Config $config)
    {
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

    /** Find by id or (case-insensitive) name. @return array<string,mixed>|null */
    public function findByRef(string $ref): ?array
    {
        $ref = trim($ref);
        $all = $this->all();
        if (isset($all[$ref])) {
            return $all[$ref];
        }
        foreach ($all as $root) {
            if (strcasecmp((string) $root['name'], $ref) === 0) {
                return $root;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function create(array $data): array
    {
        $id = bin2hex(random_bytes(6));
        $record = $this->build($id, $data, null);
        $this->store->put(self::COLLECTION, $id, $record);
        return $record;
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    public function update(string $id, array $data): array
    {
        $existing = $this->find($id);
        if ($existing === null) {
            throw new \InvalidArgumentException('Root not found');
        }
        $record = $this->build($id, $data + $existing, $existing);
        $this->store->put(self::COLLECTION, $id, $record);
        return $record;
    }

    public function delete(string $id): bool
    {
        return $this->store->delete(self::COLLECTION, $id);
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    private function build(string $id, array $data, ?array $existing): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || !preg_match('/^[\p{L}\p{N} ._\-]{1,60}$/u', $name)) {
            throw new \InvalidArgumentException('Root name must be 1-60 letters, digits, spaces, dots, dashes or underscores');
        }
        foreach ($this->all() as $other) {
            if ($other['id'] !== $id && strcasecmp((string) $other['name'], $name) === 0) {
                throw new \InvalidArgumentException('Another root already uses this name');
            }
        }
        $path = $this->validatePath((string) ($data['path'] ?? ''));

        $perms = [];
        $given = $data['permissions'] ?? [];
        foreach (Permission::ALL as $p) {
            $perms[$p] = !empty($given[$p]);
        }

        return [
            'id' => $id,
            'name' => $name,
            'path' => $path,
            'enabled' => !empty($data['enabled']),
            'permissions' => $perms,
            'max_upload_bytes' => max(0, (int) ($data['max_upload_bytes'] ?? 0)),
            'max_read_bytes' => max(0, (int) ($data['max_read_bytes'] ?? 0)),
            'allow_executable_writes' => !empty($data['allow_executable_writes']),
            'created_at' => $existing['created_at'] ?? time(),
        ];
    }

    /**
     * Validate a root path and return its canonical form. Throws with a user-facing reason.
     */
    public function validatePath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || str_contains($path, "\0")) {
            throw new \InvalidArgumentException('Path is required');
        }
        $isAbsolute = str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
        if (!$isAbsolute) {
            throw new \InvalidArgumentException('Path must be absolute, e.g. /home/USERNAME/public_html');
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException('Directory does not exist or is not accessible (open_basedir?)');
        }
        $real = self::canonical($real);

        if ($real === '/' || preg_match('#^[A-Za-z]:/?$#', $real)) {
            throw new \InvalidArgumentException('The filesystem root can never be a root directory');
        }
        $segments = array_values(array_filter(explode('/', preg_replace('#^[A-Za-z]:#', '', $real) ?? ''), 'strlen'));
        if (count($segments) < 2) {
            throw new \InvalidArgumentException('Top-level system directories (like /home) cannot be roots; use /home/USERNAME/...');
        }
        if (DIRECTORY_SEPARATOR === '/') {
            foreach (self::FORBIDDEN as $forbidden) {
                if ($real === $forbidden || str_starts_with($real, $forbidden . '/')) {
                    throw new \InvalidArgumentException('System directories cannot be roots');
                }
            }
        }
        foreach ($this->protectedPaths() as $protected) {
            if ($real === $protected || str_starts_with($real . '/', $protected . '/')) {
                throw new \InvalidArgumentException('The gateway\'s own application or storage directory cannot be a root');
            }
        }
        return $real;
    }

    /**
     * Directories no tool may read or write even when they are inside a root:
     * the gateway installation itself and its storage directory.
     *
     * @return list<string>
     */
    public function protectedPaths(): array
    {
        $paths = [];
        foreach ([$this->config->root(), $this->config->storagePath()] as $p) {
            $real = realpath($p);
            if ($real !== false) {
                $paths[] = self::canonical($real);
            }
        }
        return array_values(array_unique($paths));
    }

    /** Normalise separators so prefix checks work identically on Linux and Windows. */
    public static function canonical(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (preg_match('#^[A-Za-z]:/?$#', $path)) {
            return strtoupper($path[0]) . ':/';
        }
        $path = rtrim($path, '/');
        if (preg_match('#^[a-z]:#', $path)) {
            $path = strtoupper($path[0]) . substr($path, 1);
        }
        return $path === '' ? '/' : $path;
    }

    /**
     * Test a root: existence, readability, writability (by creating and removing a probe file).
     *
     * @param array<string,mixed> $root
     * @return array<string,bool|string>
     */
    public function test(array $root): array
    {
        $path = (string) $root['path'];
        $result = ['exists' => is_dir($path), 'readable' => is_readable($path), 'writable' => false, 'message' => 'OK'];
        if (!$result['exists']) {
            $result['message'] = 'Directory no longer exists';
            return $result;
        }
        $probe = $path . '/.mcpgw-probe-' . bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'probe') !== false) {
            $result['writable'] = true;
            @unlink($probe);
        }
        if (!$result['readable']) {
            $result['message'] = 'Directory is not readable by the PHP user';
        } elseif (!$result['writable']) {
            $result['message'] = 'Directory is read-only for the PHP user';
        }
        return $result;
    }
}
