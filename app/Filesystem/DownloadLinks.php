<?php

declare(strict_types=1);

namespace App\Filesystem;

use App\Storage\StoreInterface;

/**
 * Short-lived, single-use download links created by download_file (mode "link").
 * The link id is 256 bits of randomness; it expires after 5 minutes and is deleted on first use.
 * The file is re-validated through PathGuard and the token's permissions when the link is used.
 */
final class DownloadLinks
{
    private const COLLECTION = 'downloads';
    public const TTL = 300;

    public function __construct(private StoreInterface $store)
    {
    }

    /** @return array<string,mixed> */
    public function create(string $rootId, string $relative, string $tokenId, string $sha256): array
    {
        $id = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $key = hash('sha256', $id);
        $record = ['root_id' => $rootId, 'path' => $relative, 'token_id' => $tokenId, 'sha256' => $sha256, 'expires_at' => time() + self::TTL];
        $this->store->update(self::COLLECTION, static function (array $items) use ($key, $record): array {
            foreach ($items as $k => $item) {
                if ((int) ($item['expires_at'] ?? 0) < time()) {
                    unset($items[$k]);
                }
            }
            $items[$key] = $record;
            return $items;
        });
        return ['id' => $id] + $record;
    }

    /** Atomically fetch and delete a link. @return array<string,mixed>|null */
    public function consume(string $id): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_\-]{40,50}$/', $id)) {
            return null;
        }
        $key = hash('sha256', $id);
        $found = null;
        $this->store->update(self::COLLECTION, static function (array $items) use ($key, &$found): array {
            if (isset($items[$key])) {
                $found = $items[$key];
                unset($items[$key]);
            }
            return $items;
        });
        if ($found === null || (int) $found['expires_at'] < time()) {
            return null;
        }
        return $found;
    }
}
