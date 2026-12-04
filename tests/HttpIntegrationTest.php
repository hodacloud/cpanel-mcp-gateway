<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use Tests\Support\HttpServer;
use Tests\Support\TestEnv;

/**
 * End-to-end over real HTTP (php -S + public/ entry points + router emulating .htaccess).
 */
final class HttpIntegrationTest extends TestCase
{
    private TestEnv $env;
    private ?HttpServer $server = null;
    private string $token;
    private array $root;

    public function setUp(): void
    {
        if (!function_exists('curl_init')) {
            $this->skip('curl extension required for HTTP tests');
        }
        $this->env = new TestEnv();
        $this->root = $this->env->addRoot('site', $this->env->rootA, ['read', 'write', 'download']);
        $this->token = $this->env->token([$this->root['id'] => ['read', 'write', 'download']]);
        $this->server = new HttpServer($this->env);
    }

    public function tearDown(): void
    {
        $this->server?->stop();
        if (isset($this->env)) {
            $this->env->destroy();
        }
    }

    private function post(array|string $body, array $headers = []): array
    {
        return HttpServer::request('POST', $this->server->url(), is_string($body) ? $body : json_encode($body), $headers + [
            'Authorization' => 'Bearer ' . $this->token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]);
    }

    public function testFullHandshakeOverHttp(): void
    {
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'it', 'version' => '1']]]);
        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertTrue(str_starts_with($r['headers']['content-type'], 'application/json'));
        $this->assertSame('nosniff', $r['headers']['x-content-type-options']);
        $this->assertSame('2025-11-25', json_decode($r['body'], true)['result']['protocolVersion']);

        $r = $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['MCP-Protocol-Version' => '2025-11-25']);
        $this->assertSame(202, $r['status']);
        $this->assertSame('', $r['body']);

        $r = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'read_file', 'arguments' => ['root' => 'site', 'path' => 'index.html']]], ['MCP-Protocol-Version' => '2025-11-25']);
        $this->assertSame('<h1>hello</h1>', json_decode($r['body'], true)['result']['structuredContent']['content']);
    }

    public function testHttpErrors(): void
    {
        $r = HttpServer::request('GET', $this->server->url(), null, ['Accept' => 'text/event-stream', 'Authorization' => 'Bearer ' . $this->token]);
        $this->assertSame(405, $r['status']);
        $r = HttpServer::request('POST', $this->server->url(), '{"jsonrpc":"2.0","id":1,"method":"ping"}', ['Content-Type' => 'application/json']);
        $this->assertSame(401, $r['status']);
        $this->assertSame('Bearer realm="mcp"', $r['headers']['www-authenticate']);
        $r = $this->post('{broken');
        $this->assertSame(400, $r['status']);
    }

    public function testDownloadLinkEndToEnd(): void
    {
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'download_file', 'arguments' => ['root' => 'site', 'path' => 'index.html', 'mode' => 'link']]], ['MCP-Protocol-Version' => '2025-06-18']);
        $url = json_decode($r['body'], true)['result']['structuredContent']['url'];
        $this->assertTrue(str_starts_with($url, $this->server->url('/download.php?id=')), $url);
        $d = HttpServer::request('GET', $url, null, []);
        $this->assertSame(200, $d["status"], $d["body"] . (string) @file_get_contents($this->env->storage . "/logs/php-error.log") . (string) @file_get_contents($this->env->dir . "/server.log"));
        $this->assertSame('<h1>hello</h1>', $d['body']);
        $this->assertContains('attachment', $d['headers']['content-disposition']);
        $d = HttpServer::request('GET', $url, null, []);
        $this->assertSame(404, $d['status'], 'single use');
    }

    public function testConcurrentRequests(): void
    {
        $mh = curl_multi_init();
        $handles = [];
        $n = 24;
        for ($i = 0; $i < $n; $i++) {
            $body = $i % 2 === 0
                ? ['jsonrpc' => '2.0', 'id' => $i, 'method' => 'tools/call', 'params' => ['name' => 'write_file', 'arguments' => ['root' => 'site', 'path' => "c/f$i.txt", 'content' => "content $i", 'create_dirs' => true]]]
                : ['jsonrpc' => '2.0', 'id' => $i, 'method' => 'tools/call', 'params' => ['name' => 'read_file', 'arguments' => ['root' => 'site', 'path' => 'index.html']]];
            $ch = curl_init($this->server->url());
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_POSTFIELDS => json_encode($body),
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json', 'Accept: application/json, text/event-stream', 'MCP-Protocol-Version: 2025-06-18'],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 1.0);
            }
        } while ($active && $status === CURLM_OK);

        foreach ($handles as $i => $ch) {
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $data = json_decode((string) curl_multi_getcontent($ch), true);
            $this->assertSame(200, $code, 'request ' . $i);
            $this->assertSame($i, $data['id'], 'response id matches request ' . $i);
            $this->assertFalse($data['result']['isError'], 'request ' . $i . ': ' . json_encode($data));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        for ($i = 0; $i < $n; $i += 2) {
            $this->assertSame("content $i", file_get_contents($this->env->rootA . "/c/f$i.txt"));
        }
        App::reset();
        $record = array_values(App::tokens()->all())[0];
        $this->assertSame($n, (int) $record['use_count'], 'every request counted exactly once (no lost updates)');
    }

    public function testParallelProcessesDoNotLoseStoreUpdates(): void
    {
        // True parallelism independent of the web server: several PHP processes increment one counter.
        $script = $this->env->dir . '/hammer.php';
        file_put_contents($script, '<?php require ' . var_export(\MCPGW_ROOT . '/bootstrap.php', true) . ';'
            . 'for ($i = 0; $i < 40; $i++) { App\\Core\\App::store()->update("counter", function ($items) { $items["c"] = ["n" => ($items["c"]["n"] ?? 0) + 1]; return $items; }); }');
        foreach (['json', 'sqlite'] as $driver) {
            if ($driver === 'sqlite' && !\App\Storage\StoreFactory::sqliteAvailable()) {
                continue;
            }
            $env = $driver === 'json' ? new TestEnv('json') : new TestEnv('sqlite');
            try {
                $procs = [];
                $vars = getenv();
                $vars['MCPGW_LOCAL_CONFIG'] = $env->local;
                $vars['MCPGW_STORAGE'] = $env->storage;
                $cmd = [PHP_BINARY];
                if ($ini = php_ini_loaded_file()) {
                    array_push($cmd, '-c', $ini);
                }
                $cmd[] = $script;
                for ($p = 0; $p < 6; $p++) {
                    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $vars, ['bypass_shell' => true]);
                }
                foreach ($procs as $proc) {
                    proc_close($proc);
                }
                App::reset();
                $this->assertSame(240, App::store()->get('counter', 'c')['n'] ?? null, $driver . ' store lost updates');
            } finally {
                $env->destroy();
                $this->env->activate();
            }
        }
    }
}
