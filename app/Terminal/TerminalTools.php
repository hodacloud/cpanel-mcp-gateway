<?php

declare(strict_types=1);

namespace App\Terminal;

use App\Authorization\AccessContext;
use App\Authorization\Permission;
use App\Core\App;
use App\Filesystem\AccessDenied;
use App\Filesystem\FilesystemTools;
use App\Filesystem\PathGuard;
use App\Filesystem\RootManager;
use App\MCP\Tool;
use App\MCP\ToolRegistry;
use App\MCP\ToolResult;

/**
 * Terminal tools: execute_command, get_command_status, list_allowed_commands (need the Terminal
 * to be enabled, supported by the host and granted to the token), plus get_php_info and
 * get_process_info (informational, no process execution).
 */
final class TerminalTools
{
    private const JOBS = 'terminal_jobs';
    private const KEEP_JOBS = 50;

    public static function register(ToolRegistry $registry): void
    {
        $terminalVisible = static fn (AccessContext $c): bool => Capability::active($c->settings) && $c->canUseTerminal() && $c->hasAny(Permission::EXECUTE);
        $infoVisible = static fn (AccessContext $c): bool => $c->canSeeSystemInfo();

        $registry->add(new Tool(
            'execute_command', 'Execute allowed command',
            'Run one allowlisted command (no shell: pipes, redirects, ; && and wildcards do not work) in a working directory inside a root '
            . 'that grants "execute". Example: {"root":"site","command":"grep -rn TODO src"}. Call list_allowed_commands first.',
            FilesystemTools::schema([
                'root' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => 'Root name or id with execute permission'],
                'command' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000, 'description' => 'Command line, e.g. "ls -la" or "php -l index.php"'],
                'cwd' => ['type' => 'string', 'maxLength' => 4096, 'default' => '', 'description' => 'Working directory relative to the root'],
                'timeout' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300, 'description' => 'Seconds (capped by the admin maximum)'],
            ], ['root', 'command']),
            ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            $terminalVisible,
            static fn (array $a, AccessContext $c): ToolResult => self::execute($a, $c),
            'terminal',
        ));

        $registry->add(new Tool(
            'get_command_status', 'Get command status',
            'Return the stored result of a previous execute_command call by its job_id. Commands run synchronously on shared hosting, so a job is always finished when execute_command returns.',
            FilesystemTools::schema(['job_id' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 64]], ['job_id']),
            ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            $terminalVisible,
            static function (array $a, AccessContext $c): ToolResult {
                $job = App::store()->get(self::JOBS, (string) $a['job_id']);
                if ($job === null || ($job['token_id'] ?? '') !== $c->tokenId()) {
                    return ToolResult::error('Unknown job_id', 'not_found');
                }
                unset($job['token_id']);
                return ToolResult::data($job);
            },
            'terminal',
        ));

        $registry->add(new Tool(
            'list_allowed_commands', 'List allowed commands',
            'List the commands the administrator allows, whether each binary exists on this host, and usage notes.',
            FilesystemTools::schema([]),
            ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            $terminalVisible,
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data(self::allowedCommands($c->settings)),
            'terminal',
        ));

        $registry->add(new Tool(
            'get_php_info', 'Get PHP info',
            'PHP version, SAPI, loaded extensions, key php.ini limits and disabled functions. Does not run any process.',
            FilesystemTools::schema([]),
            ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            $infoVisible,
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data(self::phpInfo()),
            'system',
        ));

        $registry->add(new Tool(
            'get_process_info', 'Get process info',
            'Information about the PHP worker serving this request (user, memory, limits, load average). Other processes are not visible on shared hosting.',
            FilesystemTools::schema([]),
            ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            $infoVisible,
            static fn (array $a, AccessContext $c): ToolResult => ToolResult::data(self::processInfo($c)),
            'system',
        ));
    }

    /** @param array<string,mixed> $settings @return array<string,mixed> */
    public static function allowedCommands(array $settings): array
    {
        $allowed = (array) ($settings['terminal_allowed_commands'] ?? []);
        $out = [];
        foreach (CommandPolicy::KNOWN as $key => $help) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $program = explode(' ', $key)[0];
            $bin = BinaryLocator::find($program, (string) ($settings['terminal_php_binary'] ?? ''));
            $out[] = ['command' => $key, 'available' => $bin !== null, 'usage' => $help];
        }
        return [
            'terminal_active' => Capability::active($settings),
            'commands' => $out,
            'notes' => [
                'Commands run without a shell: pipes (|), redirects (>), chaining (; &&), variables ($) and wildcards (*) are rejected.',
                'Path arguments are relative to cwd and must stay inside the root.',
                'Timeout: ' . (int) ($settings['terminal_timeout'] ?? 15) . 's default, ' . (int) ($settings['terminal_max_timeout'] ?? 60) . 's maximum. Output is capped at '
                    . (int) ($settings['terminal_max_output'] ?? 262144) . ' bytes.',
            ],
        ];
    }

    /** @param array<string,mixed> $a */
    private static function execute(array $a, AccessContext $c): ToolResult
    {
        $settings = $c->settings;
        if (!Capability::active($settings)) {
            return ToolResult::error('The terminal is disabled', 'terminal_disabled');
        }
        if (!$c->canUseTerminal()) {
            return ToolResult::error('This token is not allowed to use the terminal', 'forbidden');
        }
        $root = $c->requireRoot((string) $a['root'], Permission::EXECUTE);
        $guard = new PathGuard($c->roots()->protectedPaths(), (array) ($settings['denied_names'] ?? []));
        $cwd = $guard->resolve($root, (string) ($a['cwd'] ?? ''), true);
        if (!is_dir($cwd->absolute)) {
            throw new AccessDenied('cwd is not a directory');
        }

        $policy = new CommandPolicy(
            (array) ($settings['terminal_allowed_commands'] ?? []),
            $guard,
            $root,
            $cwd,
            (array) ($settings['denied_names'] ?? []),
            $c->roots()->protectedPaths(),
        );
        $built = $policy->build(CommandPolicy::tokenize((string) $a['command']));
        $binary = BinaryLocator::find($built['program'], (string) ($settings['terminal_php_binary'] ?? ''));
        if ($binary === null) {
            return ToolResult::error('"' . $built['program'] . '" is not installed or not accessible on this host', 'binary_missing');
        }

        $maxTimeout = max(1, (int) ($settings['terminal_max_timeout'] ?? 60));
        $timeout = min($maxTimeout, max(1, (int) ($a['timeout'] ?? $settings['terminal_timeout'] ?? 15)));
        $maxOut = max(1024, (int) ($settings['terminal_max_output'] ?? 262144));

        $executor = new Executor(App::config()->storagePath() . '/cache/terminal');
        $result = $executor->run(array_merge([$binary], $built['args']), $cwd->absolute, $timeout, $maxOut);

        $sanitize = static function (string $text) use ($c, $root): string {
            $map = [];
            foreach ($c->accessibleRoots() as $r) {
                $real = realpath((string) $r['path']);
                if ($real !== false) {
                    $map[RootManager::canonical($real)] = '<' . $r['name'] . '>';
                    $map[$real] = '<' . $r['name'] . '>';
                }
            }
            uksort($map, static fn ($x, $y) => strlen($y) <=> strlen($x));
            return strtr($text, $map);
        };

        $jobId = bin2hex(random_bytes(8));
        $job = [
            'job_id' => $jobId,
            'command' => $built['key'],
            'argv' => array_map($sanitize, array_merge([$built['program']], $built['args'])),
            'root' => $root['name'],
            'cwd' => $cwd->display(),
            'status' => $result['status'],
            'exit_code' => $result['exit_code'],
            'duration_ms' => $result['duration_ms'],
            'truncated' => $result['truncated'],
            'stdout' => $sanitize(self::utf8($result['stdout'])),
            'stderr' => $sanitize(self::utf8($result['stderr'])),
            'finished_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'token_id' => $c->tokenId(),
        ];
        App::store()->update(self::JOBS, static function (array $items) use ($jobId, $job): array {
            $items[$jobId] = $job;
            if (count($items) > self::KEEP_JOBS) {
                $items = array_slice($items, -self::KEEP_JOBS, null, true);
            }
            return $items;
        });
        unset($job['token_id']);

        $summary = sprintf('%s: %s (exit %s, %d ms)%s', $job['command'], $job['status'], $job['exit_code'] ?? 'n/a', $job['duration_ms'], $job['truncated'] ? ' [output truncated]' : '');
        $res = ToolResult::data($job, $summary);
        if ($result['status'] === 'timeout') {
            $res->isError = true;
        }
        return $res;
    }

    private static function utf8(string $s): string
    {
        if (function_exists('mb_convert_encoding') && !mb_check_encoding($s, 'UTF-8')) {
            return mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        return $s;
    }

    /** @return array<string,mixed> */
    public static function phpInfo(): array
    {
        $ini = [];
        foreach (['memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size', 'max_input_time', 'open_basedir', 'file_uploads', 'allow_url_fopen', 'date.timezone', 'opcache.enable'] as $k) {
            $v = ini_get($k);
            $ini[$k] = $k === 'open_basedir' ? ($v ? 'set' : 'not set') : ($v === false ? null : $v);
        }
        $exts = get_loaded_extensions();
        sort($exts);
        return [
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'os' => PHP_OS_FAMILY,
            'extensions' => $exts,
            'ini' => $ini,
            'disabled_functions' => Capability::disabledFunctions(),
            'process_functions' => Capability::report(),
            'zend_version' => zend_version(),
        ];
    }

    /** @return array<string,mixed> */
    public static function processInfo(AccessContext $c): array
    {
        $user = function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? ((posix_getpwuid(posix_geteuid()) ?: [])['name'] ?? null) : null;
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        return [
            'pid' => getmypid(),
            'user' => $user ?? get_current_user(),
            'sapi' => PHP_SAPI,
            'memory_usage_bytes' => memory_get_usage(true),
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'load_average' => $load === false ? null : array_map(static fn ($x) => round((float) $x, 2), $load),
            'terminal_active' => Capability::active($c->settings),
            'terminal_missing_functions' => Capability::missing(),
            'server_software' => isset($_SERVER['SERVER_SOFTWARE']) ? preg_replace('#/[\d.]+.*$#', '', (string) $_SERVER['SERVER_SOFTWARE']) : null,
        ];
    }
}
