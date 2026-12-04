<?php

declare(strict_types=1);

/**
 * MCP endpoint (Streamable HTTP). Reached as https://your-domain/mcp via public/.htaccess.
 */

require dirname(__DIR__) . '/bootstrap.php';

use App\Core\Request;
use App\Core\Response;
use App\MCP\JsonRpc;
use App\MCP\Server;

try {
    @set_time_limit(120);
    (new Server())->handle(Request::fromGlobals())->send();
} catch (\Throwable $e) {
    error_log('[mcp-gateway] fatal: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    Response::json(JsonRpc::error(null, JsonRpc::INTERNAL_ERROR, 'Internal error'), 500)->send();
}
