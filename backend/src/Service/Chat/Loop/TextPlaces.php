<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * The places of a long text that hold some words, each with the text around
 * it and the characters it covers. A run looks up one number in a document of
 * two hundred pages this way instead of reading all of it in parts.
 *
 * The words are found as they stand next to each other, without case; where
 * the document breaks a line between two of them is no difference, nor
 * whether it writes an umlaut as one character or as a letter and its dots.
 * A place begins and ends between two words, so no number is cut in half.
 */
final readonly class TextPlaces
{
    /** All places together stay within this many characters, so a word that is everywhere does not return the whole text. */
    public const MAX_CHARS = 8_000;
    private const AROUND = 350;
    private const MAX_WORDS = 20;
    /** Spaces and line breaks between two words that still stand next to each other. */
    private const MAX_GAP = 100;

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
        $pattern = '/'.implode('\s{1,'.self::MAX_GAP.'}', array_map(self::spelled(...), $parts)).'/iu';
        $length = mb_strlen($text);
        $byte = \strlen(mb_substr($text, 0, $offset));
        $at = $offset;
        $left = self::MAX_CHARS;
        $next = null;
        /** @var list<array{int, int, int, int}> $spans a place, and where its first hit begins and its last one ends */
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
                $next = $at;
                break;
            }
            if ($joins) {
                [$from, , $at] = $spans[$last];
                $spans[$last] = [$from, $to, $at, $after];
            } else {
                $spans[] = [$from, $to, $at, $after];
            }
            $byte = $start + \strlen($found);
            $at = $after;
        }

        return new self(array_map(static fn (array $span): array => self::betweenWords($text, $length, ...$span), $spans), $next);
    }

    /** One word of the pattern, with its accents as one character or as two. */
    private static function spelled(string $word): string
    {
        $forms = array_unique([$word, \Normalizer::normalize($word, \Normalizer::FORM_C) ?: $word, \Normalizer::normalize($word, \Normalizer::FORM_D) ?: $word]);

        return '(?:'.implode('|', array_map(static fn (string $form): string => preg_quote($form, '/'), $forms)).')';
    }

    /**
     * The place without the half words at its two ends. Text without a space
     * there stays as it is.
     *
     * @return array{int, int}
     */
    private static function betweenWords(string $text, int $length, int $from, int $to, int $first, int $last): array
    {
        if ($from > 0 && 1 === preg_match('/^\S*\s+/u', mb_substr($text, $from, $first - $from), $cut)) {
            $from += mb_strlen($cut[0]);
        }
        if ($to < $length && 1 === preg_match('/\s+\S*$/u', mb_substr($text, $last, $to - $last), $cut)) {
            $to -= mb_strlen($cut[0]);
        }

        return [$from, $to];
    }
}
