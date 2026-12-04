<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * Tiny document store: named collections of records (arrays) keyed by string id.
 * Data volumes are small (tokens, roots, settings, terminal jobs), so a collection
 * is always read and written as a whole under an exclusive lock.
 */
interface StoreInterface
{
    /** @return array<string,array<string,mixed>> */
    public function all(string $collection): array;

    /** @return array<string,mixed>|null */
    public function get(string $collection, string $id): ?array;

    /** @param array<string,mixed> $record */
    public function put(string $collection, string $id, array $record): void;

    public function delete(string $collection, string $id): bool;

    /**
     * Atomic read-modify-write of a whole collection.
     *
     * @param callable(array<string,array<string,mixed>>):array<string,array<string,mixed>> $mutator
     */
    public function update(string $collection, callable $mutator): void;

    public function driver(): string;
}
