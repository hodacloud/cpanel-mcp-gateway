<?php

declare(strict_types=1);

namespace App\MCP;

final class JsonRpc
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    // Implementation-defined server errors (-32000 to -32099)
    public const UNAUTHORIZED = -32001;
    public const FORBIDDEN = -32003;
    public const RATE_LIMITED = -32029;
    public const NOT_INITIALIZED = -32002;

    // MCP 2026-07-28 transport errors
    public const HEADER_MISMATCH = -32020;
    public const UNSUPPORTED_PROTOCOL_VERSION = -32022;

    /** @return array<string,mixed> */
    public static function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string,mixed> */
    public static function error(mixed $id, int $code, string $message, mixed $data = null): array
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
    }
}
