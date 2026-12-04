<?php

declare(strict_types=1);

namespace App\Core;

use App\Authentication\TokenManager;
use App\Filesystem\RootManager;
use App\Logging\AuditLog;
use App\Storage\StoreFactory;
use App\Storage\StoreInterface;

/**
 * Small service locator. Everything is lazy so a request only loads what it uses.
 */
final class App
{
    private static ?Config $config = null;
    private static ?StoreInterface $store = null;
    private static ?Settings $settings = null;
    private static ?AuditLog $audit = null;
    private static ?TokenManager $tokens = null;
    private static ?RootManager $roots = null;
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        self::$config = Config::load(MCPGW_ROOT);

        $logDir = self::$config->storagePath() . '/logs';
        if (is_dir($logDir) && is_writable($logDir)) {
            ini_set('error_log', $logDir . '/php-error.log');
        }
        if (function_exists('date_default_timezone_get')) {
            date_default_timezone_set(@date_default_timezone_get() ?: 'UTC');
        }
    }

    /** Reset all singletons (used by tests and after the installer changes the configuration). */
    public static function reset(): void
    {
        self::$config = Config::load(MCPGW_ROOT);
        self::$store = null;
        self::$settings = null;
        self::$audit = null;
        self::$tokens = null;
        self::$roots = null;
    }

    public static function config(): Config
    {
        if (self::$config === null) {
            self::$config = Config::load(MCPGW_ROOT);
        }
        return self::$config;
    }

    public static function store(): StoreInterface
    {
        if (self::$store === null) {
            self::$store = StoreFactory::create(self::config());
        }
        return self::$store;
    }

    public static function settings(): Settings
    {
        if (self::$settings === null) {
            self::$settings = new Settings(self::store(), self::config()->get('defaults', []));
        }
        return self::$settings;
    }

    public static function audit(): AuditLog
    {
        if (self::$audit === null) {
            $s = self::settings();
            self::$audit = new AuditLog(
                self::config()->storagePath() . '/logs',
                (int) $s->get('audit_max_bytes'),
                (int) $s->get('audit_keep_files')
            );
        }
        return self::$audit;
    }

    public static function tokens(): TokenManager
    {
        if (self::$tokens === null) {
            self::$tokens = new TokenManager(self::store(), self::config()->appKey());
        }
        return self::$tokens;
    }

    public static function roots(): RootManager
    {
        if (self::$roots === null) {
            self::$roots = new RootManager(self::store(), self::config());
        }
        return self::$roots;
    }

    public static function isInstalled(): bool
    {
        return self::config()->isInstalled();
    }
}
