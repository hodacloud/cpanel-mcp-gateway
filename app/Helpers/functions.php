<?php

declare(strict_types=1);

use App\Helpers\Lang;

if (!function_exists('e')) {
    /** HTML-escape for output in templates (XSS protection). */
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('__')) {
    /** Translate a UI string. Strings live in resources/lang/{locale}.php. */
    function __(string $key, array $replace = []): string
    {
        return Lang::get($key, $replace);
    }
}
