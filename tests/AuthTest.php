<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use Tests\Support\TestEnv;

final class AuthTest extends TestCase
{
    private TestEnv $env;
    private array $root;

    public function setUp(): void
    {
        $this->env = new TestEnv();
        $this->root = $this->env->addRoot('site', $this->env->rootA, ['read', 'write']);
    }

    public function tearDown(): void
    {
        $this->env->destroy();
    }

    private function ping(?string $token, array $headers = []): \App\Core\Response
    {
        return $this->env->post($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $headers);
    }

    public function testAuthenticationSuccess(): void
    {
        $token = $this->env->token([$this->root['id'] => ['read']]);
        $resp = $this->ping($token);
        $this->assertSame(200, $resp->status);
        $record = array_values(App::tokens()->all())[0];
        $this->assertSame('127.0.0.1', $record['last_ip']);
        $this->assertTrue($record['last_used_at'] >= time() - 5);
        $this->assertSame(1, $record['use_count']);
    }

    public function testAuthenticationFailureMissingToken(): void
    {
        $resp = $this->ping(null);
        $this->assertSame(401, $resp->status);
        $this->assertSame('Bearer realm="mcp"', $resp->headers['WWW-Authenticate']);
        $this->assertSame(-32001, $resp->jsonBody()['error']['code']);
    }

    public function testInvalidToken(): void
    {
        $this->env->token([$this->root['id'] => ['read']]);
        foreach (['mcpgw_' . str_repeat('A', 43), 'garbage', 'Bearer', str_repeat('x', 500)] as $bad) {
            $resp = $this->ping($bad);
            $this->assertSame(401, $resp->status, 'token ' . substr($bad, 0, 10));
            $this->assertContains('invalid_token', $resp->headers['WWW-Authenticate']);
        }
        // Basic auth / malformed scheme
        $resp = $this->env->post(null, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Basic dXNlcjpwYXNz']);
        $this->assertSame(401, $resp->status);
    }

    public function testExpiredToken(): void
    {
        $created = App::tokens()->create('soon', [$this->root['id'] => ['read']], false, time() + 60);
        $this->assertSame(200, $this->ping($created['token'])->status);
        App::tokens()->updatePermissions($created['record']['id'], ['expires_at' => time() - 1]);
        $resp = $this->ping($created['token']);
        $this->assertSame(401, $resp->status);
        $this->assertContains('Token expired', $resp->body);
        $this->assertThrows(\InvalidArgumentException::class, fn () => App::tokens()->create('past', [], false, time() - 10));
    }

    public function testRevokedToken(): void
    {
        $created = App::tokens()->create('rev', [$this->root['id'] => ['read']]);
        $this->assertTrue(App::tokens()->revoke($created['record']['id']));
        $resp = $this->ping($created['token']);
        $this->assertSame(401, $resp->status);
        $this->assertContains('revoked', $resp->body);
    }

    public function testTokensAreStoredHashedOnly(): void
    {
        $created = App::tokens()->create('hashcheck', [$this->root['id'] => ['read']]);
        $raw = $created['token'];
        $this->assertTrue(str_starts_with($raw, 'mcpgw_'));
        $this->assertTrue(strlen($raw) >= 49, 'at least 256 bits of entropy');
        $this->assertNotContains($raw, json_encode(App::tokens()->all()));
        // No raw token anywhere in storage
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->env->storage, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $this->assertNotContains($raw, (string) file_get_contents((string) $f), 'raw token in ' . $f->getFilename());
        }
        // Two tokens never collide
        $this->assertFalse($raw === App::tokens()->create('second', [])['token']);
    }

    public function testTokenNotWrittenToAuditLog(): void
    {
        $token = $this->env->token([$this->root['id'] => ['read']]);
        $this->ping($token);
        $this->ping($token . 'x');
        $this->env->call($token, 'list_roots');
        $log = (string) @file_get_contents($this->env->storage . '/logs/audit.log');
        $this->assertContains('auth.failed', $log);
        $this->assertNotContains($token, $log);
        $this->assertNotContains(substr($token, 6, 20), $log);
    }

    public function testUrlTokenOnlyWhenEnabled(): void
    {
        $token = $this->env->token([$this->root['id'] => ['read']]);
        $make = fn () => new \App\Core\Request(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/json'],
            '{"jsonrpc":"2.0","id":1,"method":"ping"}', ['url_token' => $token]);
        $this->assertSame(401, (new \App\MCP\Server())->handle($make())->status);
        App::settings()->update(['allow_url_token' => true]);
        $this->assertSame(200, (new \App\MCP\Server())->handle($make())->status);
    }

    public function testAuthFailureLockout(): void
    {
        App::settings()->update(['auth_fail_limit_per_minute' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(401, $this->ping('mcpgw_wrongwrongwrongwrongwrong')->status);
        }
        $this->assertSame(429, $this->ping('mcpgw_wrongwrongwrongwrongwrong')->status);
        // Even a valid token is refused from that IP during the lockout window
        $this->assertSame(429, $this->ping($this->env->token([$this->root['id'] => ['read']]))->status);
    }

    public function testRateLimiting(): void
    {
        $created = App::tokens()->create('limited', [$this->root['id'] => ['read']], false, null, 5);
        $codes = [];
        for ($i = 0; $i < 7; $i++) {
            $codes[] = $this->ping($created['token'])->status;
        }
        $this->assertSame([200, 200, 200, 200, 200, 429, 429], $codes);
        $resp = $this->ping($created['token']);
        $this->assertTrue((int) $resp->headers['Retry-After'] >= 1);
        // Other tokens are unaffected
        $this->assertSame(200, $this->ping($this->env->token([$this->root['id'] => ['read']]))->status);
    }

    public function testAuthorizationHeaderFallbacks(): void
    {
        $token = $this->env->token([$this->root['id'] => ['read']]);
        $req = new \App\Core\Request(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/json',
            'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ' . $token], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
        $this->assertSame(200, (new \App\MCP\Server())->handle($req)->status);
    }

    public function testAllDigitRootIdKeepsItsGrant(): void
    {
        // Root ids are random hex; about 2 % are all digits, which PHP turns into integer array keys.
        $roots = json_decode('{"48213907":["read","write"],"0a1b2c3d":["read"]}', true);
        $this->assertSame(['48213907' => ['read', 'write'], '0a1b2c3d' => ['read']], App::tokens()->normalizeRoots($roots));
    }
}
