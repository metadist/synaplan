<?php

declare(strict_types=1);

namespace App\Service\Research\Run;

/** A research request the caller can correct, with a sentence and the field. */
final class ResearchRejected extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly ?string $field,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * @return array{error: array{code: string, field: string|null, message: string, type: string, param: string|null}}
     */
    public function body(): array
    {
        return self::envelope($this->status, $this->errorCode, $this->field, $this->getMessage());
    }

    /**
     * The research error shape. `code`, `field` and `message` are what the web
     * app reads; `type` and `param` make the same body an OpenAI error
     * envelope for clients of the /v1 routes.
     *
     * @return array{error: array{code: string, field: string|null, message: string, type: string, param: string|null}}
     */
    public static function envelope(int $status, string $code, ?string $field, string $message): array
    {
        return [
            'error' => [
                'code' => $code,
                'field' => $field,
                'message' => $message,
                'type' => match (true) {
                    429 === $status && 'insufficient_quota' === $code => 'insufficient_quota',
                    429 === $status => 'rate_limit_error',
                    $status >= 500 => 'server_error',
                    default => 'invalid_request_error',
                },
                'param' => $field,
            ],
        ];
    }
}
