<?php

declare(strict_types=1);

namespace App\Filesystem;

final class ResolvedPath
{
    public function __construct(
        public readonly string $absolute,
        public readonly string $relative,
        public readonly string $rootPath,
        public readonly bool $exists,
        public readonly bool $isLink,
    ) {
    }

    public function display(): string
    {
        return $this->relative === '' ? '/' : $this->relative;
    }

    public function isRoot(): bool
    {
        return $this->relative === '';
    }
}
