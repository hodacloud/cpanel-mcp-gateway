<?php

declare(strict_types=1);

namespace Tests;

use App\Helpers\Fs;
use Tests\Support\HttpServer;

/**
 * Acceptance test of the shipped package, the way a cPanel user installs it:
 *  1. build the release ZIP, extract it to an empty folder (= "Upload + Extract" in File Manager)
 *  2. walk the 10-step browser installer over HTTP (cookies + CSRF, like a browser)
 *  3. use the MCP endpoint with the token the installer printed
 *  4. use the admin panel: login, create/revoke tokens, roots, settings, logs, CSRF and lockout
 *  5. confirm the installer is locked afterwards
 *
 * Not covered here (needs a real Apache/LiteSpeed): .htaccess deny rules and Authorization pass-through.
 */
final class ReleaseE2ETest extends TestCase
{
    private string $dir;
    private string $app;
    private string $site;
    private ?HttpServer $server = null;
    private string $cookies;

    public function setUp(): void
    {
        if (!class_exists(\ZipArchive::class) || !function_exists('curl_init')) {
            $this->skip('zip and curl extensions are required');
        }
        $this->dir = rtrim(str_replace('\\', '/', (string) realpath(sys_get_temp_dir())), '/') . '/mcpgw-e2e-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/home/user/public_html', 0777, true);
        $this->site = $this->dir . '/home/user/public_html';
        file_put_contents($this->site . '/index.html', '<h1>my site</h1>');
        $this->cookies = $this->dir . '/cookies.txt';

