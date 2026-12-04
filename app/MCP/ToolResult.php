<?php

declare(strict_types=1);

namespace App\MCP;

/**
 * Result of tools/call. Tool failures are reported as results with isError=true
 * (MCP spec), not as JSON-RPC errors, so the model can see and react to them.
 */
final class ToolResult
{
    /**
     * @param list<array<string,mixed>> $content
     * @param array<string,mixed>|null $structured
     */
    public function __construct(public array $content, public ?array $structured = null, public bool $isError = false)
    {
    }

    /** @param array<string,mixed> $data */
    public static function data(array $data, ?string $summary = null): self
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $content = [];
        if ($summary !== null) {
            $content[] = ['type' => 'text', 'text' => $summary];
        }
        $content[] = ['type' => 'text', 'text' => (string) $json];
        return new self($content, $data);
    }

    public static function text(string $text, ?array $structured = null): self
    {
        return new self([['type' => 'text', 'text' => $text]], $structured);
    }

    public static function error(string $message, string $code = 'error'): self
    {
        return new self([['type' => 'text', 'text' => 'Error: ' . $message]], ['error' => ['code' => $code, 'message' => $message]], true);
    }

    /** @return array<string,mixed> */
    public function toArray(string $protocolVersion): array
    {
        $out = ['content' => $this->content, 'isError' => $this->isError];
        if ($this->structured !== null && $protocolVersion >= '2025-06-18') {
            $out['structuredContent'] = $this->structured;
        }
        return $out;
    }
}
