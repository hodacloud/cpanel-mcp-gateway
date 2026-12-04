<?php

declare(strict_types=1);

namespace App\MCP;

use App\Authorization\AccessContext;
use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Filesystem\AccessDenied;
use App\Filesystem\FilesystemTools;
use App\Filesystem\NotFound;
use App\Security\RateLimiter;
use App\Security\RequestGuard;
use App\Terminal\TerminalTools;

/**
 * MCP server over Streamable HTTP (single endpoint, POST, JSON responses).
 *
 * Protocol support:
 *  - Legacy handshake revisions 2025-11-25, 2025-06-18, 2025-03-26 (initialize + notifications/initialized).
 *    The server is stateless: it issues no Mcp-Session-Id, so every POST is self-contained and any number of
 *    clients and parallel requests are independent. JSON-RPC batches are accepted for 2025-03-26 only.
 *  - Modern stateless revision 2026-07-28 (per-request _meta, server/discover, Mcp-Method / Mcp-Name headers,
 *    resultType). Selected when a request carries _meta["io.modelcontextprotocol/protocolVersion"].
 *  - GET and DELETE return 405: this server never opens a server-to-client SSE stream.
 */
final class Server
{
    public const META_VERSION = 'io.modelcontextprotocol/protocolVersion';
    public const META_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';

    private ?ToolRegistry $registry = null;

    /** @param bool $allowBeforeInstall used only by the installer's in-process self-test */
    public function __construct(private bool $allowBeforeInstall = false)
    {
    }