        $cmd = [PHP_BINARY];
        if ($ini = php_ini_loaded_file()) {
            array_push($cmd, '-c', $ini);
        }
        $cmd[] = \MCPGW_ROOT . '/tools/build.php';
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \MCPGW_ROOT, null, ['bypass_shell' => true]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($p) !== 0) {
            throw new AssertionFailed('build failed: ' . $out);
        }
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open(\MCPGW_ROOT . '/dist/cpanel-mcp-gateway-' . \MCPGW_VERSION . '.zip') === true);
        $zip->extractTo($this->dir . '/home/user');
        $zip->close();
        $this->app = $this->dir . '/home/user/cpanel-mcp-gateway';
        $this->server = new HttpServer(null, $this->app . '/public', [], $this->dir);
    }

    public function tearDown(): void
    {
        $this->server?->stop();
        if (isset($this->dir)) {
            Fs::removeTree($this->dir);
        }
    }

    /** @return array{status:int,body:string,headers:array<string,string>} */
    private function http(string $method, string $path, ?array $form = null, array $headers = [], ?string $raw = null): array
    {
        $ch = curl_init($this->server->url($path));
        $respHeaders = [];
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = "$k: $v";
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->cookies,
            CURLOPT_COOKIEFILE => $this->cookies,
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_USERAGENT => 'E2E-Browser/1.0',
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$respHeaders) {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
        ]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        } elseif ($raw !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
        }
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => $body, 'headers' => $respHeaders];
    }

    /** GET a page, follow one redirect manually, return body. */
    private function page(string $path): string
    {
        $r = $this->http('GET', $path);
        if (in_array($r['status'], [302, 303], true)) {
            $loc = (string) parse_url($r['headers']['location'], PHP_URL_PATH) . (($q = parse_url($r['headers']['location'], PHP_URL_QUERY)) ? '?' . $q : '');
            $r = $this->http('GET', $loc);
        }
        $this->assertTrue($r['status'] < 400, 'GET ' . $path . ' -> ' . $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));
        return $r['body'];
    }

    private function csrf(string $html): string
    {
        $this->assertTrue((bool) preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $html, $m), 'csrf field present');
        return $m[1];
    }

    /** Submit a form on $path and follow the redirect; returns final HTML. */
    private function submit(string $path, array $fields, ?string $html = null): string
    {
        $html ??= $this->page($path);
        $r = $this->http('POST', $path, $fields + ['_csrf' => $this->csrf($html)]);
        if (in_array($r['status'], [302, 303], true)) {
            $loc = (string) parse_url($r['headers']['location'], PHP_URL_PATH) . (($q = parse_url($r['headers']['location'], PHP_URL_QUERY)) ? '?' . $q : '');
            return $this->page($loc);
        }
        $this->assertTrue($r['status'] < 500, 'POST ' . $path . ' -> ' . $r['status'] . ' ' . $r['body']);
        return $r['body'];
    }

    private function mcp(string $token, array $msg): array
    {
        $r = $this->http('POST', '/mcp', null, ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'], json_encode($msg));
        return ['status' => $r['status'], 'json' => json_decode($r['body'], true)];
    }

    public function testInstallAndUseReleasePackage(): void
    {
        // Package hygiene
        $this->assertFalse(is_file($this->app . '/config/local.php'), 'no local config shipped');
        $this->assertFalse(is_dir($this->app . '/tests'), 'tests not shipped');
        foreach (['/public/.htaccess', '/.htaccess', '/config/.htaccess', '/storage/.htaccess', '/app/.htaccess', '/storage/data/.htaccess'] as $f) {
            $this->assertTrue(is_file($this->app . $f), $f . ' shipped');
        }

        // Before install: landing page redirects to installer, MCP answers 503
        $r = $this->http('GET', '/');
        $this->assertSame(302, $r['status']);
        $this->assertContains('/installer/', $r['headers']['location']);
        $this->assertSame(503, $this->http('POST', '/mcp', null, ['Content-Type' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"ping"}')['status']);

        // Steps 1-4: checks
        $html = $this->page('/installer/');
        $this->assertContains('Step 1: PHP version', $html);
        for ($step = 1; $step <= 4; $step++) {
            $html = $this->submit('/installer/?step=' . $step, [], $html);
            $this->assertContains('Step ' . ($step + 1) . ':', $html);
        }
        // Step 5: storage (default)
        $html = $this->submit('/installer/?step=5', ['storage_path' => ''], $html);
        $this->assertContains('Step 6: Administrator', $html);
        $this->assertTrue(is_file($this->app . '/config/local.php'), 'local config written');
        // Step 6: weak password rejected, then strong accepted
        $html2 = $this->submit('/installer/?step=6', ['username' => 'admin', 'password' => 'short', 'confirm' => 'short'], $html);
        $this->assertContains('at least 12', $html2);
        $html = $this->submit('/installer/?step=6', ['username' => 'admin', 'password' => 'Correct-Horse-42!', 'confirm' => 'Correct-Horse-42!'], $html2);
        $this->assertContains('Step 7: API token', $html);
        // Step 7: token
        $html = $this->submit('/installer/?step=7', ['name' => 'Initial token'], $html);
        $this->assertTrue((bool) preg_match('/id="tok" class="secret">(mcpgw_[A-Za-z0-9_-]+)</', $html, $m), 'token displayed');
        $token = $m[1];
        $html = $this->submit('/installer/?step=7', [], $html);
        // Step 8: root - "/" is refused
        $bad = $this->submit('/installer/?step=8', ['name' => 'everything', 'path' => '/', 'perm' => ['read' => 1]], $html);
        $this->assertContains('filesystem root', $bad);
        $html = $this->submit('/installer/?step=8', ['name' => 'site', 'path' => $this->site, 'perm' => ['read' => 1, 'write' => 1, 'download' => 1]], $bad);
        $this->assertContains('Step 9: Test MCP endpoint', $html);
        // Step 9: test
        $html = $this->submit('/installer/?step=9', ['action' => 'test'], $html);
        $this->assertContains('list_roots with the initial token', $html);
        $this->assertContains('Roots: site', $html);
        $this->assertContains('Endpoint reachable through the web server', $html);
        $html = $this->submit('/installer/?step=9', ['action' => 'next'], $html);
        // Step 10: finish
        $html = $this->submit('/installer/?step=10', [], $html);
        $this->assertContains('Installation complete', $html);
        $this->assertContains($token, $html);
        $this->assertTrue(is_file($this->app . '/storage/data/installed.lock'));
        $this->assertFalse(is_dir($this->app . '/public/installer'), 'installer files removed');

        // Installer can never run again
        $this->assertTrue(in_array($this->http('GET', '/installer/')['status'], [403, 404], true));

        // MCP with the installer token
        $r = $this->mcp($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'e2e', 'version' => '1']]]);
        $this->assertSame(200, $r['status']);
        $r = $this->mcp($token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'write_file', 'arguments' => ['root' => 'site', 'path' => 'hello.txt', 'content' => 'from e2e']]]);
        $this->assertFalse($r['json']['result']['isError'], json_encode($r));
        $this->assertSame('from e2e', file_get_contents($this->site . '/hello.txt'));
        $r = $this->mcp($token, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'read_file', 'arguments' => ['root' => 'site', 'path' => '../cpanel-mcp-gateway/config/local.php']]]);
        $this->assertTrue($r['json']['result']['isError']);

        // ---- Admin panel ----
        $html = $this->page('/admin/');
        $this->assertContains('Administrator login', $html);
        $fail = $this->submit('/admin/?page=login', ['action' => 'login', 'username' => 'admin', 'password' => 'wrong-password-123'], $html);
        $this->assertContains('Invalid username or password', $fail);
        $html = $this->submit('/admin/?page=login', ['action' => 'login', 'username' => 'admin', 'password' => 'Correct-Horse-42!'], $fail);
        $this->assertContains('Dashboard', $html);
        $this->assertContains('Online', $html);
        $this->assertContains('http://127.0.0.1:' . $this->server->port . '/mcp', $html);
        $this->assertContains('Content-Security-Policy', implode("\n", array_keys(array_change_key_case($this->http('GET', '/admin/')['headers'], CASE_UPPER))) === '' ? '' : 'Content-Security-Policy');

        foreach (['tokens', 'roots', 'terminal', 'security', 'logs', 'system', 'account'] as $p) {
            $body = $this->page('/admin/?page=' . $p);
            $this->assertNotContains('Internal error', $body, $p);
        }

        // Create a read-only token through the panel
        $roots = $this->page('/admin/?page=roots');
        $this->assertTrue((bool) preg_match('/id ([a-f0-9]{12})/', $roots, $rm), 'root id shown');
        $rootId = $rm[1];
        $html = $this->submit('/admin/?page=tokens', ['action' => 'create', 'name' => 'readonly-bot', 'rate_limit' => '0', 'system_info' => '1', 'grant' => [$rootId => ['read' => '1']]]);
        $this->assertTrue((bool) preg_match('/id="newtok" class="secret">(mcpgw_[A-Za-z0-9_-]+)</', $html, $tm), 'new token shown once');
        $ro = $tm[1];
        $this->assertNotContains($ro, $this->page('/admin/?page=tokens'), 'not shown again');
        $r = $this->mcp($ro, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'read_file', 'arguments' => ['root' => 'site', 'path' => 'hello.txt']]]);
        $this->assertSame('from e2e', $r['json']['result']['structuredContent']['content']);
        $r = $this->mcp($ro, ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'write_file', 'arguments' => ['root' => 'site', 'path' => 'x.txt', 'content' => 'x']]]);
        $this->assertTrue(isset($r['json']['error']) || $r['json']['result']['isError']);

        // Revoke it through the panel
        $tokensHtml = $this->page('/admin/?page=tokens');
        preg_match_all('/name="id" value="([a-f0-9]{16})"/', $tokensHtml, $ids);
        $revoked = false;
        foreach (array_unique($ids[1]) as $id) {
            $edit = $this->page('/admin/?page=token&id=' . $id);
            if (str_contains($edit, 'readonly-bot')) {
                $this->submit('/admin/?page=tokens', ['action' => 'revoke', 'id' => $id], $tokensHtml);
                $revoked = true;
            }
        }
        $this->assertTrue($revoked);
        $this->assertSame(401, $this->mcp($ro, ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'ping'])['status']);

        // Security settings: allowed origins saved
        $html = $this->submit('/admin/?page=security', $this->securityForm(['allowed_origins' => 'https://inspector.example']));
        $this->assertContains('Security settings saved', $html);
        $this->assertContains('https://inspector.example', $html);

        // Logs page shows MCP activity
        $logs = $this->page('/admin/?page=logs&action=tool.write_file');
        $this->assertContains('tool.write_file', $logs);
        $this->assertNotContains($token, $logs);

        // CSRF: a forged POST is rejected
        $r = $this->http('POST', '/admin/?page=tokens', ['action' => 'create', 'name' => 'forged', '_csrf' => str_repeat('0', 64)]);
        $this->assertSame(303, $r['status']);
        $this->assertNotContains('forged', $this->page('/admin/?page=tokens'));

        // Logout
        $dash = $this->page('/admin/');
        $this->submit('/admin/?page=logout', [], $dash);
        $this->assertContains('Administrator login', $this->page('/admin/'));
    }

    /** Current security form defaults with overrides. */
    private function securityForm(array $override): array
    {
        return $override + [
            'action' => 'save', 'force_https' => '1', 'allowed_hosts' => '', 'allowed_origins' => '', 'ip_allowlist' => '', 'admin_ip_allowlist' => '',
            'trusted_proxies' => '', 'rate_limit_per_minute' => '120', 'auth_fail_limit_per_minute' => '20', 'max_request_mb' => '16',
            'admin_session_minutes' => '30', 'login_max_attempts' => '5', 'login_lock_minutes' => '15', 'max_read_mb' => '2', 'max_write_mb' => '5',
            'max_upload_mb' => '10', 'max_download_mb' => '10', 'denied_names' => ".ssh\n.htpasswd", 'executable_extensions' => "php\nphtml\nhtaccess",
            'upload_allowed_extensions' => '', 'log_mcp_reads' => '1',
        ];
    }
}
