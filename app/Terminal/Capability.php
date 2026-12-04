<?php

declare(strict_types=1);

namespace App\Terminal;

/**
 * Detects whether this host lets PHP start processes at all.
 * Shared hosts frequently disable these functions; the Terminal then switches itself off.
 */
final class Capability
{
    /** Functions the Terminal needs. proc_open with an argv array never invokes a shell. */
    public const REQUIRED = ['proc_open', 'proc_close', 'proc_get_status', 'proc_terminate', 'stream_select'];

    /** Other execution functions, reported for information only (the gateway never calls them). */
    public const INFORMATIONAL = ['exec', 'shell_exec', 'system', 'passthru', 'popen', 'pcntl_exec', 'putenv'];

    /** @return list<string> */
    public static function disabledFunctions(): array
    {
        $list = array_merge(
            explode(',', (string) ini_get('disable_functions')),
            explode(',', (string) ini_get('suhosin.executor.func.blacklist'))
        );
        return array_values(array_unique(array_filter(array_map(static fn ($f) => strtolower(trim($f)), $list))));
    }

    public static function functionUsable(string $fn): bool
    {
        return function_exists($fn) && !in_array(strtolower($fn), self::disabledFunctions(), true);
    }

    /** @return array<string,bool> */
    public static function report(): array
    {
        $out = [];
        foreach (array_merge(self::REQUIRED, self::INFORMATIONAL) as $fn) {
            $out[$fn] = self::functionUsable($fn);
        }
        return $out;
    }

    /** @return list<string> missing required functions */
    public static function missing(): array
    {
        return array_values(array_filter(self::REQUIRED, static fn ($fn) => !self::functionUsable($fn)));
    }

    public static function available(): bool
    {
        return self::missing() === [];
    }

    /** Effective state: enabled by the admin AND supported by the host. */
    public static function active(array $settings): bool
    {
        return !empty($settings['terminal_enabled']) && self::available();
    }
}