    public function handle(Request $request): Response
    {
        $settings = App::settings()->all();
        $guard = new RequestGuard($settings);
        $cors = $this->corsHeaders($request, $guard);

        // Transport protections first: they apply even to unauthenticated requests.
        foreach ([$guard->checkHttps($request), $guard->checkHost($request), $guard->checkOrigin($request), $guard->checkIp($request, 'ip_allowlist')] as $reason) {
            if ($reason !== null) {
                App::audit()->record('mcp.blocked', 'denied', ['ip' => $request->ip($guard->trustedProxies()), 'reason' => $reason]);
                return Response::json(JsonRpc::error(null, JsonRpc::FORBIDDEN, $reason), 403, $cors);
            }
        }

        $method = $request->method();
        if ($method === 'OPTIONS') {
            return Response::empty(204, $cors + ['Allow' => 'POST, OPTIONS']);
        }
        if ($method !== 'POST') {
            // Streamable HTTP: a server that offers no SSE stream answers GET (and DELETE) with 405.
            return Response::json(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Method not allowed: use POST'), 405, $cors + ['Allow' => 'POST, OPTIONS']);
        }

        if (!App::isInstalled() && !$this->allowBeforeInstall) {
            return Response::json(JsonRpc::error(null, JsonRpc::INTERNAL_ERROR, 'Gateway is not installed yet'), 503, $cors);
        }

        $ip = $request->ip($guard->trustedProxies());
        $limiter = new RateLimiter(App::config()->storagePath() . '/cache/ratelimit');

        // ---- Authentication --------------------------------------------------------------
        $failKey = 'authfail:' . $ip;
        $failLimit = (int) ($settings['auth_fail_limit_per_minute'] ?? 20);
        if ($failLimit > 0 && $limiter->peek($failKey) >= $failLimit) {
            return Response::json(JsonRpc::error(null, JsonRpc::RATE_LIMITED, 'Too many failed authentication attempts'), 429, $cors + ['Retry-After' => '60']);
        }

        $raw = $this->presentedToken($request, $settings);
        [$token, $reason] = $raw === null ? [null, 'missing'] : App::tokens()->verify($raw);
        if ($reason !== null) {
            $limiter->hit($failKey, PHP_INT_MAX);
            App::audit()->record('auth.failed', 'denied', ['ip' => $ip, 'reason' => $reason, 'token_id' => $token['id'] ?? null]);
            $desc = match ($reason) {
                'missing' => 'Missing bearer token',
                'expired' => 'Token expired',
                'revoked' => 'Token revoked',
                default => 'Invalid token',
            };
            return Response::json(JsonRpc::error(null, JsonRpc::UNAUTHORIZED, $desc), 401, $cors + [
                'WWW-Authenticate' => 'Bearer realm="mcp"' . ($reason === 'missing' ? '' : ', error="invalid_token", error_description="' . $desc . '"'),
            ]);
        }
        /** @var array<string,mixed> $token */

        // ---- Rate limiting per token -------------------------------------------------------
        $limit = (int) ($token['rate_limit'] ?? 0) ?: (int) ($settings['rate_limit_per_minute'] ?? 120);
        [$allowed, $remaining, $retry] = $limiter->hit('token:' . $token['id'], $limit);
        $rlHeaders = ['X-RateLimit-Limit' => (string) $limit, 'X-RateLimit-Remaining' => (string) max(0, $remaining)];
        if (!$allowed) {
            App::audit()->record('mcp.rate_limited', 'denied', ['ip' => $ip, 'token_id' => $token['id']]);
            return Response::json(JsonRpc::error(null, JsonRpc::RATE_LIMITED, 'Rate limit exceeded'), 429, $cors + $rlHeaders + ['Retry-After' => (string) $retry]);
        }
        App::tokens()->touch((string) $token['id'], $ip);

        // ---- Body ------------------------------------------------------------------------------
        $max = (int) ($settings['max_request_bytes'] ?? 16777216);
        $body = $request->body($max);
        if ($body === null) {
            return Response::json(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Request body too large'), 413, $cors);
        }
        $ctype = strtolower((string) $request->header('content-type'));
        if (!str_contains($ctype, 'application/json')) {
            return Response::json(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Content-Type must be application/json'), 415, $cors);
        }
        $accept = strtolower((string) ($request->header('accept') ?? '*/*'));
        if ($accept !== '' && !str_contains($accept, 'application/json') && !str_contains($accept, '*/*') && !str_contains($accept, 'application/*')) {
            return Response::json(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Client must accept application/json'), 406, $cors);
        }

        try {
            $message = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return Response::json(JsonRpc::error(null, JsonRpc::PARSE_ERROR, 'Parse error'), 400, $cors);
        }

        // ---- Protocol version header -----------------------------------------------------------
        $cfg = App::config()->get('protocol');
        $legacy = (array) $cfg['legacy'];
        $modern = (array) $cfg['modern'];
        $headerVersion = $request->header('mcp-protocol-version');
        if ($headerVersion !== null && !in_array($headerVersion, array_merge($legacy, $modern), true)) {
            return Response::json(JsonRpc::error(is_array($message) ? ($message['id'] ?? null) : null, JsonRpc::UNSUPPORTED_PROTOCOL_VERSION,
                'Unsupported protocol version', ['supported' => array_merge($modern, $legacy), 'requested' => $headerVersion]), 400, $cors);
        }

        $ctx = new AccessContext($token, App::roots(), $settings, $ip, $this->baseUrl($request, $guard));

        // ---- Batch (2025-03-26 only) -------------------------------------------------------------
        if (is_array($message) && array_is_list($message) && $message !== []) {
            if ($headerVersion !== null && $headerVersion !== '2025-03-26') {
                return Response::json(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'JSON-RPC batching is not supported in protocol ' . $headerVersion), 400, $cors);
            }
            $responses = [];
            foreach ($message as $item) {
                [$status, $resp] = $this->dispatch($item, $request, $ctx, $headerVersion ?? (string) $cfg['default_when_absent'], true);
                if ($resp !== null) {
                    $responses[] = $resp;
                }
            }
            return $responses === [] ? Response::empty(202, $cors) : Response::json($responses, 200, $cors + $rlHeaders);
        }

        [$status, $resp] = $this->dispatch($message, $request, $ctx, $headerVersion ?? (string) $cfg['default_when_absent'], false);
        if ($resp === null) {
            return Response::empty(202, $cors);
        }
        return Response::json($resp, $status, $cors + $rlHeaders);
    }

    /**
     * Process one JSON-RPC message.
     *
     * @return array{0:int,1:?array<string,mixed>} HTTP status and response (null for notifications)
     */
    private function dispatch(mixed $msg, Request $request, AccessContext $ctx, string $version, bool $inBatch): array
    {
        if (!is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0') {
            return [400, JsonRpc::error(is_array($msg) ? ($msg['id'] ?? null) : null, JsonRpc::INVALID_REQUEST, 'Invalid Request: expected a JSON-RPC 2.0 object')];
        }
        $hasId = array_key_exists('id', $msg);
        $id = $msg['id'] ?? null;
        if ($hasId && !is_string($id) && !is_int($id)) {
            return [400, JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Invalid Request: id must be a string or integer')];
        }

        // Responses from the client (we never send requests, but accept them politely).
        if (!isset($msg['method']) && (array_key_exists('result', $msg) || array_key_exists('error', $msg))) {
            return [202, null];
        }
        if (!isset($msg['method']) || !is_string($msg['method'])) {
            return [400, JsonRpc::error($id, JsonRpc::INVALID_REQUEST, 'Invalid Request: method missing')];
        }
        $method = $msg['method'];
        $params = $msg['params'] ?? [];
        if (!is_array($params)) {
            return [400, JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'params must be an object')];
        }

        // Notifications
        if (!$hasId) {
            return [202, null];
        }

        // ---- Modern (2026-07-28) per-request version ---------------------------------------------
        $cfg = App::config()->get('protocol');
        $isModern = false;
        $metaVersion = $params['_meta'][self::META_VERSION] ?? null;
        if (is_string($metaVersion) && $method !== 'initialize') {
            if (!in_array($metaVersion, (array) $cfg['modern'], true) && !in_array($metaVersion, (array) $cfg['legacy'], true)) {
                return [400, JsonRpc::error($id, JsonRpc::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version',
                    ['supported' => array_merge((array) $cfg['modern'], (array) $cfg['legacy']), 'requested' => $metaVersion])];
            }
            if (in_array($metaVersion, (array) $cfg['modern'], true)) {
                $isModern = true;
                $mismatch = $this->modernHeaderCheck($request, $metaVersion, $method, $params, $inBatch);
                if ($mismatch !== null) {
                    return [400, JsonRpc::error($id, JsonRpc::HEADER_MISMATCH, $mismatch)];
                }
                $version = $metaVersion;
            }
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => (object) [],
                'server/discover' => $this->discover(),
                'tools/list' => $this->toolsList($ctx, $version),
                'tools/call' => $this->toolsCall($params, $ctx, $version),
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'prompts/list' => ['prompts' => []],
                'logging/setLevel' => (object) [],
                default => null,
            };
        } catch (RpcException $e) {
            return [$e->httpStatus, JsonRpc::error($id, $e->getCode(), $e->getMessage(), $e->data)];
        } catch (\Throwable $e) {
            error_log('[mcp-gateway] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            return [500, JsonRpc::error($id, JsonRpc::INTERNAL_ERROR, 'Internal error')];
        }

        if ($result === null) {
            return [$isModern ? 404 : 200, JsonRpc::error($id, JsonRpc::METHOD_NOT_FOUND, 'Method not found: ' . $method)];
        }
        if ($isModern) {
            $result = (array) $result;
            $result['resultType'] = 'complete';
        }
        return [200, JsonRpc::result($id, $result)];
    }

    /** @param array<string,mixed> $params */
    private function modernHeaderCheck(Request $request, string $metaVersion, string $method, array $params, bool $inBatch): ?string
    {
        if ($inBatch) {
            return 'Batching is not supported in protocol ' . $metaVersion;
        }
        $hv = $request->header('mcp-protocol-version');
        if ($hv === null || $hv !== $metaVersion) {
            return 'Header mismatch: MCP-Protocol-Version header value \'' . ($hv ?? '') . '\' does not match body value \'' . $metaVersion . '\'';
        }
        $hm = $request->header('mcp-method');
        if ($hm === null || self::decodeHeader($hm) !== $method) {
            return 'Header mismatch: Mcp-Method header value \'' . ($hm ?? '') . '\' does not match body value \'' . $method . '\'';
        }
        if (in_array($method, ['tools/call', 'resources/read', 'prompts/get'], true)) {
            $bodyName = (string) ($params['name'] ?? $params['uri'] ?? '');
            $hn = $request->header('mcp-name');
            if ($hn === null || self::decodeHeader($hn) !== $bodyName) {
                return 'Header mismatch: Mcp-Name header value \'' . ($hn ?? '') . '\' does not match body value \'' . $bodyName . '\'';
            }
        }
        return null;
    }

    private static function decodeHeader(string $value): string
    {
        if (preg_match('/^=\?base64\?(.*)\?=$/', $value, $m)) {
            $d = base64_decode($m[1], true);
            return $d === false ? $value : $d;
        }
        return $value;
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function initialize(array $params): array
    {
        $legacy = (array) App::config()->get('protocol')['legacy'];
        $requested = $params['protocolVersion'] ?? null;
        if (!is_string($requested) || $requested === '') {
            throw new RpcException('Invalid params: protocolVersion is required', JsonRpc::INVALID_PARAMS, 200);
        }
        // Version negotiation: echo the client's version when supported, otherwise offer our latest.
        $version = in_array($requested, $legacy, true) ? $requested : $legacy[0];
        $info = ['name' => 'cpanel-mcp-gateway', 'version' => MCPGW_VERSION];
        if ($version >= '2025-06-18') {
            $info['title'] = 'CPanel MCP Gateway';
        }
        return [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => $info,
            'instructions' => $this->instructions(),
        ];
    }

    /** @return array<string,mixed> */
    private function discover(): array
    {
        $cfg = App::config()->get('protocol');
        return [
            'supportedVersions' => array_merge((array) $cfg['modern'], (array) $cfg['legacy']),
            'capabilities' => ['tools' => (object) []],
            'instructions' => $this->instructions(),
            '_meta' => [self::META_SERVER_INFO => ['name' => 'cpanel-mcp-gateway', 'title' => 'CPanel MCP Gateway', 'version' => MCPGW_VERSION]],
        ];
    }

    private function instructions(): string
    {
        return 'File and (optionally) restricted terminal access to a cPanel hosting account. '
            . 'Call list_roots first: every file tool takes a "root" (name from list_roots) and a "path" relative to that root. '
            . 'Paths cannot leave their root. Commands, if enabled, run without a shell from an allowlist.';
    }

    /** @return array<string,mixed> */
    private function toolsList(AccessContext $ctx, string $version): array
    {
        $tools = [];
        foreach ($this->registry()->visibleTo($ctx) as $tool) {
            $tools[] = $tool->definition($version);
        }
        return ['tools' => $tools];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function toolsCall(array $params, AccessContext $ctx, string $version): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name)) {
            throw new RpcException('Invalid params: name is required', JsonRpc::INVALID_PARAMS, 200);
        }
        $tool = $this->registry()->get($name);
        if ($tool === null || !($tool->visible)($ctx)) {
            throw new RpcException('Unknown tool: ' . $name, JsonRpc::INVALID_PARAMS, 200);
        }
        $args = $params['arguments'] ?? [];
        if (!is_array($args)) {
            throw new RpcException('Invalid params: arguments must be an object', JsonRpc::INVALID_PARAMS, 200);
        }

        $started = microtime(true);
        $errors = SchemaValidator::validate($args, $tool->inputSchema);
        $status = 'ok';
        if ($errors !== []) {
            $result = ToolResult::error('Invalid arguments: ' . implode('; ', $errors), 'invalid_arguments');
            $status = 'invalid';
        } else {
            try {
                $result = ($tool->handler)($args, $ctx);
                if ($result->isError) {
                    $status = 'error';
                }
            } catch (AccessDenied $e) {
                $result = ToolResult::error($e->getMessage(), 'access_denied');
                $status = 'denied';
            } catch (NotFound $e) {
                $result = ToolResult::error($e->getMessage(), 'not_found');
                $status = 'error';
            } catch (\InvalidArgumentException | \RuntimeException $e) {
                $result = ToolResult::error($e->getMessage(), 'failed');
                $status = 'error';
            } catch (\Throwable $e) {
                error_log('[mcp-gateway] tool ' . $name . ': ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
                $result = ToolResult::error('Internal error while running the tool', 'internal');
                $status = 'error';
            }
        }

        $readOnly = !empty($tool->annotations['readOnlyHint']);
        if (!$readOnly || $status !== 'ok' || !empty($ctx->settings['log_mcp_reads'])) {
            App::audit()->record('tool.' . $name, $status, [
                'token_id' => $ctx->tokenId(),
                'token_name' => $ctx->token['name'] ?? null,
                'ip' => $ctx->ip,
                'args' => $args,
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => $result->isError ? ($result->structured['error']['message'] ?? null) : null,
            ]);
        }
        return $result->toArray($version);
    }

    public function registry(): ToolRegistry
    {
        if ($this->registry === null) {
            $this->registry = new ToolRegistry();
            FilesystemTools::register($this->registry);
            TerminalTools::register($this->registry);
        }
        return $this->registry;
    }

    /** @param array<string,mixed> $settings */
    private function presentedToken(Request $request, array $settings): ?string
    {
        $auth = $request->header('authorization');
        if ($auth !== null && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $auth, $m)) {
            return $m[1];
        }
        if (!empty($settings['allow_url_token'])) {
            $t = $request->query('url_token');
            if ($t !== null && $t !== '') {
                return $t;
            }
        }
        return null;
    }

    /** @return array<string,string> */
    private function corsHeaders(Request $request, RequestGuard $guard): array
    {
        $origin = $request->header('origin');
        if ($origin === null || $origin === '' || $guard->checkOrigin($request) !== null) {
            return [];
        }
        return [
            'Access-Control-Allow-Origin' => $origin,
            'Vary' => 'Origin',
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, MCP-Protocol-Version, Mcp-Session-Id, Mcp-Method, Mcp-Name, Last-Event-ID',
            'Access-Control-Expose-Headers' => 'WWW-Authenticate, X-RateLimit-Limit, X-RateLimit-Remaining, Retry-After',
            'Access-Control-Max-Age' => '600',
        ];
    }

    private function baseUrl(Request $request, RequestGuard $guard): string
    {
        $scheme = $request->isHttps($guard->trustedProxies()) ? 'https' : 'http';
        return $scheme . '://' . $request->hostWithPort() . $request->basePath(0);
    }
}
