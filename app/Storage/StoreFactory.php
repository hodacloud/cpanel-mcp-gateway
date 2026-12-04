<?php

declare(strict_types=1);

namespace App\Storage;

use App\Core\Config;

final class StoreFactory
{
    public static function sqliteAvailable(): bool
    {
        return extension_loaded('pdo_sqlite') && in_array('sqlite', \PDO::getAvailableDrivers(), true);
    }

    public static function create(Config $config): StoreInterface
    {
        $dataDir = $config->storagePath() . '/data';
        $driver = (string) $config->get('storage_driver', 'auto');
        if ($driver === 'auto') {
            $driver = self::sqliteAvailable() ? 'sqlite' : 'json';
        }
        if ($driver === 'sqlite') {
            if (!self::sqliteAvailable()) {
                throw new \RuntimeException('storage_driver is "sqlite" but pdo_sqlite is not available');
            }
            return new SqliteStore($dataDir . '/gateway.sqlite');
        }
        return new JsonStore($dataDir);
    }
}
