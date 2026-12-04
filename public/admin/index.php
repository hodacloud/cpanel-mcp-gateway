<?php

declare(strict_types=1);

/** Admin panel entry point: https://your-domain/admin/ */

require dirname(__DIR__, 2) . '/bootstrap.php';

use App\Admin\AdminController;
use App\Core\Request;
use App\Core\Response;

try {
    (new AdminController(Request::fromGlobals()))->handle()->send();
} catch (\Throwable $e) {
    error_log('[mcp-gateway] admin: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    (new Response(500, ['Content-Type' => 'text/plain; charset=utf-8'], "Internal error. Details were written to storage/logs/php-error.log.\n"))->send();
}
