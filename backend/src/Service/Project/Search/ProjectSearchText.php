<?php

declare(strict_types=1);

namespace App\Service\Project\Search;

use App\Model\SearchFold;

/**
 * Finds words in a text the way the database column compares them, without
 * case and accents, and cuts the passage around them. A passage is a list
 * of parts, so a page marks the words without reading any markup.
 */
final class ProjectSearchText
{
    /**
     * @param list<string> $words
     *
     * @return list<int> the indexes of the words the text contains
     */
    public static function found(string $text, array $words): array
    {
        $text = self::plain($text);

        return array_values(array_filter(array_keys($words), static fn (int $index): bool => str_contains($text, self::plain($words[$index]))));
    }

    /**
     * @param list<string> $words the most telling first: the passage is cut around the first one the text contains
     *
     * @return list<array{text: string, match: bool}>
     */
    public static function passage(string $text, array $words, int $chars, int $lead): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $plain = self::plain($text);
        $start = 0;
        foreach ($words as $word) {
            $at = mb_strpos($plain, self::plain($word));
            if (false !== $at) {
                $start = $at > $lead ? self::wordStart($text, $at - $lead, $at) : 0;
                break;
            }
        }
        $part = mb_substr($text, $start, $chars);
        $parts = self::marked($part, mb_substr($plain, $start, $chars), $words);
        if ($start > 0) {
            array_unshift($parts, ['text' => '…', 'match' => false]);
        }
        if ($start + mb_strlen($part) < mb_strlen($text)) {
            $parts[] = ['text' => '…', 'match' => false];
        }

        return $parts;
    }

    /**
     * @param list<string> $words
     *
     * @return list<array{text: string, match: bool}> the whole text
     */
    public static function whole(string $text, array $words): array
    {
        return self::marked($text, self::plain($text), $words);
    }

    /** What a message says, without the marks of its formatting. */
    public static function withoutMarkdown(string $text): string
    {
        $text = (string) preg_replace('/!?\[([^\]\n]*)\]\((?:[^()\s]|\([^()\s]*\))*\)/u', '$1', $text);
        $text = (string) preg_replace('/^\s*(?:#{1,6}\s+|>\s?|[-*+]\s+|```\w*\s*$|\|?(?:\s*:?-{3,}:?\s*\|)+\s*(?::?-{3,}:?)?\s*$)/mu', '', $text);

        return (string) preg_replace('/\*\*|__|`|~~|(?<=\s)\|(?=\s)|^\||\|$/mu', '', $text);
    }

    /**
     * @param list<string> $words
     *
     * @return list<array{text: string, match: bool}>
     */
    private static function marked(string $text, string $plain, array $words): array
    {
        $words = array_values(array_filter(array_map(self::plain(...), $words), static fn (string $word): bool => '' !== $word));
        if ('' === $text) {
            return [];
        }
        if ([] === $words) {
            return [['text' => $text, 'match' => false]];
        }
        usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $pattern = '/('.implode('|', array_map(static fn (string $word): string => preg_quote($word, '/'), $words)).')/u';
        $parts = [];
        $at = 0;
        foreach (preg_split($pattern, $plain, -1, \PREG_SPLIT_DELIM_CAPTURE) ?: [$plain] as $index => $piece) {
            $length = mb_strlen($piece);
            if ($length > 0) {
                $parts[] = ['text' => mb_substr($text, $at, $length), 'match' => 1 === $index % 2];
            }
            $at += $length;
        }

        return $parts;
    }

    private static function wordStart(string $text, int $from, int $until): int
    {
        $space = mb_strpos(mb_substr($text, $from, $until - $from), ' ');

        return false === $space ? $from : $from + $space + 1;
    }

    /** Folded and without accents, one code point for one, so an offset fits the original text. */
    private static function plain(string $text): string
    {
        return (string) preg_replace_callback('/[^\x00-\x7F]/u', static function (array $match): string {
            $split = \Normalizer::normalize($match[0], \Normalizer::FORM_D);

            return \is_string($split) && 1 === preg_match('/^(\P{M})\p{Mn}+$/u', $split, $base) ? $base[1] : $match[0];
        }, SearchFold::fold($text));
    }
}
