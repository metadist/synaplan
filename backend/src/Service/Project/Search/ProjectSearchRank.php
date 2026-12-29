<?php

declare(strict_types=1);

namespace App\Service\Project\Search;

/**
 * How much a found word counts. A word that few texts contain says more than
 * one that stands in most of them, so "tiles" outweighs "please" in any
 * language. What reaches less than half of the best hit is not shown.
 */
final class ProjectSearchRank
{
    /**
     * @param list<string> $words
     * @param list<int>    $found how many of the texts contain each word
     *
     * @return array<string, int> the words that occur, the most telling first
     */
    public static function weights(array $words, array $found, int $texts): array
    {
        $weights = [];
        foreach ($words as $index => $word) {
            $count = $found[$index] ?? 0;
            if ($count > 0) {
                $weights[$word] = max(1, (int) round(100 * log(1 + $texts / $count)));
            }
        }
        arsort($weights);

        // A word of digits only becomes an integer key.
        return $weights;
    }

    /**
     * The texts that match, the best first; equal ones keep their order.
     *
     * @template TKey of int|string
     *
     * @param array<TKey, string> $texts
     * @param list<string>        $words
     *
     * @return list<TKey>
     */
    public static function best(array $texts, array $words): array
    {
        $has = [];
        $found = array_fill(0, \count($words), 0);
        foreach ($texts as $key => $text) {
            foreach (ProjectSearchText::found($text, $words) as $index) {
                $has[$key][] = $index;
                ++$found[$index];
            }
        }
        $weights = self::weights($words, $found, \count($texts));
        $scores = array_map(static fn (array $indexes): int => array_sum(array_map(static fn (int $i): int => $weights[$words[$i]] ?? 0, $indexes)), $has);
        if ([] === $scores) {
            return [];
        }
        $least = max($scores) / 2;
        $scores = array_filter($scores, static fn (int $score): bool => $score >= $least);
        arsort($scores);

        return array_keys($scores);
    }
}
