<?php

declare(strict_types=1);

namespace App\Terminal;

use App\Filesystem\AccessDenied;
use App\Filesystem\PathGuard;
use App\Filesystem\ResolvedPath;

/**
 * Turns a requested command into a safe argv array, or refuses it.
 *
 * Design rules:
 *  - Only commands in the admin's allowlist AND known to this class can run.
 *  - No shell is ever involved: the argv array goes straight to proc_open, so ; | & $ ` > < have
 *    no special meaning. They are still rejected up front to make intent obvious.
 *  - Every option is checked against a per-command allowlist. Options that execute, delete or
 *    follow symlinks (find -exec/-delete, grep -R, ...) are simply not on the list.
 *  - Every path argument is resolved by PathGuard relative to the working directory and must
 *    stay inside the root; it is passed to the process as "./relative/path".
 */
final class CommandPolicy
{
    public const KNOWN = [
        'php -v' => 'Show the PHP CLI version',
        'php -m' => 'List compiled PHP CLI modules',
        'php -l' => 'Syntax-check (lint) a PHP file without running it: php -l path/to/file.php',
        'pwd' => 'Print the working directory (shown relative to the root)',
        'whoami' => 'Print the system user that runs PHP',
        'ls' => 'List directory contents. Options: -l -a -A -h -t -S -r -1 -F -R -d -i',
        'du' => 'Disk usage. Options: -s -h -a -c -k -m --max-depth=N (0-5)',
        'df' => 'Filesystem free space. Options: -h -k -m -T -i',
        'find' => 'Find files. Predicates: -name -iname -type -maxdepth -mindepth -mtime -mmin -size -newer -empty -print',
        'grep' => 'Search text. Options: -r -n -i -l -L -c -w -x -v -F -E -H -h -s -I -m N -A N -B N -C N -e PAT --include= --exclude= --exclude-dir=',
        'cat' => 'Print files. Options: -n',
    ];

    private const META = '/[;&|`$<>\n\r\x00]/';
    private const MAX_ARGS = 40;

    /**
     * @param list<string> $allowed       admin allowlist entries (keys of KNOWN)
     * @param list<string> $deniedNames   names grep must never descend into
     * @param list<string> $protectedPaths canonical paths content must never be read from
     */
    public function __construct(
        private array $allowed,
        private PathGuard $guard,
        private array $root,
        private ResolvedPath $cwd,
        private array $deniedNames,
        private array $protectedPaths,
    ) {
    }

    /**
     * Split a command line into tokens (supports '...' and "..." quoting, no escapes, no expansion).
     *
     * @return list<string>
     */
    public static function tokenize(string $line): array
    {
        if (preg_match(self::META, $line)) {
            throw new AccessDenied('Shell operators (; & | ` $ < > newlines) are not allowed: commands run without a shell');
        }
        $tokens = [];
        $current = '';
        $quote = null;
        $has = false;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $ch = $line[$i];
            if ($quote !== null) {
                if ($ch === $quote) {
                    $quote = null;
                } else {
                    $current .= $ch;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                $has = true;
            } elseif ($ch === ' ' || $ch === "\t") {
                if ($has || $current !== '') {
                    $tokens[] = $current;
                }
                $current = '';
                $has = false;
            } else {
                $current .= $ch;
            }
        }
        if ($quote !== null) {
            throw new AccessDenied('Unterminated quote');
        }
        if ($has || $current !== '') {
            $tokens[] = $current;
        }
        return $tokens;
    }

    /**
     * @param list<string> $tokens command name followed by arguments
     * @return array{key:string,program:string,args:list<string>}
     */
    public function build(array $tokens): array
    {
        if ($tokens === []) {
            throw new AccessDenied('Empty command');
        }
        if (count($tokens) > self::MAX_ARGS) {
            throw new AccessDenied('Too many arguments');
        }
        foreach ($tokens as $t) {
            if (preg_match(self::META, $t) || strlen($t) > 1024) {
                throw new AccessDenied('Argument contains forbidden characters');
            }
        }
        $program = array_shift($tokens);
        if (str_contains($program, '/') || str_contains($program, '\\')) {
            throw new AccessDenied('Use the bare command name (e.g. "ls"), not a path');
        }
        $program = strtolower($program);
        if (in_array($program, ['sudo', 'su', 'doas', 'rm', 'chmod', 'chown', 'kill', 'pkill', 'killall', 'sh', 'bash', 'env', 'nohup', 'xargs'], true)) {
            throw new AccessDenied('"' . $program . '" is never allowed');
        }

        $key = $program;
        if ($program === 'php') {
            $sub = $tokens[0] ?? '';
            $key = 'php ' . $sub;
            array_shift($tokens);
        }
        if (!isset(self::KNOWN[$key])) {
            throw new AccessDenied('Command "' . $key . '" is not supported. Call list_allowed_commands.');
        }
        if (!in_array($key, $this->allowed, true)) {
            throw new AccessDenied('Command "' . $key . '" is not enabled by the administrator');
        }

        $args = match ($key) {
            'php -v', 'php -m', 'pwd', 'whoami' => $this->noArgs($tokens, $key),
            'php -l' => $this->phpLint($tokens),
            'ls' => $this->flagsAndPaths($tokens, ['-l', '-a', '-A', '-h', '-t', '-S', '-r', '-1', '-F', '-R', '-d', '-i'], 'lahtSr1FRdiA', true),
            'du' => $this->du($tokens),
            'df' => $this->flagsAndPaths($tokens, ['-h', '-k', '-m', '-T', '-i'], 'hkmTi', true),
            'find' => $this->find($tokens),
            'grep' => $this->grep($tokens),
            'cat' => $this->cat($tokens),
        };

        if (str_starts_with($key, 'php ')) {
            // php -l returns ['-l', path]; php -v / -m have no arguments of their own.
            $args = array_merge(['-d', 'memory_limit=128M', '-d', 'display_errors=stderr'], $key === 'php -l' ? $args : [substr($key, 4)]);
        }
        return ['key' => $key, 'program' => $program, 'args' => $args];
    }

