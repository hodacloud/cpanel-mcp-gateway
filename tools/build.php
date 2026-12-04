<?php

declare(strict_types=1);

/**
 * Builds the release ZIP for cPanel:  php tools/build.php
 *
 * Output: dist/cpanel-mcp-gateway-<version>.zip (+ .sha256)
 * The ZIP contains one top-level folder "cpanel-mcp-gateway/" and everything needed at runtime.
 * No Composer run is required on the host: the gateway has no third-party runtime dependencies
 * (vendor/ ships empty and is only used if you add packages yourself).
 */

$root = dirname(__DIR__);
require $root . '/bootstrap.php';

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "The zip extension is required to build the release.\n");
    exit(1);
}

$version = MCPGW_VERSION;
$dist = $root . '/dist';
@mkdir($dist, 0755, true);
$zipFile = $dist . '/cpanel-mcp-gateway-' . $version . '.zip';
@unlink($zipFile);

$include = ['.htaccess', 'bootstrap.php', 'composer.json', 'LICENSE', 'README.md', 'CHANGELOG.md', 'app', 'config', 'public', 'resources', 'storage', 'vendor', 'docs'];
$excludePatterns = [
    '#^config/local\.php$#',
    '#^storage/(data|logs|cache|sessions)/(?!\.htaccess$|\.gitkeep$).+#',
    '#^storage/sessions(/|$)#',
    '#(^|/)\.DS_Store$#',
    '#(^|/)Thumbs\.db$#',
    '#\.tmp$#',
];

$zip = new ZipArchive();
if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot create $zipFile\n");
    exit(1);
}

$prefix = 'cpanel-mcp-gateway/';
$count = 0;
$add = static function (string $rel) use ($zip, $root, $prefix, $excludePatterns, &$count): void {
    foreach ($excludePatterns as $p) {
        if (preg_match($p, $rel)) {
            return;
        }
    }
    $abs = $root . '/' . $rel;
    $zip->addFile($abs, $prefix . $rel);
    // Unix permissions: 0644 files (cPanel suPHP/LSAPI expect no group/other write)
    $zip->setExternalAttributesName($prefix . $rel, ZipArchive::OPSYS_UNIX, (0100644 << 16));
    $count++;
};

foreach ($include as $item) {
    $abs = $root . '/' . $item;
    if (is_file($abs)) {
        $add($item);
        continue;
    }
    if (!is_dir($abs)) {
        fwrite(STDERR, "Missing: $item\n");
        exit(1);
    }
    $zip->addEmptyDir($prefix . $item);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = $item . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($abs) + 1));
        if ($f->isDir()) {
            $skip = false;
            foreach ($excludePatterns as $p) {
                if (preg_match($p, $rel . '/')) {
                    $skip = true;
                }
            }
            if (!$skip) {
                $zip->addEmptyDir($prefix . $rel);
                $zip->setExternalAttributesName($prefix . $rel . '/', ZipArchive::OPSYS_UNIX, (040755 << 16));
            }
            continue;
        }
        $add($rel);
    }
}
$zip->close();

$hash = hash_file('sha256', $zipFile);
file_put_contents($zipFile . '.sha256', $hash . '  ' . basename($zipFile) . "\n");
printf("Built %s (%d files, %s bytes)\nSHA-256 %s\n", $zipFile, $count, number_format((int) filesize($zipFile)), $hash);
