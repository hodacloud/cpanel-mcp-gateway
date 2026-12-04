<?php

declare(strict_types=1);

namespace App\Admin;

use App\Core\App;

/**
 * Checks the public MCP endpoint from the server itself (HTTP loopback through the web server):
 *  1. POST without a token must return 401 + WWW-Authenticate  -> URL rewriting and PHP work.
 *  2. POST with a bogus Bearer token must say "Invalid token" (not "Missing")
 *     -> the web server passes the Authorization header to PHP.
 *  3. Full initialize + tools/list with a temporary token that is deleted right after.
 */
final class EndpointTester
{
    /** @return array{url:string,steps:list<array{name:string,ok:bool,detail:string}>} */
    public static function run(string $url, bool $beforeInstall = false): array
    {
        $steps = [];
        if (!function_exists('curl_init')) {
            return ['url' => $url, 'steps' => [['name' => 'curl extension', 'ok' => false, 'detail' => 'curl is not available; test the endpoint from your MCP client instead.']]];
        }
        $body = '{"jsonrpc":"2.0","id":1,"method":"ping"}';

        $r = self::post($url, $body, []);
        if ($beforeInstall) {
            // Before installation finishes the endpoint answers 503 "not installed yet": that proves routing works.
            $ok = $r['status'] === 503 && str_contains($r['body'], 'not installed');
            $steps[] = ['name' => 'Endpoint reachable through the web server', 'ok' => $ok,
                'detail' => $r['error'] ?: ('HTTP ' . $r['status'] . ($r['status'] === 404 ? ' - URL rewriting (.htaccess) is not active' : ($ok ? ' (expected before installation completes)' : '')))];
            $steps[] = ['name' => 'Authorization header pass-through', 'ok' => true, 'detail' => 'Checked after installation: Admin > System > Test MCP endpoint'];
            return ['url' => $url, 'steps' => $steps];
        }
        $steps[] = ['name' => 'Endpoint reachable (expects 401 without token)', 'ok' => $r['status'] === 401,
            'detail' => $r['error'] ?: ('HTTP ' . $r['status'] . ($r['status'] === 404 ? ' - URL rewriting (.htaccess) is not active' : ''))];

        $r = self::post($url, $body, ['Authorization: Bearer mcpgw_invalid_probe_token_xxxxxxxxxxxx']);
        $passed = $r['status'] === 401 && str_contains($r['body'], 'Invalid token');
        $steps[] = ['name' => 'Authorization header reaches PHP', 'ok' => $passed,
            'detail' => $passed ? 'OK' : 'The server strips the Authorization header. Check that public/.htaccess is in place (it re-exports the header), or enable "Allow token in URL" as a fallback.'];

        $created = App::tokens()->create('endpoint-self-test', [], false, time() + 120, 0, true);
        try {
            $r = self::post($url, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"self-test","version":"1"}}}', ['Authorization: Bearer ' . $created['token']]);
            $data = json_decode($r['body'], true);
            $ok = $r['status'] === 200 && ($data['result']['protocolVersion'] ?? '') === '2025-06-18';
            $steps[] = ['name' => 'MCP initialize', 'ok' => $ok, 'detail' => $ok ? 'Protocol 2025-06-18 negotiated' : 'HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 200)];
            $r = self::post($url, '{"jsonrpc":"2.0","id":2,"method":"tools/list"}', ['Authorization: Bearer ' . $created['token'], 'MCP-Protocol-Version: 2025-06-18']);
            $data = json_decode($r['body'], true);
            $ok = $r['status'] === 200 && isset($data['result']['tools']);
            $steps[] = ['name' => 'MCP tools/list', 'ok' => $ok, 'detail' => $ok ? count($data['result']['tools']) . ' tools visible to a token without roots' : 'HTTP ' . $r['status']];
        } finally {
            App::tokens()->delete($created['record']['id']);
        }
        return ['url' => $url, 'steps' => $steps];
    }

    /** @param list<string> $headers @return array{status:int,body:string,error:string} */
    private static function post(string $url, string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json, text/event-stream'], $headers),
        ]);
        $out = curl_exec($ch);
        $err = $out === false ? curl_error($ch) : '';
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $out, 'error' => $err];
    }
}
