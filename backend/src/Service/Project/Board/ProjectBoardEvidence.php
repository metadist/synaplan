<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

/**
 * What the person's own message proves. The model names a quote, a title
 * and an amount; each is checked here against the words the person wrote,
 * so a reply of the model cannot put its own words on the board.
 *
 * Words are compared, not characters: case, punctuation, quotation marks
 * and spacing do not count, and a match starts and ends at a word.
 */
final class ProjectBoardEvidence
{
    /** A word this long carries meaning ("call", "tiles"); shorter ones are in every message. */
    private const WORD_MIN = 4;

    /** Two words match when they start alike: "bestellen" and "bestelle". */
    private const STEM = 4;

    /** A quoted passage this long is somebody else's text, not a title or a name. */
    private const PASTED_MIN = 30;

    private const SHORT_MAX_WORDS = 6;

    private const PASTED = [
        '/"[^"]{'.self::PASTED_MIN.',}"/u',
        '/“[^”]{'.self::PASTED_MIN.',}”/u',
        '/„[^“”]{'.self::PASTED_MIN.',}[“”]/u',
        '/«[^»]{'.self::PASTED_MIN.',}»/u',
        '/^[ \t]*>.*$/mu',
    ];

    private function __construct()
    {
    }

    /**
     * The message without what the person pasted or quoted from someone
     * else: long passages in quotation marks and lines that start with ">".
     */
    public static function own(string $message): string
    {
        return (string) preg_replace(self::PASTED, ' ', $message);
    }

    /** Whether the quote stands in the text, word for word, with at least this many words. */
    public static function quoted(string $quote, string $text, int $minWords = 2): bool
    {
        $words = self::words($quote);

        return \count($words) >= $minWords
            && str_contains(' '.implode(' ', self::words($text)).' ', ' '.implode(' ', $words).' ');
    }

    /**
     * Whether the quote is one whole reply of the person to a question the
     * assistant asked them back. Such a reply is theirs however short it
     * is: "9" to "At what time?".
     *
     * @param list<string> $replies
     */
    public static function isReply(string $quote, array $replies): bool
    {
        $words = self::words($quote);
        foreach ($replies as $reply) {
            // A reply that is a pasted passage is somebody else's text, like in a message.
            if ([] !== $words && $words === self::words(self::own($reply))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a title is made of the text's words: every number of the
     * title stands in the text, and so does at least half of its other
     * words that carry meaning.
     */
    public static function covers(string $title, string $text): bool
    {
        $said = self::words($text);
        $words = self::meaning(self::words($title));
        if ([] === $words) {
            return false;
        }
        $found = 0;
        $counted = 0;
        foreach ($words as $word) {
            if (ctype_digit($word)) {
                if (!\in_array($word, $said, true)) {
                    return false;
                }
                continue;
            }
            ++$counted;
            $found += self::has($word, $said) ? 1 : 0;
        }

        return $found * 2 >= $counted && ($found > 0 || 0 === $counted);
    }

    /** Whether the text names the item: one word of its title that carries meaning. */
    public static function mentions(string $title, string $text): bool
    {
        $said = self::words($text);
        foreach (self::meaning(self::words($title)) as $word) {
            if (self::has($word, $said)) {
                return true;
            }
        }

        return false;
    }

    /** Whether the amount stands in the text, in any usual way of writing it ("8,400", "8.400,00", "8 400"). */
    public static function amount(mixed $amount, string $text): bool
    {
        if (!is_numeric($amount)) {
            return false;
        }
        preg_match_all('/\d+(?:[.,\'\x{00A0}\x{202F} ]\d+)*/u', $text, $matches);
        foreach ($matches[0] as $number) {
            foreach (self::readings($number) as $reading) {
                if (abs($reading - (float) $amount) < 0.005) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A message of a few words: "Yes, please." */
    public static function isShort(string $text): bool
    {
        $count = \count(self::words($text));

        return $count >= 1 && $count <= self::SHORT_MAX_WORDS;
    }

    /**
     * @return list<float> what a written number can mean: all marks as thousands, or the last mark as the decimal point
     */
    private static function readings(string $number): array
    {
        $parts = preg_split('/\D+/u', $number, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $readings = [(float) implode('', $parts)];
        if (\count($parts) > 1 && \strlen((string) end($parts)) <= 2) {
            $decimals = array_pop($parts);
            $readings[] = (float) (implode('', $parts).'.'.$decimals);
        }

        return $readings;
    }

    /**
     * @param list<string> $words
     *
     * @return list<string> the words that carry meaning; of a title of short words only, all of them
     */
    private static function meaning(array $words): array
    {
        $long = array_values(array_filter($words, static fn (string $word): bool => ctype_digit($word) || mb_strlen($word) >= self::WORD_MIN));

        return [] === $long ? $words : $long;
    }

    /**
     * @param list<string> $said
     */
    private static function has(string $word, array $said): bool
    {
        if (mb_strlen($word) < self::WORD_MIN) {
            return \in_array($word, $said, true);
        }
        $stem = mb_substr($word, 0, self::STEM);
        foreach ($said as $other) {
            if (mb_substr($other, 0, self::STEM) === $stem) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> the words and numbers of a text, lower case
     */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
