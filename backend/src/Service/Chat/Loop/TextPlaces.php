<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * The places of a long text that hold some words, each with the text around
 * it and the characters it covers. A run looks up one number in a document of
 * two hundred pages this way instead of reading all of it in parts.
 *
 * The words are found as they stand next to each other, without case; where
 * the document breaks a line between two of them is no difference.
 */
final readonly class TextPlaces
{
    /** All places together stay within this many characters, so a word that is everywhere does not return the whole text. */
    public const MAX_CHARS = 8_000;
    private const AROUND = 350;
    private const MAX_WORDS = 20;

    /**
     * @param list<array{int, int}> $spans first and last character of each place, in order, never overlapping
     * @param ?int                  $next  the character to look on from when there are more places than shown
     */
    private function __construct(
        public array $spans,
        public ?int $next,
    ) {
    }

    /** @param string $text valid UTF-8 */
    public static function of(string $text, string $words, int $offset = 0): self
    {
        $parts = \array_slice(preg_split('/\s+/u', trim($words), -1, \PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_WORDS);
        if ([] === $parts) {
            return new self([], null);
        }
        $pattern = '/'.implode('\s+', array_map(static fn (string $part): string => preg_quote($part, '/'), $parts)).'/iu';
        $length = mb_strlen($text);
        $byte = \strlen(mb_substr($text, 0, $offset));
        $at = $offset;
        $left = self::MAX_CHARS;
        $spans = [];
        while (1 === preg_match($pattern, $text, $hit, \PREG_OFFSET_CAPTURE, $byte)) {
            [$found, $start] = $hit[0];
            $at += mb_strlen(substr($text, $byte, $start - $byte));
            $after = $at + mb_strlen($found);
            $from = max(0, $at - self::AROUND);
            $to = min($length, $after + self::AROUND);
            $last = array_key_last($spans);
            $joins = null !== $last && $from <= $spans[$last][1];
            $left -= $to - ($joins ? $spans[$last][1] : $from);
            if ($left < 0) {
                return new self($spans, $at);
            }
            if ($joins) {
                $spans[$last][1] = $to;
            } else {
                $spans[] = [$from, $to];
            }
            $byte = $start + \strlen($found);
            $at = $after;
        }

        return new self($spans, null);
    }
}
