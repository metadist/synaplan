<?php

declare(strict_types=1);

namespace App\Service\Api;

/**
 * OpenAI Chat Completions fields that Synaplan hands on to the provider:
 * `stop`, `seed`, the two penalties, `response_format` and `user`.
 *
 * {@see OpenAiChatRequestRules::acceptedFields()} has checked their types
 * before this object is built, so reading them here never casts.
 */
final readonly class OpenAiChatPassThrough
{
    /**
     * @param list<string>              $stop
     * @param array<string, mixed>|null $responseFormat
     */
    public function __construct(
        public array $stop = [],
        public ?int $seed = null,
        public ?float $presencePenalty = null,
        public ?float $frequencyPenalty = null,
        public ?array $responseFormat = null,
        public ?string $user = null,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function fromBody(array $body): self
    {
        $stop = $body['stop'] ?? null;
        $format = $body['response_format'] ?? null;
        $user = $body['user'] ?? null;

        return new self(
            stop: array_values(array_filter(\is_string($stop) ? [$stop] : (\is_array($stop) ? $stop : []), static fn (mixed $s): bool => \is_string($s) && '' !== $s)),
            seed: self::integer($body['seed'] ?? null),
            presencePenalty: self::number($body['presence_penalty'] ?? null),
            frequencyPenalty: self::number($body['frequency_penalty'] ?? null),
            responseFormat: \is_array($format) && 'text' !== ($format['type'] ?? null) ? $format : null,
            user: \is_string($user) && '' !== trim($user) ? $user : null,
        );
    }

    private static function integer(mixed $value): ?int
    {
        if (\is_int($value)) {
            return $value;
        }

        return \is_float($value) ? (int) $value : null;
    }

    private static function number(mixed $value): ?float
    {
        return \is_int($value) || \is_float($value) ? (float) $value : null;
    }
}
