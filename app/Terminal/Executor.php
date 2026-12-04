<?php

declare(strict_types=1);

namespace App\Terminal;

/**
 * Runs one process with proc_open() using an argv array (no shell), a hard timeout and an output cap.
 *
 * stdout/stderr are redirected to temporary files instead of pipes: this avoids pipe-buffer deadlocks
 * and works on hosts (and Windows) where stream_select() on process pipes is unreliable.
 * The process runs as the same system user as PHP (the cPanel account); nothing can elevate it.
 */
final class Executor
{
    public function __construct(private string $tmpDir)
    {
        if (!is_dir($this->tmpDir)) {
            @mkdir($this->tmpDir, 0700, true);
        }
    }

    /**
     * @param list<string> $argv full argv, argv[0] is the absolute binary path
     * @return array{status:string,exit_code:?int,stdout:string,stderr:string,duration_ms:int,truncated:bool}
     */
    public function run(array $argv, string $cwd, int $timeoutSeconds, int $maxOutputBytes): array
    {
        if (!Capability::available()) {
            throw new \RuntimeException('Process execution is disabled on this host (' . implode(', ', Capability::missing()) . ')');
        }
        $id = bin2hex(random_bytes(6));
        $outFile = $this->tmpDir . '/' . $id . '.out';
        $errFile = $this->tmpDir . '/' . $id . '.err';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['file', $errFile, 'w'],
        ];
        $env = [
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
            'HOME' => (string) (getenv('HOME') ?: $cwd),
        ];
        if (DIRECTORY_SEPARATOR === '\\') {
            $env = null; // Windows (development only) needs the inherited environment (SystemRoot etc.)
        }
        $start = microtime(true);
        $proc = @proc_open($argv, $descriptors, $pipes, $cwd, $env, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            @unlink($outFile);
            @unlink($errFile);
            throw new \RuntimeException('Could not start the process');
        }
        fclose($pipes[0]);

        $status = 'completed';
        $exitCode = null;
        $deadline = $start + max(1, $timeoutSeconds);
        while (true) {
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $exitCode = $st['exitcode'] >= 0 ? $st['exitcode'] : null;
                break;
            }
            clearstatcache(true, $outFile);
            clearstatcache(true, $errFile);
            if ((int) @filesize($outFile) + (int) @filesize($errFile) > $maxOutputBytes * 2) {
                $status = 'output_limit';
                proc_terminate($proc, 9);
                break;
            }
            if (microtime(true) >= $deadline) {
                $status = 'timeout';
                proc_terminate($proc, 9);
                break;
            }
            usleep(15000);
        }
        $closeCode = proc_close($proc);
        if ($exitCode === null && $status === 'completed' && $closeCode >= 0) {
            $exitCode = $closeCode;
        }

        $stdout = $this->readCapped($outFile, $maxOutputBytes, $t1);
        $stderr = $this->readCapped($errFile, (int) max(4096, $maxOutputBytes / 4), $t2);
        @unlink($outFile);
        @unlink($errFile);

        return [
            'status' => $status,
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
            'truncated' => $t1 || $t2 || $status === 'output_limit',
        ];
    }

    private function readCapped(string $file, int $max, ?bool &$truncated): string
    {
        $truncated = false;
        $h = @fopen($file, 'rb');
        if ($h === false) {
            return '';
        }
        $data = (string) stream_get_contents($h, $max + 1);
        fclose($h);
        if (strlen($data) > $max) {
            $truncated = true;
            $data = substr($data, 0, $max);
        }
        return $data;
    }

    /** Remove temporary output files left behind by crashed requests. */
    public function gc(): void
    {
        foreach (array_merge(glob($this->tmpDir . '/*.out') ?: [], glob($this->tmpDir . '/*.err') ?: []) as $f) {
            if (@filemtime($f) < time() - 3600) {
                @unlink($f);
            }
        }
    }
}
