<?php

declare(strict_types=1);

namespace App\AI\Provider\Google;

/**
 * Extracts and replays Gemini 3+ / Gemini 4 `thoughtSignature` tokens on tool calls.
 *
 * Gemini 3.x and Gemini 4 require the signature returned alongside a `functionCall`
 * to be echoed back on the `Part` (not nested inside `functionCall`) on the next
 * `generateContent` / `streamGenerateContent` round, or Google rejects the turn
 * with HTTP 400.
 *
 * A client that only knows the standard fields does not send it back. Neither
 * has a call one that another model made. Google takes {@see NOT_KEPT} then.
 */
final class GoogleThoughtSignature
{
    private const NOT_KEPT = 'skip_thought_signature_validator';

    /**
     * Of several calls in one turn only the first has a signature.
     *
     * @param list<array<string, mixed>> $parts of one turn
     *
     * @return list<array<string, mixed>>
     */
    public static function completed(array $parts): array
    {
        $first = null;
        foreach ($parts as $i => $part) {
            if (!isset($part['functionCall'])) {
                continue;
            }
            if (isset($part['thoughtSignature'])) {
                return $parts;
            }
            $first ??= $i;
        }
        if (null !== $first) {
            $parts[$first]['thoughtSignature'] = self::NOT_KEPT;
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $part         Gemini part or candidate container
     * @param array<string, mixed> $functionCall Inner `functionCall` map when present
     */
    public static function fromPart(array $part, array $functionCall = []): ?string
    {
        foreach ([
            $functionCall['thoughtSignature'] ?? null,
            $functionCall['thought_signature'] ?? null,
            $part['thoughtSignature'] ?? null,
            $part['thought_signature'] ?? null,
        ] as $sig) {
            if (\is_string($sig) && '' !== $sig) {
                return $sig;
            }
        }

        return null;
    }

    /**
     * Read a preserved signature from an OpenAI-shaped assistant `tool_calls` entry.
     *
     * @param array<string, mixed> $call
     */
    public static function fromToolCall(array $call): ?string
    {
        $extraGoogle = \is_array($call['extra_content']['google'] ?? null)
            ? $call['extra_content']['google']
            : [];

        foreach ([
            $call['thought_signature'] ?? null,
            $call['thoughtSignature'] ?? null,
            $extraGoogle['thought_signature'] ?? null,
            $extraGoogle['thoughtSignature'] ?? null,
        ] as $sig) {
            if (\is_string($sig) && '' !== $sig) {
                return $sig;
            }
        }

        return null;
    }
}
