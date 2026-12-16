<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Research\Run\Ledger\PassageText;
use App\Service\Research\Run\Stage\DraftSentences;

/**
 * The figures of a statement that the text a run saw of its pages does not
 * hold: its numbers and its dates. A rule on text alone, so it judges only
 * what text can settle:
 * - a number counts as held however the page writes it (648 and 648,00 €,
 *   7,400 and 7400, the 15 of 15.12.2026);
 * - a number of one digit is not judged: pages write it as a word;
 * - a date counts as held when the page has it, or has its day and its year
 *   apart ("2026 … 16 Sep.").
 */
final class ChatRunFigures
{
    /** Shorter numbers are written as words too often to be judged. */
    private const MIN_CHARS = 2;

    /**
     * @return list<string> the numbers and ISO dates of the statement that the seen text lacks
     */
    public static function missing(string $statement, string $seen): array
    {
        $statement = DraftSentences::bare($statement);
        $have = [];
        preg_match_all('/\d+/', $seen, $runs);
        foreach ([...PassageText::numbersIn($seen), ...$runs[0]] as $number) {
            $have[self::plain($number)] = true;
        }
        $dates = array_fill_keys(PassageText::datesIn($seen), true);
        $missing = [];
        foreach (PassageText::datesIn($statement) as $date) {
            [$year, , $day] = explode('-', $date);
            if (!isset($dates[$date]) && !(isset($have[self::plain($year)]) && isset($have[self::plain($day)]))) {
                $missing[] = $date;
            }
        }
        foreach (PassageText::numbersIn(PassageText::withoutDates($statement)) as $number) {
            $number = self::plain($number);
            if (\strlen($number) >= self::MIN_CHARS && !isset($have[$number])) {
                $missing[] = $number;
            }
        }

        return array_values(array_unique($missing));
    }

    /**
     * The pages that together hold every figure of the statement, as few as
     * it takes, a page named earlier before a later one.
     *
     * @param array<string, string> $pages what the run saw of each page, by its URL
     *
     * @return list<string>|null the URLs of those pages, or null when a figure stands on no page
     */
    public static function covering(string $statement, array $pages): ?array
    {
        $chosen = [];
        $seen = '';
        $open = \count(self::missing($statement, $seen));
        while ($open > 0) {
            $best = null;
            foreach ($pages as $url => $text) {
                $left = isset($chosen[$url]) ? $open : \count(self::missing($statement, $seen."\n".$text));
                if ($left < $open) {
                    $best = $url;
                    $open = $left;
                }
            }
            if (null === $best) {
                return null;
            }
            $chosen[$best] = true;
            $seen .= "\n".$pages[$best];
        }

        return array_map(strval(...), array_keys($chosen));
    }

    /** One writing per value: 648.00 is 648, 007 is 7. */
    private static function plain(string $number): string
    {
        if (str_contains($number, '.')) {
            $number = rtrim(rtrim($number, '0'), '.');
        }
        $number = ltrim($number, '0');

        return '' === $number || '.' === $number[0] ? '0'.$number : $number;
    }
}
