<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Translation lookup. Add a language by copying resources/lang/en.php to resources/lang/xx.php
 * and selecting it with the "locale" setting. Missing keys fall back to English, then to the key.
 */
final class Lang
{
    /** @var array<string,array<string,string>> */
    private static array $loaded = [];
    private static string $locale = 'en';

    public static function setLocale(string $locale): void
    {
        if (preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', $locale)) {
            self::$locale = $locale;
        }
    }

    public static function locale(): string
    {
        return self::$locale;
    }

    /** @param array<string,scalar> $replace */
    public static function get(string $key, array $replace = []): string
    {
        $text = self::table(self::$locale)[$key] ?? self::table('en')[$key] ?? $key;
        foreach ($replace as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }
        return $text;
    }

    /** @return array<string,string> */
    private static function table(string $locale): array
    {
        if (!isset(self::$loaded[$locale])) {
            $file = MCPGW_ROOT . '/resources/lang/' . $locale . '.php';
            $data = is_file($file) ? include $file : [];
            self::$loaded[$locale] = is_array($data) ? $data : [];
        }
        return self::$loaded[$locale];
    }
}
