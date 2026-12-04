<?php

declare(strict_types=1);

namespace App\Installer;

use App\Terminal\Capability;

/**
 * Environment checks shared by the installer and the admin "System" page.
 * Each check: [label, status ok|warn|fail, value, fix hint].
 */
final class Requirements
{
    /** @return list<array{label:string,status:string,value:string,fix:string}> */
    public static function php(): array
    {
        $ok = PHP_VERSION_ID >= 80200;
        return [[
            'label' => 'PHP version >= 8.2',
            'status' => $ok ? 'ok' : 'fail',
            'value' => PHP_VERSION,
            'fix' => $ok ? '' : 'cPanel > MultiPHP Manager (or "Select PHP Version"): choose PHP 8.2 or newer for this domain.',
        ]];
    }

    /** @return list<array{label:string,status:string,value:string,fix:string}> */
    public static function extensions(): array
    {
        $fixExt = 'cPanel > Select PHP Version > Extensions: tick "%s". On EasyApache hosts ask your provider to enable it.';
        $rows = [];
        foreach ([
            'json' => ['fail', 'JSON-RPC encoding'],
            'mbstring' => ['fail', 'UTF-8 text handling'],
            'fileinfo' => ['warn', 'MIME detection for uploads (falls back to extension checks)'],
            'openssl' => ['warn', 'not strictly required; random_bytes() is used for secrets'],
            'pdo_sqlite' => ['warn', 'SQLite storage (recommended). Without it JSON files with locking are used.'],
            'curl' => ['warn', 'only for the "Test MCP endpoint" button'],
            'filter' => ['fail', 'input validation (filter_var)'],
            'session' => ['fail', 'admin panel sessions'],
            'hash' => ['fail', 'token hashing'],
        ] as $ext => [$severity, $why]) {
            $loaded = extension_loaded($ext);
            $rows[] = [
                'label' => 'Extension: ' . $ext,
                'status' => $loaded ? 'ok' : $severity,
                'value' => ($loaded ? 'loaded' : 'missing') . ' - ' . $why,
                'fix' => $loaded ? '' : sprintf($fixExt, $ext),
            ];
        }
        return $rows;
    }

    /** @return list<array{label:string,status:string,value:string,fix:string}> */
    public static function functions(): array
    {
        $rows = [];
        foreach (['random_bytes', 'hash_equals', 'password_hash', 'realpath', 'flock', 'rename', 'tempnam', 'json_encode', 'filter_var'] as $fn) {
            $ok = Capability::functionUsable($fn);
            $rows[] = ['label' => 'Function: ' . $fn . '()', 'status' => $ok ? 'ok' : 'fail', 'value' => $ok ? 'available' : 'disabled', 'fix' => $ok ? '' : 'Ask your host to remove ' . $fn . ' from disable_functions.'];
        }
        $missing = Capability::missing();
        $rows[] = [
            'label' => 'Terminal functions (' . implode(', ', Capability::REQUIRED) . ')',
            'status' => $missing === [] ? 'ok' : 'warn',
            'value' => $missing === [] ? 'available - the Terminal can be enabled' : 'disabled: ' . implode(', ', $missing) . ' - the Terminal will stay off, file tools still work',
            'fix' => $missing === [] ? '' : 'Optional. Your host blocks process execution; the gateway works without it.',
        ];
        $disabled = Capability::disabledFunctions();
        $rows[] = ['label' => 'disable_functions', 'status' => 'ok', 'value' => $disabled === [] ? '(none)' : implode(', ', $disabled), 'fix' => ''];
        return $rows;
    }

    /** @return list<array{label:string,status:string,value:string,fix:string}> */
    public static function ini(): array
    {
        $rows = [];
        $bytes = static function (string $v): int {
            $v = trim($v);
            if ($v === '' || $v === '-1') {
                return PHP_INT_MAX;
            }
            $n = (int) $v;
            return match (strtolower(substr($v, -1))) {
                'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n,
            };
        };
        foreach ([
            'memory_limit' => [128 * 1048576, 'cPanel > Select PHP Version > Options (or MultiPHP INI Editor): memory_limit = 256M'],
            'post_max_size' => [16 * 1048576, 'MultiPHP INI Editor: post_max_size = 32M (must be larger than your biggest upload, base64 adds 33%)'],
            'upload_max_filesize' => [8 * 1048576, 'MultiPHP INI Editor: upload_max_filesize = 16M'],
        ] as $key => [$min, $fix]) {
            $v = (string) ini_get($key);
            $ok = $bytes($v) >= $min;
            $rows[] = ['label' => $key, 'status' => $ok ? 'ok' : 'warn', 'value' => $v, 'fix' => $ok ? '' : $fix];
        }
        $met = (int) ini_get('max_execution_time');
        $rows[] = ['label' => 'max_execution_time', 'status' => ($met === 0 || $met >= 30) ? 'ok' : 'warn', 'value' => (string) $met,
            'fix' => ($met === 0 || $met >= 30) ? '' : 'MultiPHP INI Editor: max_execution_time = 60'];
        $ob = (string) ini_get('open_basedir');
        $rows[] = ['label' => 'open_basedir', 'status' => 'ok', 'value' => $ob === '' ? 'not set' : 'set (roots must be inside it)', 'fix' => ''];
        return $rows;
    }

    /** @return list<array{label:string,status:string,value:string,fix:string}> */
    public static function permissions(string $appRoot, string $storage): array
    {
        $rows = [];
        foreach ([
            $storage => 'Storage directory',
            $storage . '/data' => 'storage/data',
            $storage . '/logs' => 'storage/logs',
            $storage . '/cache' => 'storage/cache',
            $appRoot . '/config' => 'config (installer writes config/local.php)',
        ] as $dir => $label) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $ok = is_dir($dir) && is_writable($dir);
            $rows[] = ['label' => $label, 'status' => $ok ? 'ok' : 'fail', 'value' => $ok ? 'writable' : 'not writable',
                'fix' => $ok ? '' : 'cPanel File Manager: right-click the folder > Change Permissions > 755 (owner: read, write, execute).'];
        }
        return $rows;
    }

    /** @param list<array{status:string}> $rows */
    public static function hasFailures(array $rows): bool
    {
        foreach ($rows as $r) {
            if ($r['status'] === 'fail') {
                return true;
            }
        }
        return false;
    }
}
