<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Usage\PromptSoFar;

/**
 * What a model call of a run will cost, in what the person is billed
 * (micro-dollars). An estimate, so the run can hold back enough for its
 * wrap-up call (03 §1.3).
 *
 * The model's price ({@see ChatRunRates}) gives it: what the call sends
 * as input plus a full answer.
 */
final class ChatRunCostEstimate
{
    /** Characters a unit sends: the base prompt and the transcript. */
    public static function size(ChatRunState $state): int
    {
        return max(1, mb_strlen($state->basePrompt) + self::chars($state->messages));
    }

    /**
     * Characters of a list of chat messages, tool calls included.
     *
     * @param list<array<string, mixed>> $messages
     */
    public static function chars(array $messages): int
    {
        $chars = 0;
        foreach ($messages as $message) {
            $content = $message['content'] ?? null;
            $chars += \is_string($content) ? mb_strlen($content) : 0;
            if (isset($message['tool_calls'])) {
                $chars += mb_strlen((string) json_encode($message['tool_calls'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
            }
        }

        return $chars;
    }

    /**
     * What the run knows of the prompt it sends next: the one of its last
     * call and what joined the transcript since. Null for a call that sends
     * another prompt, with other tools (the wrap-up, the notes).
     *
     * @param list<array<string, mixed>> $tools
     */
    public static function promptSoFar(ChatRunState $state, array $tools): ?PromptSoFar
    {
        return [] === $tools ? null : PromptSoFar::since($state->lastPromptTokens, self::size($state) - $state->lastCallChars);
    }

    /**
     * The next working call: the transcript now as input, plus what the last
     * call wrote. Without a price, the last call scaled to the transcript
     * now. Zero before the first call, which the start of the turn already
     * paid for ({@see ChatRunStartBudget}).
     */
    public static function next(ChatRunState $state): int
    {
        if ($state->lastCallMicro <= 0 || $state->lastCallChars <= 0) {
            return 0;
        }
        if (null === $state->rates) {
            return (int) ceil($state->lastCallMicro * (self::size($state) / $state->lastCallChars));
        }
        $size = self::size($state);
        $wrote = max(0.0, $state->lastCallMicro - $state->lastCallChars * $state->rates->inRate($state->lastCallChars));
        // The input above is the dearest the model knows. A call that was
        // billed for less (a prompt read from the cache, a context still
        // under the limit) leaves nothing or too little for what it wrote,
        // so the answer is never less than the text the model last wrote.
        $answer = max(
            $state->rates->answerIn($size, $wrote, $state->lastCallChars),
            $state->rates->answerOf(self::lastAnswerChars($state), $size),
        );

        return (int) ceil(round($size * $state->rates->inRate($size) + $answer, 3));
    }

    /** The characters of what the model last wrote: its text and its tool calls. */
    private static function lastAnswerChars(ChatRunState $state): int
    {
        for ($i = \count($state->messages) - 1; $i >= 0; --$i) {
            if ('assistant' === ($state->messages[$i]['role'] ?? null)) {
                return self::chars([$state->messages[$i]]);
            }
        }

        return 0;
    }

    /**
     * The wrap-up call of the run: the transcript as it is now plus a full
     * answer at the model's price, never less than the dearest call so far.
     * Without a price, the last call scaled to the transcript now.
     */
    public static function wrapUp(ChatRunState $state): int
    {
        if (null !== $state->rates) {
            return max($state->dearestMicro, $state->rates->call(self::size($state)));
        }
        if ($state->lastCallMicro <= 0 || $state->lastCallChars <= 0) {
            return $state->dearestMicro;
        }

        return max($state->dearestMicro, (int) ceil($state->lastCallMicro * (self::size($state) / $state->lastCallChars)));
    }
}
