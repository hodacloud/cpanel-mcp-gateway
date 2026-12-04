<?php

declare(strict_types=1);

/** Browser installer: https://your-domain/installer/  (locked after installation) */

require dirname(__DIR__, 2) . '/bootstrap.php';

use App\Core\Request;
use App\Core\Response;
use App\Installer\Installer;

try {
    @set_time_limit(120);
    (new Installer(Request::fromGlobals()))->handle()->send();
} catch (\Throwable $e) {
    error_log('[mcp-gateway] installer: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    (new Response(500, ['Content-Type' => 'text/plain; charset=utf-8'], "Installer error. Details were written to storage/logs/php-error.log.\n"))->send();
}
