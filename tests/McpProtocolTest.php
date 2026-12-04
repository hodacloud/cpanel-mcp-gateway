<?php

declare(strict_types=1);

namespace Tests;

use Tests\Support\TestEnv;

final class McpProtocolTest extends TestCase
{
    private TestEnv $env;
    private string $token;

    public function setUp(): void
    {
        $this->env = new TestEnv();
        $root = $this->env->addRoot('site', $this->env->rootA, ['read', 'write', 'upload', 'download', 'delete']);
        $this->token = $this->env->token([$root['id'] => ['read', 'write', 'upload', 'download', 'delete']]);
    }

    public function tearDown(): void
    {
        $this->env->destroy();
    }

    private function rpc(string $method, array $params = [], array $headers = [], int|string $id = 1): array
    {
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params], $headers);
        return ['status' => $resp->status, 'body' => $resp->jsonBody(), 'headers' => $resp->headers];
    }

    public function testInitialize(): void
    {
        $r = $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        $this->assertSame(200, $r['status']);
        $this->assertSame('2.0', $r['body']['jsonrpc']);
        $this->assertSame(1, $r['body']['id']);
        $this->assertSame('2025-06-18', $r['body']['result']['protocolVersion']);
        $this->assertSame('cpanel-mcp-gateway', $r['body']['result']['serverInfo']['name']);
        $this->assertTrue(isset($r['body']['result']['capabilities']['tools']), 'tools capability advertised');
        $this->assertTrue(str_starts_with($r['headers']['Content-Type'], 'application/json'));
        $this->assertFalse(isset($r['headers']['Mcp-Session-Id']), 'stateless: no session id');
    }

    public function testProtocolVersionNegotiation(): void
    {
        foreach (['2025-11-25', '2025-06-18', '2025-03-26'] as $v) {
            $r = $this->rpc('initialize', ['protocolVersion' => $v, 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']]);
            $this->assertSame($v, $r['body']['result']['protocolVersion'], 'echo supported version ' . $v);
        }
        // Unknown / older version: server answers with its latest legacy version.
        $r = $this->rpc('initialize', ['protocolVersion' => '2024-11-05', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']]);
        $this->assertSame('2025-11-25', $r['body']['result']['protocolVersion']);
        $r = $this->rpc('initialize', ['protocolVersion' => '1999-01-01', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']]);
        $this->assertSame('2025-11-25', $r['body']['result']['protocolVersion']);
        // Missing protocolVersion -> invalid params
        $r = $this->rpc('initialize', ['capabilities' => (object) []]);
        $this->assertSame(-32602, $r['body']['error']['code']);
        // Unsupported MCP-Protocol-Version header -> 400
        $r = $this->rpc('tools/list', [], ['MCP-Protocol-Version' => '2001-01-01']);
        $this->assertSame(400, $r['status']);
        $this->assertSame(['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], $r['body']['error']['data']['supported']);
    }

    public function testInitializedNotificationReturns202(): void
    {
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        $this->assertSame(202, $resp->status);
        $this->assertSame('', $resp->body);
    }

    public function testPing(): void
    {
        $r = $this->rpc('ping');
        $this->assertSame(200, $r['status']);
        $this->assertSame([], $r['body']['result']);
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->body);
    }

    public function testToolsList(): void
    {
        $r = $this->rpc('tools/list', [], ['MCP-Protocol-Version' => '2025-06-18']);
        $names = array_column($r['body']['result']['tools'], 'name');
        foreach (['list_roots', 'list_files', 'read_file', 'write_file', 'upload_file', 'download_file', 'copy_file', 'move_file',
            'delete_file', 'search_files', 'create_directory', 'delete_directory', 'get_file_info', 'get_disk_usage', 'get_file_permissions',
            'get_php_info', 'get_process_info'] as $expected) {
            $this->assertTrue(in_array($expected, $names, true), 'tool ' . $expected . ' listed');
        }
        // Terminal tools are hidden: terminal disabled and token not granted.
        $this->assertFalse(in_array('execute_command', $names, true));
        foreach ($r['body']['result']['tools'] as $tool) {
            $this->assertSame('object', $tool['inputSchema']['type'], $tool['name'] . ' schema');
            $this->assertTrue(is_string($tool['description']) && $tool['description'] !== '');
            $this->assertTrue(is_bool($tool['annotations']['readOnlyHint']));
        }
    }

    public function testToolsCall(): void
    {
        $r = $this->env->call($this->token, 'list_roots');
        $this->assertFalse($r['result']['isError']);
        $this->assertSame('site', $r['result']['structuredContent']['roots'][0]['name']);
        $this->assertSame('text', $r['result']['content'][0]['type']);
        // Unknown tool is a protocol error
        $r = $this->env->call($this->token, 'no_such_tool');
        $this->assertSame(-32602, $r['error']['code']);
        // Bad arguments are a tool error (isError) so the model can correct itself
        $r = $this->env->call($this->token, 'read_file', ['root' => 'site']);
        $this->assertTrue($r['result']['isError']);
        $this->assertContains('path is required', $r['result']['content'][0]['text']);
        $r = $this->env->call($this->token, 'read_file', ['root' => 'site', 'path' => 'index.html', 'bogus' => 1]);
        $this->assertTrue($r['result']['isError']);
    }

    public function testStructuredContentOnlyForNewerVersions(): void
    {
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'list_roots', 'arguments' => (object) []]], ['MCP-Protocol-Version' => '2025-03-26']);
        $this->assertFalse(isset($resp->jsonBody()['result']['structuredContent']));
    }

    public function testInvalidJson(): void
    {
        $resp = $this->env->post($this->token, '{"jsonrpc": "2.0", "id": 1, "method": ');
        $this->assertSame(400, $resp->status);
        $this->assertSame(-32700, $resp->jsonBody()['error']['code']);
        $this->assertSame(null, $resp->jsonBody()['id']);
    }

    public function testInvalidJsonRpc(): void
    {
        $resp = $this->env->post($this->token, ['id' => 1, 'method' => 'ping']); // no jsonrpc
        $this->assertSame(-32600, $resp->jsonBody()['error']['code']);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => ['x'], 'method' => 'ping']);
        $this->assertSame(-32600, $resp->jsonBody()['error']['code']);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'does/not/exist']);
        $this->assertSame(-32601, $resp->jsonBody()['error']['code']);
        $this->assertSame(5, $resp->jsonBody()['id']);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/list', 'params' => 'nope']);
        $this->assertSame(-32602, $resp->jsonBody()['error']['code']);
        $resp = $this->env->post($this->token, '"just a string"');
        $this->assertSame(-32600, $resp->jsonBody()['error']['code']);
    }

    public function testBatchOnlyFor20250326(): void
    {
        $batch = [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']];
        $resp = $this->env->post($this->token, $batch, ['MCP-Protocol-Version' => '2025-03-26']);
        $this->assertSame(200, $resp->status);
        $this->assertSame(2, count($resp->jsonBody()));
        $resp = $this->env->post($this->token, $batch, ['MCP-Protocol-Version' => '2025-06-18']);
        $this->assertSame(400, $resp->status);
    }

    public function testGetAndDeleteReturn405(): void
    {
        foreach (['GET', 'DELETE', 'PUT'] as $m) {
            $req = new \App\Core\Request(['REQUEST_METHOD' => $m, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token], '');
            $resp = (new \App\MCP\Server())->handle($req);
            $this->assertSame(405, $resp->status, $m);
            $this->assertSame('POST, OPTIONS', $resp->headers['Allow']);
        }
    }

    public function testModernStatelessRevision(): void
    {
        $meta = ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => (object) []]];
        $h = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover'];
        $r = $this->rpc('server/discover', $meta, $h);
        $this->assertSame(200, $r['status']);
        $this->assertSame('complete', $r['body']['result']['resultType']);
        $this->assertTrue(in_array('2026-07-28', $r['body']['result']['supportedVersions'], true));

        // tools/list without any initialize
        $r = $this->rpc('tools/list', $meta, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list']);
        $this->assertSame('complete', $r['body']['result']['resultType']);
        $this->assertTrue(count($r['body']['result']['tools']) > 5);

        // tools/call requires Mcp-Name
        $params = $meta + ['name' => 'list_roots', 'arguments' => (object) []];
        $r = $this->rpc('tools/call', $params, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call']);
        $this->assertSame(400, $r['status']);
        $this->assertSame(-32020, $r['body']['error']['code']);
        $r = $this->rpc('tools/call', $params, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'list_roots']);
        $this->assertSame(200, $r['status']);
        $this->assertSame('complete', $r['body']['result']['resultType']);
        $this->assertFalse($r['body']['result']['isError']);

        // Header/body mismatch
        $r = $this->rpc('tools/list', $meta, ['MCP-Protocol-Version' => '2025-06-18', 'Mcp-Method' => 'tools/list']);
        $this->assertSame(-32020, $r['body']['error']['code']);
        // Unsupported modern version in _meta
        $bad = ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2099-01-01']];
        $r = $this->rpc('tools/list', $bad, ['Mcp-Method' => 'tools/list']);
        $this->assertSame(400, $r['status']);
        $this->assertSame(-32022, $r['body']['error']['code']);
        // Unknown method in modern mode -> HTTP 404
        $r = $this->rpc('nope/nope', $meta, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'nope/nope']);
        $this->assertSame(404, $r['status']);
    }

    public function testContentTypeAndAccept(): void
    {
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Content-Type' => 'text/plain']);
        $this->assertSame(415, $resp->status);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Accept' => 'text/html']);
        $this->assertSame(406, $resp->status);
    }

    public function testOriginValidation(): void
    {
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://evil.example']);
        $this->assertSame(403, $resp->status);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'http://localhost']);
        $this->assertSame(200, $resp->status);
        $this->assertSame('http://localhost', $resp->headers['Access-Control-Allow-Origin']);
        \App\Core\App::settings()->update(['allowed_origins' => ['https://inspector.example']]);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://inspector.example']);
        $this->assertSame(200, $resp->status);
    }

    public function testHostAllowlistBlocksDnsRebinding(): void
    {
        \App\Core\App::settings()->update(['allowed_hosts' => ['mcp.example.com']]);
        $req = new \App\Core\Request(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'attacker.example', 'HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
        $this->assertSame(403, (new \App\MCP\Server())->handle($req)->status);
        $req = new \App\Core\Request(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'mcp.example.com', 'HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
        $this->assertSame(200, (new \App\MCP\Server())->handle($req)->status);
    }

    public function testHttpsIsEnforced(): void
    {
        \App\Core\App::settings()->update(['force_https' => true]);
        $body = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
        $req = new \App\Core\Request(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'mcp.example.com', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token], $body);
        $resp = (new \App\MCP\Server())->handle($req);
        $this->assertSame(403, $resp->status);
        $this->assertContains('HTTPS', $resp->body);
        $req = new \App\Core\Request(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'mcp.example.com', 'HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token], $body);
        $this->assertSame(200, (new \App\MCP\Server())->handle($req)->status);
        // X-Forwarded-Proto only counts from a trusted proxy
        $spoof = new \App\Core\Request(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'mcp.example.com', 'HTTP_X_FORWARDED_PROTO' => 'https', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token], $body);
        $this->assertSame(403, (new \App\MCP\Server())->handle($spoof)->status);
    }

    public function testRequestSizeLimit(): void
    {
        \App\Core\App::settings()->update(['max_request_bytes' => 1024]);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['pad' => str_repeat('x', 2000)]]);
        $this->assertSame(413, $resp->status);
    }

    public function testIpAllowlist(): void
    {
        \App\Core\App::settings()->update(['ip_allowlist' => ['10.0.0.0/8']]);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        $this->assertSame(403, $resp->status);
        \App\Core\App::settings()->update(['ip_allowlist' => ['127.0.0.1', '10.0.0.0/8']]);
        $resp = $this->env->post($this->token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        $this->assertSame(200, $resp->status);
    }
}
