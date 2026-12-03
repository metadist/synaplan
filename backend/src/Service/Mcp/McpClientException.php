<?php

declare(strict_types=1);

namespace App\Service\Mcp;

/**
 * Raised by {@see McpClient} for any expected outbound-MCP failure (blocked
 * target, timeout, HTTP error, malformed JSON-RPC, tool error). Callers turn
 * it into a graceful degradation (a failed node / a 4xx API response) — it
 * must never escape as a 500.
 */
class McpClientException extends \RuntimeException
{
    /** The JSON-RPC code of a server that refused the parameters of a call. */
    public const INVALID_PARAMS = -32602;

    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?int $httpStatus = null,
        public readonly ?int $rpcCode = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The server read the call and refused its arguments. A caller can
     * correct them, as after a tool error; nothing about the connection
     * is wrong.
     */
    public function refusedArguments(): bool
    {
        return self::INVALID_PARAMS === $this->rpcCode;
    }
}
