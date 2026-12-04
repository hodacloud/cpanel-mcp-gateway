<?php

declare(strict_types=1);

namespace App\MCP;

/** A JSON-RPC protocol error to return to the client. */
final class RpcException extends \RuntimeException
{
    public function __construct(string $message, int $code, public readonly int $httpStatus = 200, public readonly mixed $data = null)
    {
        parent::__construct($message, $code);
    }
}
