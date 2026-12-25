<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\Service\Usage\LongContextTier;

/**
 * Token usage extracted from an Anthropic Messages API response (or synthesized
 * by a non-Anthropic translator into the same shape).
 *
 * Field mapping into {@see \App\Service\Usage\CostCalculationService::calculateCost()}:
 *   cachedTokens          = cache_read_input_tokens
 *   cacheCreationTokens   = cache_creation_input_tokens (TOTAL, both TTLs)
 *   cacheCreation1hTokens = cache_creation.ephemeral_1h_input_tokens (subset of the above)
 *   promptTokens          = input_tokens + cache_read + cache_creation
 *
 * `input_tokens` therefore never holds a token the cache fields count. A
 * translator whose upstream reports one prompt total builds the usage with
 * {@see fromInclusivePrompt()}.
 *
 * Anthropic bills 1-hour cache writes (opt-in via a `cache_control` block with
 * `"ttl": "1h"`) at 2x the base input price, versus 1.25x for the default
 * 5-minute TTL. The `usage.cache_creation` object breaks the aggregate down by
 * TTL so both rates can be billed correctly instead of assuming everything is
 * 5-minute (see docs: https://platform.claude.com/docs/en/build-with-claude/prompt-caching).
 */
final readonly class MessagesUsage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheCreationTokens = 0,
        public int $cacheReadTokens = 0,
        public ?string $stopReason = null,
        // Appended after the original 5 params (rather than inserted next to
        // cacheCreationTokens) so existing POSITIONAL constructor calls —
        // e.g. `new MessagesUsage(10, 5, 0, 0, 'tool_use')` in tests — keep
        // binding to the same parameters instead of silently shifting.
        public int $cacheCreation1hTokens = 0,
        // Set on a sum over several requests only: the prompt tokens of the
        // largest of them. Zero means this usage is one request. The
        // long-context rates are judged on that request, not on the sum
        // ({@see LongContextTier}).
        public int $largestPromptTokens = 0,
    ) {
    }

    /** Input, cache reads and cache writes: the prompt the provider counted. */
    public function promptTokens(): int
    {
        return $this->inputTokens + $this->cacheCreationTokens + $this->cacheReadTokens;
    }

    /** The prompt of the largest single request in this usage. */
    public function largestPrompt(): int
    {
        return $this->largestPromptTokens > 0 ? $this->largestPromptTokens : $this->promptTokens();
    }

    /**
     * Shape expected by RateLimitService::recordUsage metadata['usage'].
     *
     * @return array{
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     total_tokens: int,
     *     cached_tokens: int,
     *     cache_creation_tokens: int,
     *     cache_creation_1h_tokens: int,
     *     largest_prompt_tokens?: int
     * }
     */
    public function toRateLimitUsage(): array
    {
        $prompt = $this->promptTokens();
        $usage = [
            'prompt_tokens' => $prompt,
            'completion_tokens' => $this->outputTokens,
            'total_tokens' => $prompt + $this->outputTokens,
            'cached_tokens' => $this->cacheReadTokens,
            'cache_creation_tokens' => $this->cacheCreationTokens,
            'cache_creation_1h_tokens' => $this->cacheCreation1hTokens,
        ];
        if ($this->largestPromptTokens > 0) {
            $usage[LongContextTier::USAGE_KEY] = $this->largestPromptTokens;
        }

        return $usage;
    }

    /**
     * @param array<string, mixed> $usage Anthropic usage object
     */
    public static function fromAnthropicUsage(array $usage, ?string $stopReason = null): self
    {
        return new self(
            inputTokens: (int) ($usage['input_tokens'] ?? 0),
            outputTokens: (int) ($usage['output_tokens'] ?? 0),
            cacheCreationTokens: (int) ($usage['cache_creation_input_tokens'] ?? 0),
            cacheCreation1hTokens: self::extractCacheCreation1hTokens($usage),
            cacheReadTokens: (int) ($usage['cache_read_input_tokens'] ?? 0),
            stopReason: $stopReason,
        );
    }

    /**
     * Usage of an upstream that counts the tokens it read from its cache, and
     * the ones it wrote to it, inside its prompt count, as OpenAI and Google
     * do. Anthropic's `input_tokens` leaves both out and
     * {@see toRateLimitUsage()} adds them back, so they are taken out here.
     * Left in, a cached token was billed twice: at the input rate and at the
     * cache rate.
     */
    public static function fromInclusivePrompt(
        int $promptTokens,
        int $outputTokens,
        int $cacheReadTokens,
        ?string $stopReason = null,
        int $cacheCreationTokens = 0,
    ): self {
        $prompt = max(0, $promptTokens);
        $read = min(max(0, $cacheReadTokens), $prompt);
        $written = min(max(0, $cacheCreationTokens), $prompt - $read);

        return new self(
            inputTokens: $prompt - $read - $written,
            outputTokens: $outputTokens,
            cacheCreationTokens: $written,
            cacheReadTokens: $read,
            stopReason: $stopReason,
        );
    }

    /**
     * The `usage` object of a Messages response.
     *
     * @return array{input_tokens: int, output_tokens: int, cache_creation_input_tokens: int, cache_read_input_tokens: int}
     */
    public function toAnthropicUsage(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'cache_creation_input_tokens' => $this->cacheCreationTokens,
            'cache_read_input_tokens' => $this->cacheReadTokens,
        ];
    }

    /**
     * The `usage` of the `message_delta` that closes a stream translated from
     * another upstream (#4141).
     *
     * Such a stream sends `message_start` before the upstream has told its
     * prompt tokens, with `input_tokens: 0`. The closing event is the place
     * left to name them: the Messages stream format allows the cumulative
     * input and cache counts there, and a client that adds up the usage of a
     * stream takes them from it. An upstream that told no prompt count keeps
     * the event as it was, with the output alone.
     *
     * @return array{output_tokens: int, input_tokens?: int, cache_creation_input_tokens?: int, cache_read_input_tokens?: int}
     */
    public function closingStreamUsage(): array
    {
        if (0 === $this->inputTokens + $this->cacheCreationTokens + $this->cacheReadTokens) {
            return ['output_tokens' => $this->outputTokens];
        }

        return $this->toAnthropicUsage();
    }

    /**
     * Pulls the 1-hour-TTL slice out of Anthropic's `cache_creation` breakdown
     * object, e.g. `{"ephemeral_5m_input_tokens": 148, "ephemeral_1h_input_tokens": 100}`.
     * Shared by every call site that hand-parses a raw usage array (SSE
     * `message_start` events don't go through fromAnthropicUsage()).
     *
     * @param array<string, mixed> $usage Anthropic usage object
     */
    public static function extractCacheCreation1hTokens(array $usage): int
    {
        $breakdown = $usage['cache_creation'] ?? null;

        return \is_array($breakdown) ? (int) ($breakdown['ephemeral_1h_input_tokens'] ?? 0) : 0;
    }

    /**
     * A finished stream is billable even when the only tokens are cache
     * reads or writes. Input and output can both be zero on a cache hit;
     * dropping that row hid the call from the usage log. A stop reason with
     * no token fields still records, and the usage service estimates from
     * the text.
     */
    public function shouldMeter(): bool
    {
        return $this->inputTokens > 0
            || $this->outputTokens > 0
            || $this->cacheCreationTokens > 0
            || $this->cacheReadTokens > 0
            || null !== $this->stopReason;
    }

    public function withStopReason(?string $stopReason): self
    {
        return new self(
            inputTokens: $this->inputTokens,
            outputTokens: $this->outputTokens,
            cacheCreationTokens: $this->cacheCreationTokens,
            cacheReadTokens: $this->cacheReadTokens,
            stopReason: $stopReason,
            cacheCreation1hTokens: $this->cacheCreation1hTokens,
            largestPromptTokens: $this->largestPromptTokens,
        );
    }
}
