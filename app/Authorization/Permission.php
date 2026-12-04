<?php

declare(strict_types=1);

namespace App\Authorization;

/**
 * Per-root permission names. A token's effective permission on a root is the intersection of
 * what the root allows (root settings) and what the token was granted.
 */
final class Permission
{
    public const READ = 'read';
    public const WRITE = 'write';
    public const UPLOAD = 'upload';
    public const DOWNLOAD = 'download';
    public const DELETE = 'delete';
    public const EXECUTE = 'execute';

    public const ALL = [self::READ, self::WRITE, self::UPLOAD, self::DOWNLOAD, self::DELETE, self::EXECUTE];

    /** @param mixed $list @return list<string> */
    public static function normalize(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $p) {
            if (is_string($p) && in_array($p, self::ALL, true) && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }
}
