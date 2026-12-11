<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\Service\Api\InvalidRequestField;
use App\Service\Api\RequestFields;

/**
 * Field rules of POST /v1/messages, matching what the Anthropic API itself
 * accepts. Unknown keys pass through untouched (decision D7). The message
 * count is not capped: long agent sessions are legitimate, and the body cap
 * bounds the size.
 */
final class MessagesRequestRules
{
    private const MAX_OUTPUT_TOKENS = 10_000_000;

    private const MIN_THINKING_BUDGET = 1024;

    /**
     * With interleaved thinking the budget covers every thinking block of a
     * turn, so Anthropic lets it exceed `max_tokens`.
     */
    private const INTERLEAVED_THINKING_BETA = 'interleaved-thinking-';

    private function __construct()
    {
    }

    /**
     * Null when the body may go on, otherwise the sentence for a 400.
     *
     * @param array<string, mixed> $body
     * @param string|null          $anthropicBeta the request's `anthropic-beta` header
     */
    public static function refusal(array $body, ?string $anthropicBeta = null): ?string
    {
        if (!\is_array($body['messages'] ?? null) || [] === $body['messages']) {
            return 'messages is required and must be a non-empty array.';
        }
        if (!isset($body['max_tokens'])) {
            return 'max_tokens is required.';
        }

        try {
            $maxTokens = (int) RequestFields::integer($body, 'max_tokens', 1, self::MAX_OUTPUT_TOKENS);
            RequestFields::number($body, 'temperature', 0, 1);
            RequestFields::number($body, 'top_p', 0, 1);
            RequestFields::integer($body, 'top_k', 0, 100_000);
            RequestFields::boolean($body, 'stream');
            self::thinking($body['thinking'] ?? null, $maxTokens, self::interleaved($anthropicBeta));
        } catch (InvalidRequestField $e) {
            return $e->getMessage();
        }

        return null;
    }

    private static function thinking(mixed $thinking, int $maxTokens, bool $interleaved): void
    {
        if (null === $thinking) {
            return;
        }
        if (!\is_array($thinking)) {
            throw new InvalidRequestField('thinking', 'thinking must be an object.');
        }
        $budget = RequestFields::nested(
            'thinking',
            static fn (): ?int => RequestFields::integer($thinking, 'budget_tokens', self::MIN_THINKING_BUDGET, self::MAX_OUTPUT_TOKENS),
        );
        if (null !== $budget && !$interleaved && $budget >= $maxTokens) {
            throw new InvalidRequestField('thinking.budget_tokens', 'thinking.budget_tokens must be less than max_tokens.');
        }
    }

    private static function interleaved(?string $anthropicBeta): bool
    {
        foreach (explode(',', strtolower((string) $anthropicBeta)) as $beta) {
            if (str_starts_with(trim($beta), self::INTERLEAVED_THINKING_BETA)) {
                return true;
            }
        }

        return false;
    }
}