    /** @param list<string> $tokens @return list<string> */
    private function noArgs(array $tokens, string $key): array
    {
        if ($tokens !== []) {
            throw new AccessDenied('"' . $key . '" takes no arguments');
        }
        return [];
    }

    /** @param list<string> $tokens @return list<string> */
    private function phpLint(array $tokens): array
    {
        if (count($tokens) !== 1 || str_starts_with($tokens[0], '-')) {
            throw new AccessDenied('Usage: php -l path/to/file.php');
        }
        $path = $this->path($tokens[0], true);
        return ['-l', $path];
    }

    /**
     * Generic "flags then paths" parser.
     *
     * @param list<string> $tokens
     * @param list<string> $flags allowed single flags
     * @return list<string>
     */
    private function flagsAndPaths(array $tokens, array $flags, string $combinable, bool $pathsOptional): array
    {
        $out = [];
        $paths = [];
        foreach ($tokens as $t) {
            if (str_starts_with($t, '-') && $t !== '-') {
                if (in_array($t, $flags, true) || (preg_match('/^-[' . preg_quote($combinable, '/') . ']+$/', $t) === 1)) {
                    $out[] = $t;
                    continue;
                }
                throw new AccessDenied('Option "' . $t . '" is not allowed');
            }
            $paths[] = $this->path($t, true);
        }
        if ($paths === [] && !$pathsOptional) {
            throw new AccessDenied('A path is required');
        }
        if (count($paths) > 20) {
            throw new AccessDenied('Too many paths');
        }
        return array_merge($out, ['--'], $paths === [] ? ['.'] : $paths);
    }

    /** @param list<string> $tokens @return list<string> */
    private function du(array $tokens): array
    {
        $rest = [];
        $out = [];
        foreach ($tokens as $t) {
            if (preg_match('/^--max-depth=([0-5])$/', $t)) {
                $out[] = $t;
            } else {
                $rest[] = $t;
            }
        }
        $parsed = $this->flagsAndPaths($rest, ['-s', '-h', '-a', '-c', '-k', '-m'], 'shackm', true);
        return array_merge($out, $parsed);
    }

    /** @param list<string> $tokens @return list<string> */
    private function find(array $tokens): array
    {
        $paths = [];
        while ($tokens !== [] && !str_starts_with($tokens[0], '-')) {
            $paths[] = $this->path(array_shift($tokens), true);
        }
        if ($paths === []) {
            $paths = ['.'];
        }
        $expr = [];
        $withValue = [
            '-name' => '/^.{1,255}$/s', '-iname' => '/^.{1,255}$/s', '-path' => '/^.{1,255}$/s',
            '-type' => '/^[fdl]$/', '-maxdepth' => '/^\d{1,2}$/', '-mindepth' => '/^\d{1,2}$/',
            '-mtime' => '/^[+-]?\d{1,5}$/', '-mmin' => '/^[+-]?\d{1,7}$/', '-size' => '/^[+-]?\d{1,9}[ckMG]?$/',
        ];
        $noValue = ['-empty', '-print', '-not', '!', '-o', '-a'];
        while ($tokens !== []) {
            $t = array_shift($tokens);
            if (isset($withValue[$t])) {
                $v = array_shift($tokens);
                if ($v === null || !preg_match($withValue[$t], $v)) {
                    throw new AccessDenied('Invalid value for ' . $t);
                }
                $expr[] = $t;
                $expr[] = $v;
            } elseif ($t === '-newer') {
                $v = array_shift($tokens);
                if ($v === null) {
                    throw new AccessDenied('-newer needs a file');
                }
                $expr[] = '-newer';
                $expr[] = $this->path($v, true);
            } elseif (in_array($t, $noValue, true)) {
                $expr[] = $t;
            } else {
                throw new AccessDenied('find predicate "' . $t . '" is not allowed (no -exec, -delete, -fprint, -L ...)');
            }
        }
        // -P: never follow symbolic links. Global options must precede the paths.
        return array_merge(['-P'], $paths, $expr);
    }

