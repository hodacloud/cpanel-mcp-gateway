<?php

// Router for "php -S" that mimics public/.htaccess (development and integration tests only).

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$public = getenv('MCPGW_PUBLIC_DIR') ?: dirname(__DIR__, 2) . '/public';

if (preg_match('#^/mcp/?$#', $uri)) {
    $_SERVER['SCRIPT_NAME'] = '/mcp.php';
    require $public . '/mcp.php';
    return true;
}
if (preg_match('#^/mcp/([A-Za-z0-9_-]{20,200})/?$#', $uri, $m)) {
    $_GET['url_token'] = $m[1];
    $_SERVER['SCRIPT_NAME'] = '/mcp.php';
    require $public . '/mcp.php';
    return true;
}
if (preg_match('#^/(admin|installer)/?$#', $uri, $m)) {
    if (!is_file($public . '/' . $m[1] . '/index.php')) {
        http_response_code(404);
        echo 'Not Found';
        return true;
    }
    $_SERVER['SCRIPT_NAME'] = '/' . $m[1] . '/index.php';
    require $public . '/' . $m[1] . '/index.php';
    return true;
}
if ($uri === '/install' || $uri === '/install/') {
    $_SERVER['SCRIPT_NAME'] = '/installer/index.php';
    require $public . '/installer/index.php';
    return true;
}
return false; // let the built-in server serve real files under public/
