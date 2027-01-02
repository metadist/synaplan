<?php

declare(strict_types=1);

namespace App\AI\Provider\Google;

/**
 * The usage of one Gemini stream, read chunk by chunk.
 *
 * Each chunk of `streamGenerateContent` carries `usageMetadata` with the
 * counts of the answer so far. They are running totals, not increments, and
 * a chunk names only the counts it has: while the model thinks, a chunk holds
 * `thoughtsTokenCount` and no `candidatesTokenCount` (streams of
 * gemini-2.5-flash and gemini-3.5-flash recorded 2027-01-02, in
 * tests/Fixtures/ai/usage/google/).
 *
 * So every count is the last value a chunk named, and a count a chunk leaves
 * out stays what it was. Output is candidates plus thoughts: Google charges
 * both at the output rate. Adding the thoughts of one chunk to the output of
 * the one before counts the same thinking again with every chunk.
 *
 * Both readers of a Gemini stream count with this rule: the chat provider
 * ({@see GoogleChat}) and the `/v1/messages` gateway
 * ({@see \App\AI\Messages\Translator\GeminiMessagesTranslator}).
 */
final class GoogleStreamUsage
{
    private const COUNTS = ['promptTokenCount', 'candidatesTokenCount', 'thoughtsTokenCount', 'cachedContentTokenCount'];

    /** @var array<string, int> the last value of each count a chunk named, under Google's own names */
    private array $last = [];

    /**
     * @param mixed $usageMetadata the `usageMetadata` of one chunk; a chunk without one leaves every count as it is
     */
    public function read(mixed $usageMetadata): void
    {
        if (!\is_array($usageMetadata)) {
            return;
        }

        foreach (self::COUNTS as $count) {
            if (\array_key_exists($count, $usageMetadata)) {
                $this->last[$count] = (int) $usageMetadata[$count];
            }
        }
    }

    public function promptTokens(): int
    {
        return $this->last['promptTokenCount'] ?? 0;
    }

    /** Candidates plus thoughts, each at its last value. */
    public function completionTokens(): int
    {
        return ($this->last['candidatesTokenCount'] ?? 0) + ($this->last['thoughtsTokenCount'] ?? 0);
    }

    public function cachedTokens(): int
    {
        return $this->last['cachedContentTokenCount'] ?? 0;
    }

    /**
     * The counts read so far, as {@see GoogleUsage::fromMetadata()} shapes
     * the usage of an answer that was not streamed.
     *
     * @param string $model the model the request named; it decides whether tokens count as written
     *
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, cached_tokens: int, cache_creation_tokens: int}
     */
    public function counts(string $model = ''): array
    {
        return GoogleUsage::fromMetadata($this->last, $model);
    }
}