    /** @param list<string> $tokens @return list<string> */
    private function grep(array $tokens): array
    {
        $flags = [];
        $pattern = null;
        $paths = [];
        $recursive = false;
        $single = 'rnilLcwxvFEHhsI';
        while ($tokens !== []) {
            $t = array_shift($tokens);
            if ($pattern === null && $t === '-e') {
                $pattern = array_shift($tokens);
                if ($pattern === null) {
                    throw new AccessDenied('-e needs a pattern');
                }
                continue;
            }
            if ($pattern === null && preg_match('/^-[' . $single . ']+$/', $t)) {
                $flags[] = $t;
                $recursive = $recursive || str_contains($t, 'r');
                continue;
            }
            if ($pattern === null && in_array($t, ['-m', '-A', '-B', '-C'], true)) {
                $v = array_shift($tokens);
                if ($v === null || !preg_match('/^\d{1,5}$/', $v)) {
                    throw new AccessDenied('Invalid value for ' . $t);
                }
                $flags[] = $t;
                $flags[] = $v;
                continue;
            }
            if ($pattern === null && preg_match('/^--(include|exclude|exclude-dir)=[^\/]{1,100}$/', $t)) {
                $flags[] = $t;
                continue;
            }
            if ($pattern === null && str_starts_with($t, '-')) {
                throw new AccessDenied('grep option "' . $t . '" is not allowed (no -R, -f, --devices, ...)');
            }
            if ($pattern === null) {
                $pattern = $t;
                continue;
            }
            $paths[] = $this->path($t, true);
        }
        if ($pattern === null || $pattern === '') {
            throw new AccessDenied('grep needs a pattern');
        }
        if ($paths === []) {
            if (!$recursive) {
                throw new AccessDenied('grep needs a file, or -r to search the working directory');
            }
            $paths = ['.'];
        }
        if ($recursive) {
            foreach ($paths as $p) {
                $this->assertNoProtectedInside($p);
            }
            foreach ($this->deniedNames as $n) {
                $flags[] = '--exclude-dir=' . $n;
                $flags[] = '--exclude=' . $n;
            }
        }
        return array_merge($flags, ['-e', $pattern, '--'], $paths);
    }

    /** @param list<string> $tokens @return list<string> */
    private function cat(array $tokens): array
    {
        $flags = [];
        $paths = [];
        foreach ($tokens as $t) {
            if ($t === '-n') {
                $flags[] = $t;
            } elseif (str_starts_with($t, '-')) {
                throw new AccessDenied('cat option "' . $t . '" is not allowed');
            } else {
                $paths[] = $this->path($t, true, true);
            }
        }
        if ($paths === [] || count($paths) > 10) {
            throw new AccessDenied('cat needs 1-10 files');
        }
        return array_merge($flags, ['--'], $paths);
    }

    /**
     * Validate a path argument and return it relative to the working directory ("./x/y").
     */
    private function path(string $arg, bool $mustExist, bool $fileOnly = false): string
    {
        if ($arg === '' || str_starts_with($arg, '/') || str_starts_with($arg, '~') || preg_match('#^[A-Za-z]:#', $arg)) {
            throw new AccessDenied('Path arguments must be relative to the working directory');
        }
        if (strpbrk($arg, '*?[') !== false) {
            throw new AccessDenied('Wildcards are not expanded (no shell). Use find -name instead.');
        }
        $rel = trim($this->cwd->relative . '/' . $arg, '/');
        $resolved = $this->guard->resolve($this->root, $rel, $mustExist);
        if ($fileOnly && !is_file($resolved->absolute)) {
            throw new AccessDenied('Not a regular file: ' . $arg);
        }
        $fromCwd = ltrim(substr('/' . $resolved->relative, strlen('/' . $this->cwd->relative)), '/');
        if ($this->cwd->relative === '') {
            $fromCwd = $resolved->relative;
        }
        return $fromCwd === '' ? '.' : './' . $fromCwd;
    }

    private function assertNoProtectedInside(string $relFromCwd): void
    {
        $sub = $relFromCwd === '.' ? '' : (string) preg_replace('#^\./#', '', $relFromCwd);
        $rel = trim($this->cwd->relative . '/' . $sub, '/');
        $abs = rtrim($this->cwd->rootPath . '/' . $rel, '/');
        foreach ($this->protectedPaths as $p) {
            $a = DIRECTORY_SEPARATOR === '\\' ? strtolower($abs) : $abs;
            $pp = DIRECTORY_SEPARATOR === '\\' ? strtolower($p) : $p;
            if (str_starts_with($pp . '/', $a . '/')) {
                throw new AccessDenied('Recursive search here would include the gateway\'s own protected files; choose a narrower directory');
            }
        }
    }
}
