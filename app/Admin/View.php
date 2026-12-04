<?php

declare(strict_types=1);

namespace App\Admin;

/**
 * Renders PHP templates from resources/views. All variables must be escaped with e() in templates.
 */
final class View
{
    /** @param array<string,mixed> $data */
    public static function render(string $template, array $data = []): string
    {
        $file = MCPGW_ROOT . '/resources/views/' . $template . '.php';
        if (!preg_match('#^[a-z0-9_/]+$#', $template) || !is_file($file)) {
            throw new \RuntimeException('View not found: ' . $template);
        }
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    /** @return array<string,string> */
    public static function headers(): array
    {
        return [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
                . "connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'",
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];
    }
}
