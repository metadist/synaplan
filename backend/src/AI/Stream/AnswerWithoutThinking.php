<?php

declare(strict_types=1);

namespace App\AI\Stream;

/**
 * A finished answer without the thinking stored in it, for readers who must
 * not get that thinking. While an answer still arrives there is
 * {@see ThinkingFilter}.
 *
 * In doubt a text counts as thinking:
 * - A block that never closed runs to the end.
 * - A closing tag without an opening one ends thinking whose start is not
 *   marked, because the model left the tag out or because the thinking itself
 *   holds a tag. Everything since the last block goes.
 *
 * A tag the answer shows as code (`<think>` in backticks, or in a closed code
 * block) is part of the answer and stays.
 */
final class AnswerWithoutThinking
{
    /** The next thing that matters outside of thinking: a code block, inline code, or a tag. */
    private const NEXT = '~(?:^|\G|\n)[ \t]*(?<fence>`{3,}|\~{3,})[^\n`]*(?=\n)|(?<ticks>`+)|(?<open><think(?:\s[^>]*)?>)|(?<close><\\\\?/think\s*>)~i';

    /** In an answer stored as JSON the slash is escaped. */
    private const CLOSE = '~<\\\\?/think\s*>~i';

    private function __construct()
    {
    }

    public static function of(string $text): string
    {
        $answer = '';
        // The text since the last block. A closing tag without an opening one still takes it away.
        $piece = '';
        $afterThinking = false;
        // A code block that does not close is looked for once: behind it no block of its kind closes either.
        $unclosed = [];
        $at = 0;
        while (1 === preg_match(self::NEXT, $text, $found, \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL, $at)) {
            $start = (int) $found[0][1];
            $end = $start + \strlen((string) $found[0][0]);

            if (null !== ($found['close'][0] ?? null)) {
                $piece = '';
                $afterThinking = true;
            } elseif (null !== ($found['open'][0] ?? null)) {
                $answer = self::join($answer, $piece.substr($text, $at, $start - $at), $afterThinking);
                $piece = '';
                $afterThinking = true;
                if (1 !== preg_match(self::CLOSE, $text, $close, \PREG_OFFSET_CAPTURE, $end)) {
                    return $answer;
                }
                $end = (int) $close[0][1] + \strlen($close[0][0]);
            } else {
                $fence = $found['fence'][0] ?? null;
                if (null === $fence) {
                    $end = self::endOfInlineCode($text, (string) ($found['ticks'][0] ?? ''), $end);
                } elseif (!isset($unclosed[$fence])) {
                    $closed = self::endOfCodeBlock($text, $fence, $end);
                    $unclosed += null === $closed ? [$fence => true] : [];
                    $end = $closed ?? $end;
                }
                $piece .= substr($text, $at, $end - $at);
            }
            $at = $end;
        }

        return self::join($answer, $piece.substr($text, $at), $afterThinking);
    }

    /** White space after a block is not the answer, unless it is all that parts two pieces of it. */
    private static function join(string $answer, string $piece, bool $afterThinking): string
    {
        return $answer.($afterThinking && ('' === $answer || ctype_space(substr($answer, -1))) ? ltrim($piece) : $piece);
    }

    /** Null when it never closes: a tag behind it is a tag then. */
    private static function endOfCodeBlock(string $text, string $fence, int $from): ?int
    {
        $closing = '~\n[ \t]*'.preg_quote($fence[0], '~').'{'.\strlen($fence).',}[ \t\r]*(?=\n|\z)~';

        return 1 === preg_match($closing, $text, $found, \PREG_OFFSET_CAPTURE, $from)
            ? (int) $found[0][1] + \strlen($found[0][0])
            : null;
    }

    /** Where the inline code ends, or $from when its line has no closing backticks. */
    private static function endOfInlineCode(string $text, string $ticks, int $from): int
    {
        $line = substr($text, $from, strcspn($text, "\n", $from));

        return 1 === preg_match('~(?<!`)'.$ticks.'(?!`)~', $line, $found, \PREG_OFFSET_CAPTURE)
            ? $from + (int) $found[0][1] + \strlen($ticks)
            : $from;
    }
}
