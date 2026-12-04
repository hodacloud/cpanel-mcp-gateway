<?php

declare(strict_types=1);

namespace App\Storage;

use PDO;

/**
 * SQLite backend (preferred when pdo_sqlite is available).
 * Every record is a JSON document in table "records". Prepared statements only.
 */
final class SqliteStore implements StoreInterface
{
    private PDO $pdo;

    public function __construct(string $file)
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $isNew = !is_file($file);
        $this->pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $this->pdo->exec('PRAGMA busy_timeout = 10000');
        $this->pdo->exec('PRAGMA journal_mode = DELETE');
        $this->pdo->exec('PRAGMA synchronous = FULL');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS records (
            collection TEXT NOT NULL,
            id TEXT NOT NULL,
            data TEXT NOT NULL,
            updated_at INTEGER NOT NULL,
            PRIMARY KEY (collection, id)
        )');
        if ($isNew) {
            @chmod($file, 0600);
        }
    }

    public function driver(): string
    {
        return 'sqlite';
    }

    public function all(string $collection): array
    {
        $stmt = $this->pdo->prepare('SELECT id, data FROM records WHERE collection = ? ORDER BY rowid');
        $stmt->execute([$collection]);
        $out = [];
        foreach ($stmt as $row) {
            $out[(string) $row['id']] = json_decode((string) $row['data'], true, 512, JSON_THROW_ON_ERROR);
        }
        return $out;
    }

    public function get(string $collection, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT data FROM records WHERE collection = ? AND id = ?');
        $stmt->execute([$collection, $id]);
        $data = $stmt->fetchColumn();
        return $data === false ? null : json_decode((string) $data, true, 512, JSON_THROW_ON_ERROR);
    }

    public function put(string $collection, string $id, array $record): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO records (collection, id, data, updated_at) VALUES (?, ?, ?, ?)
            ON CONFLICT(collection, id) DO UPDATE SET data = excluded.data, updated_at = excluded.updated_at');
        $stmt->execute([$collection, $id, $this->encode($record), time()]);
    }

    public function delete(string $collection, string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM records WHERE collection = ? AND id = ?');
        $stmt->execute([$collection, $id]);
        return $stmt->rowCount() > 0;
    }

    public function update(string $collection, callable $mutator): void
    {
        // BEGIN IMMEDIATE takes the write lock up front so concurrent read-modify-write cycles serialize.
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $before = $this->all($collection);
            $after = $mutator($before);
            foreach ($before as $id => $_) {
                if (!array_key_exists($id, $after)) {
                    $this->delete($collection, (string) $id);
                }
            }
            foreach ($after as $id => $record) {
                if (!array_key_exists($id, $before) || $before[$id] !== $record) {
                    $this->put($collection, (string) $id, $record);
                }
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @param array<string,mixed> $record */
    private function encode(array $record): string
    {
        return json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
