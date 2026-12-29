<?php

declare(strict_types=1);

namespace App\AI\Stream;

/**
 * Takes the thinking out of an answer that arrives piece by piece. Some models
 * write it into their text (`<think>…</think>`), and a tag can be cut between
 * two pieces, so its start is held back until it is whole. For a finished text
 * there is {@see VisibleAnswer::withoutReasoning()}.
 */
final class ThinkingFilter
{
    private const OPEN = '<think>';
    private const CLOSE = '</think>';

    /** Text not yet sorted into answer or thinking: it may end in part of a tag. */
    private string $raw = '';

    private bool $thinking = false;

    /** After a thinking block the white space that follows it is not the answer either. */
    private bool $afterThinking = false;

    /** The same for a text that is there already. White space at its end stays, because more may follow. */
    public static function strip(string $text): string
    {
        $filter = new self();

        return $filter->feed($text).$filter->rest();
    }

    /** The part of the text gathered so far that is answer and can no longer turn into a tag. */
    public function feed(string $piece): string
    {
        $this->raw .= $piece;
        $out = '';
        while ('' !== $this->raw) {
            $tag = $this->thinking ? self::CLOSE : self::OPEN;
            $at = stripos($this->raw, $tag);
            if (false !== $at) {
                if (!$this->thinking) {
                    $out .= $this->answer(substr($this->raw, 0, $at));
                }
                $this->raw = substr($this->raw, $at + \strlen($tag));
                $this->thinking = !$this->thinking;
                $this->afterThinking = !$this->thinking;
                continue;
            }
            $keep = self::partialTag($this->raw, $tag);
            $ready = substr($this->raw, 0, \strlen($this->raw) - $keep);
            $this->raw = substr($this->raw, \strlen($ready));
            if (!$this->thinking) {
                $out .= $this->answer($ready);
            }
            break;
        }

        return $out;
    }

    /** What was held back when the text ended: a tag that never became whole was text, a block that never closed was thinking. */
    public function rest(): string
    {
        $rest = $this->thinking ? '' : $this->answer($this->raw);
        $this->raw = '';

        return $rest;
    }

    private function answer(string $text): string
    {
        if ($this->afterThinking) {
            $text = ltrim($text);
            $this->afterThinking = '' === $text;
        }

        return $text;
    }

    /** How many bytes at the end of the text could be the start of the tag. */
    private static function partialTag(string $text, string $tag): int
    {
        for ($n = min(\strlen($tag) - 1, \strlen($text)); $n > 0; --$n) {
            if (0 === strncasecmp(substr($text, -$n), $tag, $n)) {
                return $n;
            }
        }

        return 0;
    }
}
