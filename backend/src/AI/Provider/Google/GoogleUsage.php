<?php

declare(strict_types=1);

namespace App\AI\Provider\Google;

/**
 * Gemini `usageMetadata`, with thinking tokens billed as output.
 *
 * Google reports `thoughtsTokenCount` beside `candidatesTokenCount` and
 * charges both at the output rate. Cached prompt tokens stay in
 * `cachedContentTokenCount`, so the catalog cache price can discount them.
 * Tokens written to the cache are derived, see {@see writtenTokens()}.
 */
final class GoogleUsage
{
    /**
     * A Gemini 4 prompt is cached from this many input tokens on
     * (https://aistudio.google.com/docs/caching, read 2026-12-24).
     */
    public const GEMINI_4_CACHE_MIN_PROMPT_TOKENS = 4096;

    /**
     * @param array<string, mixed> $usageMetadata
     * @param string               $model         the model the request named; it decides whether tokens count as written
     *
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens: int, cache_creation_tokens: int}
     */
    public static function fromMetadata(array $usageMetadata, string $model = ''): array
    {
        $promptTokens = (int) ($usageMetadata['promptTokenCount'] ?? 0);
        $completionTokens = self::completionTokens($usageMetadata, 0);
        $cachedTokens = (int) ($usageMetadata['cachedContentTokenCount'] ?? 0);

        return [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'cached_tokens' => $cachedTokens,
            'cache_creation_tokens' => self::writtenTokens($model, $promptTokens, $cachedTokens),
        ];
    }

    /**
     * Prompt tokens a request wrote to Google's cache.
     *
     * Google bills them on Gemini 4 at 1.25 times the input rate from
     * 2027-01-12 on; the rate and the date are in
     * {@see \App\Model\ScheduledPriceSteps}. It names no usage field for
     * them: its pricing and caching pages do not, and a response of
     * 2026-12-24 carries none. So the count is derived. Caching is on for
     * every request we send, and a request writes what it did not read, from
     * the minimum prompt size on. That is the most Google can bill as
     * written. Once the usage names a count, read it here instead.
     *
     * Gemini 3 and earlier models count nothing: Google does not charge
     * their writes.
     */
    public static function writtenTokens(string $model, int $promptTokens, int $cachedTokens): int
    {
        if (!Gemini4Models::usesThinkingLevel($model) || $promptTokens < self::GEMINI_4_CACHE_MIN_PROMPT_TOKENS) {
            return 0;
        }

        return max(0, $promptTokens - max(0, $cachedTokens));
    }

    /**
     * Fold one stream chunk into the running totals.
     *
     * A chunk that omits a field keeps the previous value. When the chunk
     * reports candidates, output is candidates plus thoughts (thoughts default
     * to 0). Thoughts without a fresh candidate count are added to the
     * previous output.
     *
     * @return array{0: int, 1: int, 2: int} prompt, completion, cached
     */
    public static function running(mixed $usageMetadata, int $promptTokens, int $completionTokens, int $cachedTokens): array
    {
        if (!\is_array($usageMetadata)) {
            return [$promptTokens, $completionTokens, $cachedTokens];
        }

        $prompt = \array_key_exists('promptTokenCount', $usageMetadata)
            ? (int) $usageMetadata['promptTokenCount']
            : $promptTokens;
        $cached = \array_key_exists('cachedContentTokenCount', $usageMetadata)
            ? (int) $usageMetadata['cachedContentTokenCount']
            : $cachedTokens;

        return [$prompt, self::completionTokens($usageMetadata, $completionTokens), $cached];
    }

    /**
     * @param array<string, mixed> $usageMetadata
     */
    private static function completionTokens(array $usageMetadata, int $previous): int
    {
        $hasCandidates = \array_key_exists('candidatesTokenCount', $usageMetadata);
        $hasThoughts = \array_key_exists('thoughtsTokenCount', $usageMetadata);
        if (!$hasCandidates && !$hasThoughts) {
            return $previous;
        }

        $thoughts = $hasThoughts ? (int) $usageMetadata['thoughtsTokenCount'] : 0;
        if (!$hasCandidates) {
            return $previous + $thoughts;
        }

        return (int) $usageMetadata['candidatesTokenCount'] + $thoughts;
    }
}
