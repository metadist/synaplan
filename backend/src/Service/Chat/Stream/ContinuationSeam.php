<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\AI\Stream\VisibleAnswer;

/**
 * Joins the rest of a cut-off answer to what is already written.
 *
 * An answer stops at the output limit anywhere, also inside a word, and a
 * model does not begin its reply with a space. Nothing outside the model can
 * tell "arrow" + "heads" from "into" + "crystals". So the last word of the
 * answer is taken off before the model goes on: the rest then starts at a
 * word boundary, with that word written again, and joins with the white
 * space the answer already has.
 *
 * The last word stays where taking it off gains nothing: text in a script
 * without spaces, a long link, an answer of one word. There the rest is
 * appended as it comes.
 *
 * A model sometimes opens the rest with "..." or with words it already
 * wrote. Both come off.
 */
final class ContinuationSeam
{
    /** A longer run without a space is no word: a link, or text in a script that has no spaces. */
    private const LAST_WORD_MAX_BYTES = 48;

    /** How much of the end of the answer a repeat is looked for in. */
    private const TAIL_BYTES = 600;

    /** A repeat this long is no coincidence, even without a space in it. */
    private const SURE_REPEAT_BYTES = 12;

    /** How much of the end of the answer the request shows the model. */
    private const QUOTED_WORDS = 8;
    private const QUOTED_MAX_BYTES = 160;

    private const REASONING_END = '</think>';

    /** The answer as it stays. */
    public readonly string $kept;

    /** The last word, taken off because it may be unfinished. Empty when the answer stays whole. */
    public readonly string $dropped;

    /** The white space what stays ends in. A page that shows the answer without it puts it back. */
    public readonly string $space;

    /** The end of what stays, without the white space it ends in. */
    private readonly string $tail;

    private readonly bool $tailIsWholeAnswer;

    /** The rest begins a new word: what stays ends in white space. */
    private readonly bool $atWordBoundary;

    private string $held = '';

    private bool $joined = false;

    public function __construct(string $written)
    {
        $this->dropped = self::lastWordToWriteAgain($written);
        $this->kept = '' === $this->dropped ? $written : substr($written, 0, -\strlen($this->dropped));

        $end = rtrim($this->kept);
        $this->space = substr($this->kept, \strlen($end));
        $this->atWordBoundary = '' !== $this->space;
        $this->tailIsWholeAnswer = \strlen($end) <= self::TAIL_BYTES;
        $this->tail = $this->tailIsWholeAnswer ? $end : self::fromACharacter(substr($end, -self::TAIL_BYTES));
    }

    /** The last words of what stays, for the request that asks for the rest. */
    public function end(): string
    {
        $answer = VisibleAnswer::withoutReasoning($this->kept);
        $lastLine = substr($answer, (int) strrpos("\n".$answer, "\n"));
        if (1 !== preg_match('/(?:\S+\s+){0,'.(self::QUOTED_WORDS - 1).'}\S+\z/', $lastLine, $words)) {
            return '';
        }

        return \strlen($words[0]) <= self::QUOTED_MAX_BYTES
            ? $words[0]
            : self::fromACharacter(substr($words[0], -self::QUOTED_MAX_BYTES));
    }

    /**
     * The new text in this chunk, as far as it is known yet: the start of the
     * reply is held back while it may still be something that comes off.
     */
    public function feed(string $chunk): string
    {
        if ($this->joined) {
            return $chunk;
        }

        $this->held .= $chunk;

        return $this->mayStillComeOff() ? '' : $this->join();
    }

    /** What was still held back when the reply ended. */
    public function flush(): string
    {
        return $this->joined ? '' : $this->join();
    }

    private static function lastWordToWriteAgain(string $written): string
    {
        if (1 !== preg_match('/\S+\z/', $written, $word)) {
            return '';
        }
        if (\strlen($word[0]) > self::LAST_WORD_MAX_BYTES || str_contains($word[0], self::REASONING_END)) {
            return '';
        }

        // The model goes on from what is left, so some of the answer has to be.
        $before = substr($written, 0, -\strlen($word[0]));

        return '' === VisibleAnswer::withoutReasoning($before) ? '' : $word[0];
    }

    private function mayStillComeOff(): bool
    {
        $reply = ltrim($this->opening());

        // "." may become "...", and nothing at all may become anything.
        return '' === $reply || '.' === $reply || ('' !== $this->tail && str_contains($this->tail, $reply));
    }

    private function join(): string
    {
        $this->joined = true;
        $reply = $this->opening();
        $this->held = '';

        $repeated = $this->repeatedBytes(ltrim($reply));
        if ($repeated > 0) {
            $reply = substr(ltrim($reply), $repeated);
        }

        return $this->atWordBoundary ? ltrim($reply) : $reply;
    }

    /** The held text without the dots a model puts in front of text it goes on with. */
    private function opening(): string
    {
        $reply = $this->atWordBoundary ? ltrim($this->held) : $this->held;

        return preg_replace('/^(?:\.{2,}|…)+/u', '', $reply) ?? $reply;
    }

    /** How many bytes at the start of the reply repeat the end of the answer. */
    private function repeatedBytes(string $reply): int
    {
        for ($length = min(\strlen($this->tail), \strlen($reply)); $length > 0; --$length) {
            $repeat = substr($this->tail, -$length);
            if (str_starts_with($reply, $repeat) && self::startsACharacter($repeat) && $this->isARepeat($repeat, substr($reply, $length))) {
                return $length;
            }
        }

        return 0;
    }

    /**
     * Whether text the reply begins with repeats the end of the answer, or
     * only happens to be the letters the answer ends in ("…build a" and
     * "and so on").
     */
    private function isARepeat(string $repeat, string $rest): bool
    {
        if (\strlen($repeat) >= self::SURE_REPEAT_BYTES || 1 === preg_match('/\s/', $repeat)) {
            return true;
        }
        if ($this->tailIsWholeAnswer && $repeat === $this->tail) {
            return true;
        }
        // "…into blades," and ", arrowheads": the comma is there already.
        if ($this->atWordBoundary && 1 === \strlen($repeat) && str_contains(',;:.!?', $repeat)) {
            return true;
        }

        // One whole word: a reply that repeats nothing does not begin with
        // the word the answer ends in.
        return 1 === preg_match('/(?<!\S)\S+\z/', $this->tail, $lastWord)
            && $lastWord[0] === $repeat
            && 1 !== preg_match('/^[\p{L}\p{N}]/u', $rest);
    }

    private static function startsACharacter(string $text): bool
    {
        return 0x80 !== (\ord($text[0]) & 0xC0);
    }

    /** The text from its first whole character on, after a cut that may have split one. */
    private static function fromACharacter(string $text): string
    {
        return (string) preg_replace('/^[\x80-\xBF]+/', '', $text);
    }
}
