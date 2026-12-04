<?php

declare(strict_types=1);

namespace App\MCP;

use App\Authorization\AccessContext;

/**
 * One MCP tool: metadata advertised by tools/list plus the handler run by tools/call.
 */
final class Tool
{
    /**
     * @param array<string,mixed> $inputSchema JSON Schema (draft 2020-12 compatible subset)
     * @param array<string,bool> $annotations  readOnlyHint, destructiveHint, idempotentHint, openWorldHint
     * @param \Closure(AccessContext):bool $visible decides whether the token can see/use the tool
     * @param \Closure(array<string,mixed>,AccessContext):ToolResult $handler
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $inputSchema,
        public readonly array $annotations,
        public readonly \Closure $visible,
        public readonly \Closure $handler,
        public readonly string $module = 'filesystem',
    ) {
    }

    /** @return array<string,mixed> */
    public function definition(string $protocolVersion): array
    {
        $def = [
            'name' => $this->name,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
        ];
        if ($protocolVersion >= '2025-06-18') {
            $def['title'] = $this->title;
        }
        $def['annotations'] = ['title' => $this->title] + $this->annotations;
        return $def;
    }
}
