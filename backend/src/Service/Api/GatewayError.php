<?php

declare(strict_types=1);

namespace App\Service\Api;

/**
 * A failure as an API client may see it: a status, an OpenAI error type and
 * code, and a message that names no internal detail. Built by
 * {@see GatewayErrorMapper}.
 */
final readonly class GatewayError
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public string $type,
        public string $code,
        public string $message,
        public array $headers = [],
    ) {
    }

    /**
     * The OpenAI envelope: `{error: {message, type, param, code}}`.
     *
     * @return array{error: array{message: string, type: string, param: null, code: string}}
     */
    public function openAiBody(): array
    {
        return ['error' => [
            'message' => $this->message,
            'type' => $this->type,
            'param' => null,
            'code' => $this->code,
        ]];
    }

    /**
     * The error type Anthropic clients branch on. A provider that refused
     * Synaplan's provider key is an `api_error`: answering
     * `authentication_error` would tell the client its own key is bad.
     */
    public function anthropicType(): string
    {
        return match (true) {
            429 === $this->status => 'rate_limit_error',
            403 === $this->status => 'permission_error',
            404 === $this->status => 'not_found_error',
            $this->status >= 400 && $this->status < 500 => 'invalid_request_error',
            default => 'api_error',
        };
    }
}
