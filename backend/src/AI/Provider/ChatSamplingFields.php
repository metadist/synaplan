<?php

declare(strict_types=1);

namespace App\AI\Provider;

/**
 * Maps the optional sampling fields of a chat call onto each provider's wire
 * names.
 *
 * Callers put them in the chat `$options` under the neutral keys below. A
 * provider takes only the fields its API documents and leaves the rest out,
 * so a field one upstream rejects never reaches it.
 */
final class ChatSamplingFields
{
    /** list<string>: sequences that end the completion */
    public const STOP = 'stop';
    /** int: best-effort deterministic sampling */
    public const SEED = 'seed';
    /** float -2..2 */
    public const PRESENCE_PENALTY = 'presence_penalty';
    /** float -2..2 */
    public const FREQUENCY_PENALTY = 'frequency_penalty';
    /** string: an opaque, already hashed id of the end user, for the provider's abuse checks */
    public const END_USER = 'end_user';

    /** Gemini takes a 32-bit seed and Mistral a non-negative one. */
    private const SEED_31_BIT_MASK = 0x7FFFFFFF;

    /** What the OpenAI Chat Completions dialect documents. */
    public const CHAT_COMPLETIONS = [self::STOP, self::SEED, self::PRESENCE_PENALTY, self::FREQUENCY_PENALTY];

    /**
     * Fields for an OpenAI-style `/chat/completions` body, same names.
     *
     * @param array<string, mixed> $options
     * @param list<string>         $fields  the subset this upstream accepts
     *
     * @return array<string, mixed>
     */
    public static function chatCompletions(array $options, array $fields = self::CHAT_COMPLETIONS): array
    {
        $out = [];
        foreach ($fields as $field) {
            $value = self::value($options, $field);
            if (null !== $value) {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /**
     * Mistral names the seed `random_seed` and refuses a negative one.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function mistral(array $options): array
    {
        $out = self::chatCompletions($options);
        if (isset($out[self::SEED])) {
            $out['random_seed'] = self::seedWithin31Bits($out[self::SEED]);
            unset($out[self::SEED]);
        }

        return $out;
    }

    /**
     * Keys for Gemini's `generationConfig`. Penalties stay out: several
     * Gemini models answer 400 when they are present.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function google(array $options): array
    {
        $out = [];
        $stop = self::value($options, self::STOP);
        if (null !== $stop) {
            $out['stopSequences'] = $stop;
        }
        $seed = self::value($options, self::SEED);
        if (\is_int($seed)) {
            $out['seed'] = self::seedWithin31Bits($seed);
        }

        return $out;
    }

    /**
     * Top-level keys for an Anthropic Messages body.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function anthropic(array $options): array
    {
        $out = [];
        $stop = self::value($options, self::STOP);
        if (null !== $stop) {
            $out['stop_sequences'] = $stop;
        }
        $user = self::value($options, self::END_USER);
        if (null !== $user) {
            $out['metadata'] = ['user_id' => $user];
        }

        return $out;
    }

    /**
     * Keys for the OpenAI Responses API, which has no stop, seed or penalties.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function openAiResponses(array $options): array
    {
        $user = self::value($options, self::END_USER);

        return null === $user ? [] : ['safety_identifier' => $user];
    }

    /**
     * A seed the upstream's range cannot hold is folded into it rather than
     * dropped, so the same client seed still gives the same upstream seed.
     */
    private static function seedWithin31Bits(int $seed): int
    {
        return $seed >= 0 && $seed <= self::SEED_31_BIT_MASK ? $seed : $seed & self::SEED_31_BIT_MASK;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string>|int|float|string|null
     */
    private static function value(array $options, string $field): array|int|float|string|null
    {
        $value = $options[$field] ?? null;

        return match ($field) {
            self::STOP => self::stopSequences($value),
            self::SEED => \is_int($value) ? $value : null,
            self::PRESENCE_PENALTY, self::FREQUENCY_PENALTY => \is_int($value) || \is_float($value) ? (float) $value : null,
            self::END_USER => \is_string($value) && '' !== $value ? $value : null,
            default => null,
        };
    }

    /**
     * Empty strings stop nothing, and Gemini and Anthropic refuse them.
     *
     * @return list<string>|null
     */
    private static function stopSequences(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }
        $stops = array_values(array_filter($value, static fn (mixed $stop): bool => \is_string($stop) && '' !== $stop));

        return [] === $stops ? null : $stops;
    }
}
