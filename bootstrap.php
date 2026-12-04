<?php

declare(strict_types=1);

if (defined('MCPGW_ROOT')) {
    return; // already bootstrapped
}

/**
 * CPanel MCP Gateway bootstrap.
 *
 * Loaded by every web entry point (public/*.php) and by the test runner.
 * It registers the autoloader, hardens PHP error output and loads configuration.
 */

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CPanel MCP Gateway requires PHP 8.2 or newer. Current version: " . PHP_VERSION . "\n"
        . "Select a newer PHP version in cPanel > MultiPHP Manager (or Select PHP Version).\n";
    exit;
}

define('MCPGW_ROOT', __DIR__);
define('MCPGW_VERSION', '1.0.0');

// Never show internal PHP errors to clients. Errors are written to storage/logs/php-error.log.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = MCPGW_ROOT . '/app/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Optional Composer autoloader (the release ZIP does not need Composer, vendor/ ships prebuilt).
if (is_file(MCPGW_ROOT . '/vendor/autoload.php')) {
    require MCPGW_ROOT . '/vendor/autoload.php';
}

require MCPGW_ROOT . '/app/Helpers/functions.php';

\App\Core\App::boot();
