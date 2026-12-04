<?php

declare(strict_types=1);

namespace App\Filesystem;

use App\Authorization\AccessContext;
use App\Authorization\Permission;
use App\MCP\Tool;
use App\MCP\ToolRegistry;
use App\MCP\ToolResult;

/**
 * Registers the filesystem tools (list_roots + the 14 file tools).
 */
final class FilesystemTools
{
    private const ROOT = ['type' => 'string', 'description' => 'Root directory name or id (see list_roots)', 'minLength' => 1, 'maxLength' => 100];
    private const PATH = ['type' => 'string', 'description' => 'Path relative to the root, using "/" separators. "" or "/" is the root itself. ".." is not allowed.', 'maxLength' => 4096];

    public static function register(ToolRegistry $registry): void
    {
        $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
        $destructive = ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false];

        $needs = static fn (string $perm): \Closure => static fn (AccessContext $c): bool => $c->hasAny($perm);
        $svc = static fn (AccessContext $c): FilesystemService => new FilesystemService($c);

        $registry->add(new Tool(
            'list_roots', 'List root directories',
            'List the root directories this token can access and the permissions it has on each. Call this first: every other file tool needs a root name.',
            self::schema([]),
            $ro,
            static fn (AccessContext $c): bool => $c->accessibleRoots() !== [],
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->listRoots()),
        ));

        $registry->add(new Tool(
            'list_files', 'List files',
            'List the entries of a directory inside a root. Optionally recursive (bounded depth).',
            self::schema([
                'root' => self::ROOT,
                'path' => self::PATH + ['default' => ''],
                'recursive' => ['type' => 'boolean', 'default' => false],
                'max_depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10, 'default' => 3],
                'include_hidden' => ['type' => 'boolean', 'default' => true],
            ], ['root']),
            $ro, $needs(Permission::READ),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->listFiles(
                $a['root'], $a['path'] ?? '', (bool) ($a['recursive'] ?? false), (int) ($a['max_depth'] ?? 3), (bool) ($a['include_hidden'] ?? true)
            )),
        ));

        $registry->add(new Tool(
            'read_file', 'Read file',
            'Read a file. Text files are returned as UTF-8 text, binary files as base64. Large files can be read in chunks with offset/length.',
            self::schema([
                'root' => self::ROOT,
                'path' => self::PATH,
                'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                'length' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Maximum bytes to return (capped by the root read limit)'],
                'encoding' => ['type' => 'string', 'enum' => ['auto', 'text', 'base64'], 'default' => 'auto'],
            ], ['root', 'path']),
            $ro, $needs(Permission::READ),
            static function (array $a, AccessContext $c) use ($svc): ToolResult {
                $r = $svc($c)->readFile($a['root'], $a['path'], (int) ($a['offset'] ?? 0), isset($a['length']) ? (int) $a['length'] : null, $a['encoding'] ?? 'auto');
                $meta = $r;
                unset($meta['content']);
                $header = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                return new ToolResult([
                    ['type' => 'text', 'text' => (string) $header],
                    ['type' => 'text', 'text' => $r['content']],
                ], $r);
            },
        ));

        $registry->add(new Tool(
            'write_file', 'Write file',
            'Create or replace a text or binary file atomically (temporary file + rename). Use expected_sha256 (from get_file_info or a previous write_file) to avoid overwriting concurrent changes.',
            self::schema([
                'root' => self::ROOT,
                'path' => self::PATH,
                'content' => ['type' => 'string', 'description' => 'File content (UTF-8 text, or base64 when encoding="base64")'],
                'encoding' => ['type' => 'string', 'enum' => ['text', 'base64'], 'default' => 'text'],
                'mode' => ['type' => 'string', 'enum' => ['overwrite', 'create', 'append'], 'default' => 'overwrite'],
                'create_dirs' => ['type' => 'boolean', 'default' => false, 'description' => 'Create missing parent directories'],
                'expected_sha256' => ['type' => 'string', 'description' => 'Only write if the current file has this SHA-256 (use "" for "must not exist")', 'maxLength' => 64],
            ], ['root', 'path', 'content']),
            $write, $needs(Permission::WRITE),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->writeFile(
                $a['root'], $a['path'], $a['content'], $a['encoding'] ?? 'text', $a['mode'] ?? 'overwrite', (bool) ($a['create_dirs'] ?? false), $a['expected_sha256'] ?? null
            )),
        ));

        $registry->add(new Tool(
            'upload_file', 'Upload file',
            'Upload a binary file (base64). Subject to the root upload size limit, the extension allowlist and the executable-file policy.',
            self::schema([
                'root' => self::ROOT,
                'path' => array_merge(self::PATH, ['description' => 'Destination file path relative to the root, including the file name']),
                'content_base64' => ['type' => 'string', 'description' => 'File content, base64 encoded'],
                'overwrite' => ['type' => 'boolean', 'default' => false],
                'create_dirs' => ['type' => 'boolean', 'default' => false],
            ], ['root', 'path', 'content_base64']),
            $write, $needs(Permission::UPLOAD),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->uploadFile(
                $a['root'], $a['path'], $a['content_base64'], (bool) ($a['overwrite'] ?? false), (bool) ($a['create_dirs'] ?? false)
            )),
        ));

        $registry->add(new Tool(
            'download_file', 'Download file',
            'Download a file. mode "inline" returns the bytes as an embedded base64 resource; mode "link" returns a single-use HTTPS link valid for 5 minutes.',
            self::schema([
                'root' => self::ROOT,
                'path' => self::PATH,
                'mode' => ['type' => 'string', 'enum' => ['inline', 'link'], 'default' => 'inline'],
            ], ['root', 'path']),
            $ro, $needs(Permission::DOWNLOAD),
            static function (array $a, AccessContext $c) use ($svc): ToolResult {
                $r = $svc($c)->downloadFile($a['root'], $a['path'], $a['mode'] ?? 'inline');
                if ($r['mode'] === 'link') {
                    return ToolResult::data($r, 'Download link (single use, expires ' . $r['expires_at'] . '): ' . $r['url']);
                }
                $meta = $r;
                unset($meta['content_base64']);
                return new ToolResult([
                    ['type' => 'text', 'text' => (string) json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                    ['type' => 'resource', 'resource' => [
                        'uri' => 'file:///' . rawurlencode($r['root']) . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($r['path'], '/')))),
                        'mimeType' => $r['mime_type'],
                        'blob' => $r['content_base64'],
                    ]],
                ], $meta);
            },
        ));

        $registry->add(new Tool(
            'copy_file', 'Copy file or directory',
            'Copy a file or directory (recursively) within a root or to another root. Symbolic links are skipped.',
            self::schema([
                'root' => self::ROOT,
                'source' => self::PATH,
                'destination' => self::PATH,
                'destination_root' => array_merge(self::ROOT, ['description' => 'Destination root (defaults to root)']),
                'overwrite' => ['type' => 'boolean', 'default' => false],
                'create_dirs' => ['type' => 'boolean', 'default' => false, 'description' => 'Create missing destination parent directories'],
            ], ['root', 'source', 'destination']),
            $write, $needs(Permission::WRITE),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->copy(
                $a['root'], $a['source'], $a['destination'], $a['destination_root'] ?? null, (bool) ($a['overwrite'] ?? false), (bool) ($a['create_dirs'] ?? false)
            )),
        ));

        $registry->add(new Tool(
            'move_file', 'Move or rename',
            'Move or rename a file or directory. Requires write permission on the source and destination roots.',
            self::schema([
                'root' => self::ROOT,
                'source' => self::PATH,
                'destination' => self::PATH,
                'destination_root' => array_merge(self::ROOT, ['description' => 'Destination root (defaults to root)']),
                'overwrite' => ['type' => 'boolean', 'default' => false],
                'create_dirs' => ['type' => 'boolean', 'default' => false, 'description' => 'Create missing destination parent directories'],
            ], ['root', 'source', 'destination']),
            $destructive, $needs(Permission::WRITE),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->move(
                $a['root'], $a['source'], $a['destination'], $a['destination_root'] ?? null, (bool) ($a['overwrite'] ?? false), (bool) ($a['create_dirs'] ?? false)
            )),
        ));

        $registry->add(new Tool(
            'delete_file', 'Delete file',
            'Delete a single file or symbolic link (never its target). Directories need delete_directory.',
            self::schema(['root' => self::ROOT, 'path' => self::PATH], ['root', 'path']),
            $destructive, $needs(Permission::DELETE),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->deleteFile($a['root'], $a['path'])),
        ));

        $registry->add(new Tool(
            'search_files', 'Search files',
            'Find files by name (glob such as "*.php") and/or by text content. Bounded by result and scan limits.',
            self::schema([
                'root' => self::ROOT,
                'path' => self::PATH + ['default' => ''],
                'name_pattern' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Glob pattern, e.g. "*.log" or "config*"'],
                'contains' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'Text that file content must contain'],
                'case_sensitive' => ['type' => 'boolean', 'default' => false],
                'max_results' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 100],
            ], ['root']),
            $ro, $needs(Permission::READ),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->search(
                $a['root'], $a['path'] ?? '', $a['name_pattern'] ?? null, $a['contains'] ?? null, (bool) ($a['case_sensitive'] ?? false), (int) ($a['max_results'] ?? 100)
            )),
        ));

        $registry->add(new Tool(
            'create_directory', 'Create directory',
            'Create a directory (and missing parents when recursive=true).',
            self::schema(['root' => self::ROOT, 'path' => self::PATH, 'recursive' => ['type' => 'boolean', 'default' => true]], ['root', 'path']),
            ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            $needs(Permission::WRITE),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->createDirectory($a['root'], $a['path'], (bool) ($a['recursive'] ?? true))),
        ));

        $registry->add(new Tool(
            'delete_directory', 'Delete directory',
            'Delete a directory. Must be empty unless recursive=true. Roots, directories containing roots and the home directory are protected.',
            self::schema(['root' => self::ROOT, 'path' => self::PATH, 'recursive' => ['type' => 'boolean', 'default' => false]], ['root', 'path']),
            $destructive, $needs(Permission::DELETE),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->deleteDirectory($a['root'], $a['path'], (bool) ($a['recursive'] ?? false))),
        ));

        $registry->add(new Tool(
            'get_file_info', 'Get file info',
            'Size, type, timestamps, MIME type, SHA-256 and access flags of a file or directory.',
            self::schema(['root' => self::ROOT, 'path' => self::PATH], ['root', 'path']),
            $ro, $needs(Permission::READ),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->info($a['root'], $a['path'])),
        ));

        $registry->add(new Tool(
            'get_disk_usage', 'Get disk usage',
            'Total size, file and directory count of a directory (bounded scan) plus filesystem free space when the host exposes it.',
            self::schema(['root' => self::ROOT, 'path' => self::PATH + ['default' => '']], ['root']),
            $ro, $needs(Permission::READ),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->diskUsage($a['root'], $a['path'] ?? '')),
        ));

        $registry->add(new Tool(
            'get_file_permissions', 'Get file permissions',
            'Unix permission bits (octal and symbolic), owner and group of a path, and this token\'s permissions on its root.',
            self::schema(['root' => self::ROOT, 'path' => self::PATH + ['default' => '']], ['root']),
            $ro, $needs(Permission::READ),
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data($svc($c)->permissions($a['root'], $a['path'] ?? '')),
        ));
    }

    /**
     * @param array<string,array<string,mixed>> $properties
     * @param list<string> $required
     * @return array<string,mixed>
     */
    public static function schema(array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => (object) []];
        if ($properties !== []) {
            $schema['properties'] = $properties;
        }
        if ($required !== []) {
            $schema['required'] = $required;
        }
        $schema['additionalProperties'] = false;
        return $schema;
    }
}
