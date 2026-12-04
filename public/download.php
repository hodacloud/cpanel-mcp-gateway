<?php

declare(strict_types=1);

/**
 * Single-use download links created by the download_file tool (mode "link").
 * The link is consumed on first use, then the file is re-validated against the token and root
 * permissions before it is streamed as an attachment.
 */

require dirname(__DIR__) . '/bootstrap.php';

use App\Authentication\TokenManager;
use App\Authorization\AccessContext;
use App\Authorization\Permission;
use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Filesystem\DownloadLinks;
use App\Filesystem\PathGuard;
use App\Security\RequestGuard;

$deny = static function (int $status, string $message): never {
    (new Response($status, ['Content-Type' => 'text/plain; charset=utf-8'], $message . "\n"))->send();
    exit;
};

try {
    if (!App::isInstalled()) {
        $deny(503, 'Not installed');
    }
    $request = Request::fromGlobals();
    $settings = App::settings()->all();
    $guard = new RequestGuard($settings);
    foreach ([$guard->checkHttps($request), $guard->checkHost($request), $guard->checkIp($request, 'ip_allowlist')] as $reason) {
        if ($reason !== null) {
            $deny(403, $reason);
        }
    }
    $link = (new DownloadLinks(App::store()))->consume((string) ($request->query('id') ?? ''));
    if ($link === null) {
        $deny(404, 'Link expired, already used or invalid');
    }
    $token = App::tokens()->find((string) $link['token_id']);
    if ($token === null || TokenManager::status($token) !== 'active') {
        $deny(403, 'Token no longer valid');
    }
    $ip = $request->ip($guard->trustedProxies());
    $ctx = new AccessContext($token, App::roots(), $settings, $ip);
    $root = $ctx->requireRoot((string) $link['root_id'], Permission::DOWNLOAD);
    $file = (new PathGuard(App::roots()->protectedPaths(), (array) $settings['denied_names']))->resolve($root, (string) $link['path']);
    if (!is_file($file->absolute)) {
        $deny(404, 'File not found');
    }
    if (!hash_equals((string) $link['sha256'], (string) hash_file('sha256', $file->absolute))) {
        $deny(409, 'File changed since the link was created');
    }
    App::audit()->record('download.link', 'ok', ['token_id' => $token['id'], 'ip' => $ip, 'root' => $root['name'], 'path' => $file->relative]);

    $name = basename($file->absolute);
    $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
    if (!headers_sent()) {
        foreach (Response::securityHeaders() as $h => $v) {
            header($h . ': ' . $v);
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($file->absolute));
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header("Content-Security-Policy: default-src 'none'; sandbox");
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    readfile($file->absolute);
} catch (\App\Filesystem\AccessDenied | \App\Filesystem\NotFound $e) {
    $deny(403, 'Access denied');
} catch (\Throwable $e) {
    error_log('[mcp-gateway] download: ' . $e->getMessage());
    $deny(500, 'Internal error');
}
