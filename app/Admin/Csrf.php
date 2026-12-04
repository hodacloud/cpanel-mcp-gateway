<?php

declare(strict_types=1);

namespace App\Admin;

/** Synchronizer-token CSRF protection for every state-changing admin/installer form. */
final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(self::token(), ENT_QUOTES) . '">';
    }

    public static function valid(?string $submitted): bool
    {
        return is_string($submitted) && !empty($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $submitted);
    }
}
