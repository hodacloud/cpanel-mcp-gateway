<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Helpers\Fs;
use App\MCP\Server;

/**
 * Creates a throw-away installation: its own storage directory, local config, roots and tokens,
 * all inside the system temp directory (never inside the project).
 */
final class TestEnv
{
    public string $dir;
    public string $storage;
    public string $local;
    public string $rootA;
    public string $rootB;
    public string $outside;

    /**
     * Scratch directory for test roots. The gateway refuses system directories such as /tmp as roots
     * (by design), so on Linux/macOS the tests work under the home directory unless MCPGW_TEST_TMP is set.
     */
    public static function tempBase(): string
    {
        $base = getenv('MCPGW_TEST_TMP') ?: '';
        if ($base === '') {
            $base = (string) realpath(sys_get_temp_dir());
            $home = getenv('HOME') ?: '';
            if (DIRECTORY_SEPARATOR === '/' && $home !== '' && preg_match('#^/(tmp|var/tmp|private/tmp|private/var|var/folders)(/|$)#', $base)) {
                $base = rtrim($home, '/') . '/.cache/mcpgw-tests';
            }
        }
        if (!is_dir($base)) {
            mkdir($base, 0700, true);
        }
        return rtrim(str_replace('\\', '/', (string) realpath($base)), '/');
    }

    public function __construct(string $driver = 'auto')
    {
        $base = self::tempBase();
        $this->dir = $base . '/mcpgw-test-' . bin2hex(random_bytes(5));
        $this->storage = $this->dir . '/storage';
        $this->local = $this->dir . '/local.php';
        $this->rootA = $this->dir . '/home/user/public_html';
        $this->rootB = $this->dir . '/home/user/projects';
        $this->outside = $this->dir . '/home/other';
        foreach ([$this->storage . '/data', $this->storage . '/logs', $this->storage . '/cache', $this->rootA, $this->rootB, $this->outside] as $d) {
            mkdir($d, 0777, true);
        }
        file_put_contents($this->outside . '/secret.txt', 'TOP-SECRET');
        file_put_contents($this->rootA . '/index.html', '<h1>hello</h1>');
        file_put_contents($this->local, "<?php return " . var_export([
            'installed' => true,
            'app_key' => bin2hex(random_bytes(32)),
            'storage_path' => $this->storage,
            'storage_driver' => $driver,
        ], true) . ";\n");
        file_put_contents($this->storage . '/data/installed.lock', 'test');
        $this->activate();
        App::settings()->update(['force_https' => false]);
    }

    /** Point the application at this environment (process-level env vars, inherited by child servers). */
    public function activate(): void
    {
        putenv('MCPGW_LOCAL_CONFIG=' . $this->local);
        putenv('MCPGW_STORAGE=' . $this->storage);
        App::reset();
    }

    /** @param list<string> $perms */
    public function addRoot(string $name, string $path, array $perms, array $extra = []): array
    {
        $flags = [];
        foreach (['read', 'write', 'upload', 'download', 'delete', 'execute'] as $p) {
            $flags[$p] = in_array($p, $perms, true);
        }
        return App::roots()->create(['name' => $name, 'path' => $path, 'enabled' => true, 'permissions' => $flags] + $extra);
    }

    /** @param array<string,list<string>> $roots rootId => perms @return string raw token */
    public function token(array $roots, bool $terminal = false, ?int $expiresAt = null, int $rate = 0): string
    {
        return App::tokens()->create('test-' . bin2hex(random_bytes(2)), $roots, $terminal, $expiresAt, $rate)['token'];
    }

    /**
     * In-process MCP call.
     *
     * @param array<string,string> $headers
     */
    public function post(?string $token, mixed $body, array $headers = []): Response
    {
        $server = [
            'REQUEST_METHOD' => 'POST',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
            'SCRIPT_NAME' => '/mcp.php',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            if ($key === 'CONTENT_TYPE') {
                $server['CONTENT_TYPE'] = $value;
            } else {
                $server['HTTP_' . $key] = $value;
            }
        }
        $raw = is_string($body) ? $body : json_encode($body);
        return (new Server())->handle(new Request($server, $raw));
    }

    /** @param array<string,mixed> $args @return array<string,mixed> decoded JSON-RPC response */
    public function call(string $token, string $tool, array $args = []): array
    {
        $resp = $this->post($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]], ['MCP-Protocol-Version' => '2025-06-18']);
        $data = $resp->jsonBody();
        if (!is_array($data)) {
            throw new \RuntimeException('Bad response: HTTP ' . $resp->status . ' ' . $resp->body);
        }
        return $data;
    }

    public function destroy(): void
    {
        putenv('MCPGW_LOCAL_CONFIG');
        putenv('MCPGW_STORAGE');
        App::reset();
        Fs::removeTree($this->dir);
    }
}
