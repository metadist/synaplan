<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

/**
 * What really differs between two versions of a sentence, word by word. Only
 * that is written into the file, so a bold price in the middle of a replaced
 * sentence stays bold and the words around it stay plain.
 */
final class WordChanges
{
    /** Above this many comparisons the whole middle is taken as one change. */
    private const MAX_COMPARISONS = 250_000;

    /** Written in different ways, meant the same. */
    private const ALIKE = ["\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2011}" => '-', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '„' => '"', '«' => '"', '»' => '"'];

    private function __construct()
    {
    }

    /**
     * @return list<array{0: int, 1: int, 2: string}> start and length in bytes of $old, and the text that goes there; from left to right
     */
    public static function between(string $old, string $new): array
    {
        $before = self::words($old);
        $after = self::words($new);
        $start = 0;
        while (isset($before[$start], $after[$start]) && self::same($before[$start], $after[$start])) {
            ++$start;
        }
        $end = 0;
        while (\count($before) - $end > $start && \count($after) - $end > $start && self::same($before[\count($before) - 1 - $end], $after[\count($after) - 1 - $end])) {
            ++$end;
        }
        $at = \strlen(implode('', \array_slice($before, 0, $start)));
        $before = \array_slice($before, $start, \count($before) - $start - $end);
        $after = \array_slice($after, $start, \count($after) - $start - $end);

        $changes = [];
        foreach (self::steps($before, $after) as [$kept, $removed, $added]) {
            if ('' !== $removed || '' !== $added) {
                $changes[] = [$at, \strlen($removed), $added];
            }
            $at += \strlen($removed) + \strlen($kept);
        }

        return $changes;
    }

    /** The pattern that finds the text, however its spaces, hyphens and quotes are written. */
    public static function pattern(string $text): string
    {
        $pattern = '';
        foreach (mb_str_split(strtr($text, self::ALIKE)) as $char) {
            $written = array_keys(self::ALIKE, $char, true);
            $pattern .= [] === $written ? preg_quote($char, '/') : '(?:'.implode('|', array_map(static fn (string $one): string => preg_quote($one, '/'), [$char, ...$written])).')';
        }

        return '/'.$pattern.'/u';
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     *
     * @return list<array{0: string, 1: string, 2: string}> what is taken out and put in, and what is kept after it: [kept, removed, added]
     */
    private static function steps(array $before, array $after): array
    {
        if (\count($before) * \count($after) > self::MAX_COMPARISONS) {
            return [['', implode('', $before), implode('', $after)]];
        }
        $common = array_fill(0, \count($before) + 1, array_fill(0, \count($after) + 1, 0));
        for ($i = \count($before) - 1; $i >= 0; --$i) {
            for ($j = \count($after) - 1; $j >= 0; --$j) {
                $common[$i][$j] = self::same($before[$i], $after[$j]) ? $common[$i + 1][$j + 1] + 1 : max($common[$i + 1][$j], $common[$i][$j + 1]);
            }
        }
        $steps = [];
        $i = $j = 0;
        while ($i < \count($before) || $j < \count($after)) {
            [$kept, $removed, $added] = ['', '', ''];
            while (($i < \count($before) || $j < \count($after)) && !(isset($before[$i], $after[$j]) && self::same($before[$i], $after[$j]))) {
                if (!isset($after[$j]) || (isset($before[$i]) && $common[$i + 1][$j] >= $common[$i][$j + 1])) {
                    $removed .= $before[$i++];
                } else {
                    $added .= $after[$j++];
                }
            }
            while (isset($before[$i], $after[$j]) && self::same($before[$i], $after[$j])) {
                $kept .= $before[$i++];
                ++$j;
            }
            $steps[] = [$kept, $removed, $added];
        }

        return $steps;
    }

    private static function same(string $one, string $other): bool
    {
        return $one === $other || strtr($one, self::ALIKE) === strtr($other, self::ALIKE);
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+|./us', $text, $words);

        return $words[0];
    }
}
