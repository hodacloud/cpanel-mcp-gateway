<?php

declare(strict_types=1);

/**
 * Landing page. Sends visitors to the installer (before installation) or shows a minimal status page.
 * Deliberately reveals nothing about the server.
 */

require dirname(__DIR__) . '/bootstrap.php';

use App\Core\App;
use App\Core\Request;
use App\Core\Response;

$request = Request::fromGlobals();
$base = $request->basePath(0);

if (!App::isInstalled()) {
    (new Response(302, ['Location' => $base . '/installer/']))->send();
    exit;
}

$html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<meta name="robots" content="noindex, nofollow"><title>MCP Gateway</title>'
    . '<link rel="stylesheet" href="' . e($base) . '/assets/app.css"></head><body class="center-page"><div class="card login-card">'
    . '<div class="brand big"><span class="logo">&#9670;</span> MCP Gateway</div>'
    . '<p>This server provides a Model Context Protocol endpoint for authorised clients.</p>'
    . '<p><a class="btn btn-primary" href="' . e($base) . '/admin/">Administrator login</a></p></div></body></html>';

(new Response(200, ['Content-Type' => 'text/html; charset=utf-8', 'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'none'"], $html))->send();
