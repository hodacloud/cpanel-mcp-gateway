<?php

declare(strict_types=1);

namespace App\MCP;

use App\Authorization\AccessContext;

final class ToolRegistry
{
    /** @var array<string,Tool> */
    private array $tools = [];

    public function add(Tool $tool): void
    {
        $this->tools[$tool->name] = $tool;
    }

    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /** @return array<string,Tool> */
    public function all(): array
    {
        return $this->tools;
    }

    /** @return list<Tool> */
    public function visibleTo(AccessContext $ctx): array
    {
        $out = [];
        foreach ($this->tools as $tool) {
            if (($tool->visible)($ctx)) {
                $out[] = $tool;
            }
        }
        return $out;
    }
}
