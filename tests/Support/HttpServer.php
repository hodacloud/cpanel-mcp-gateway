<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Starts "php -S" on a free port with the test environment, for real HTTP tests.
 */
final class HttpServer
{
    /** @var resource|null */
    private $proc = null;
    public int $port;
    private string $log;

    /** @param array<string,string> $extraEnv */
    public function __construct(?TestEnv $env, string $publicDir = '', array $extraEnv = [], string $logDir = '')
    {
        $this->port = self::freePort();
        $this->log = ($env ? $env->dir : $logDir) . '/server.log';
        $publicDir = $publicDir ?: \MCPGW_ROOT . '/public';
        $cmd = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if ($ini) {
            $cmd[] = '-c';
            $cmd[] = $ini;
        }
        array_push($cmd, '-S', '127.0.0.1:' . $this->port, '-t', $publicDir, \MCPGW_ROOT . '/tests/Support/router.php');
        $envVars = getenv();
        unset($envVars['MCPGW_LOCAL_CONFIG'], $envVars['MCPGW_STORAGE']);
        if ($env) {
            $envVars['MCPGW_LOCAL_CONFIG'] = $env->local;
            $envVars['MCPGW_STORAGE'] = $env->storage;
        }
        $envVars['MCPGW_PUBLIC_DIR'] = $publicDir;
        $envVars = $extraEnv + $envVars;
        $envVars['PHP_CLI_SERVER_WORKERS'] = '8'; // parallel workers (ignored on Windows)
        $this->proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']], $pipes, $publicDir, $envVars, ['bypass_shell' => true]);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $s = @fsockopen('127.0.0.1', $this->port, $e, $es, 0.2);
            if ($s) {
                fclose($s);
                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('php -S did not start: ' . @file_get_contents($this->log));
    }

    public function url(string $path = '/mcp'): string
    {
        return 'http://127.0.0.1:' . $this->port . $path;
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            $status = proc_get_status($this->proc);
            if (DIRECTORY_SEPARATOR === '\\') {
                exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' >NUL 2>&1');
            } else {
                proc_terminate($this->proc, 9);
            }
            proc_close($this->proc);
            $this->proc = null;
        }
    }

    private static function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function request(string $method, string $url, ?string $body, array $headers): array
    {
        $ch = curl_init($url);
        $hdrs = [];
        foreach ($headers as $k => $v) {
            $hdrs[] = $k . ': ' . $v;
        }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $hdrs,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$respHeaders) {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => $out];
    }
}
