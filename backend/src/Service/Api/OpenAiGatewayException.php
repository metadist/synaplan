<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\Iam\Policy\ModelNotAllowedException;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * A refusal on the OpenAI-compatible gateway, rendered in the OpenAI error
 * shape (`{error: {message, type, param, code}}`) by {@see toResponse()}.
 */
final class OpenAiGatewayException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $type,
        public readonly string $errorCode,
        public readonly int $httpStatus,
        public readonly ?string $param = null,
        /** @var array<string, string> */
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function invalid(string $message, string $errorCode): self
    {
        return new self($message, 'invalid_request_error', $errorCode, 400);
    }

    public static function modelNotFound(?string $model, string $capabilityLabel): self
    {
        return new self(
            null !== $model
                ? sprintf('The model `%s` does not exist or is not available.', $model)
                : sprintf('No model specified and no default %s model is configured.', $capabilityLabel),
            'invalid_request_error',
            'model_not_found',
            404,
            'model',
        );
    }

    public static function modelNotAllowed(ModelNotAllowedException $e): self
    {
        return new self($e->getMessage(), 'invalid_request_error', $e->errorCode(), 403, 'model');
    }

    /** For a coding client where the administrator did not switch Claude on. */
    public static function claudeNotForCodingClients(): self
    {
        return new self('Claude models are not switched on for coding clients here. Choose another model.', 'invalid_request_error', 'model_not_allowed', 403, 'model');
    }

    /** For a key that covers the models only ({@see \App\Security\ModelsOnlyKey}). */
    public static function insufficientScope(): self
    {
        return new self('This API key covers the models only. Assistants and synaplan_tools need a key with API access.', 'invalid_request_error', 'insufficient_scope', 403);
    }

    public static function rateLimited(?RateLimitExceededException $e = null): self
    {
        return new self('Rate limit exceeded', 'rate_limit_error', 'rate_limit_exceeded', 429, null, $e?->headers() ?? []);
    }

    public static function budgetExhausted(): self
    {
        return new self(BudgetExhaustedException::MESSAGE, 'insufficient_quota', 'insufficient_quota', 429);
    }

    public static function upstream(string $what): self
    {
        return new self(sprintf('The %s provider did not return a result. Try again later.', $what), 'server_error', 'upstream_error', 502);
    }

    public function toResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'message' => $this->getMessage(),
                'type' => $this->type,
                'param' => $this->param,
                'code' => $this->errorCode,
            ],
        ], $this->httpStatus, $this->headers);
    }
}
