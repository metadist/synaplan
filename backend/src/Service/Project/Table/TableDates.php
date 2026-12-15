<?php

declare(strict_types=1);

namespace App\Service\Project\Table;

/**
 * Reads the dates of one table column, however they are written (PJ87):
 * 2026-06-01, 01.06.2026, 1.6.26, 01/06/2026, 6/1/2026, 1 June 2026,
 * June 1, 2026, 1. Juni 2026, 01-Jun-2026, with or without a clock time.
 * Month names are read in English, German, Spanish, French and Turkish.
 * A time may carry fractions of a second and a time zone, as an export
 * writes them (2026-06-01T14:30:00.000Z). Both are dropped: the day and
 * the time stay as the cell writes them, and no zone is converted.
 *
 * 01/06/2026 is the first of June in Germany and the sixth of January in
 * the United States. The column decides: a cell like 25/03/2026 shows the
 * day comes first, 03/25/2026 that the month does. When no cell tells, the
 * order the caller passes is used; without one such a date is not read at
 * all, so it is never guessed. A column that shows both orders has none.
 *
 * A date becomes a key that orders as text: YYYY-MM-DD, then HH:MM or
 * HH:MM:SS when it has a clock time. A day that does not exist (31.02.) is
 * no date. A two-digit year is read as 2000 to 2069 or 1970 to 1999.
 */
final readonly class TableDates
{
    public const DAY_FIRST = 'day_first';
    public const MONTH_FIRST = 'month_first';
    public const ORDERS = [self::DAY_FIRST, self::MONTH_FIRST];
    public const PARTS = ['day', 'week', 'month', 'quarter', 'year', 'weekday'];
    public const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private const TIME = '(?:(?:,\s*|\s+|t)(\d{1,2}):(\d{2})(?::(\d{2})(?:[.,]\d{1,9})?)?\s*(am|pm|a\.m\.|p\.m\.)?\s*(?:uhr|h)?\s*(?:z|utc|gmt|[+-]\d{2}(?::?\d{2})?)?)?';
    private const YEAR_FIRST = '/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})'.self::TIME.'$/u';
    private const DOTTED = '/^(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4}|\d{2})'.self::TIME.'$/u';
    private const SLASHED = '/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4}|\d{2})'.self::TIME.'$/u';
    private const DAY_NAMED = '/^(\d{1,2})(?:st|nd|rd|th|\.)?[\s\-]*(\p{L}+)\.?[\s\-,]*(\d{4}|\d{2})'.self::TIME.'$/u';
    private const MONTH_NAMED = '/^(\p{L}+)\.?\s+(\d{1,2})(?:st|nd|rd|th|\.)?,?\s+(\d{4})'.self::TIME.'$/u';
    private const WEEKDAY = '/^\p{L}+\.?,\s*(?=\d|\p{L})/u';
    private const MAX_CHARS = 48;

    private const MONTHS = [
        'jan' => 1, 'january' => 1, 'januar' => 1, 'jän' => 1, 'jänner' => 1, 'ene' => 1, 'enero' => 1, 'janv' => 1, 'janvier' => 1, 'oca' => 1, 'ocak' => 1,
        'feb' => 2, 'february' => 2, 'februar' => 2, 'febrero' => 2, 'févr' => 2, 'février' => 2, 'fevrier' => 2, 'şub' => 2, 'şubat' => 2, 'subat' => 2,
        'mar' => 3, 'march' => 3, 'mär' => 3, 'märz' => 3, 'maerz' => 3, 'marzo' => 3, 'mars' => 3, 'mart' => 3,
        'apr' => 4, 'april' => 4, 'abr' => 4, 'abril' => 4, 'avr' => 4, 'avril' => 4, 'nis' => 4, 'nisan' => 4,
        'may' => 5, 'mai' => 5, 'mayo' => 5, 'mayıs' => 5, 'mayis' => 5,
        'jun' => 6, 'june' => 6, 'juni' => 6, 'junio' => 6, 'juin' => 6, 'haz' => 6, 'haziran' => 6,
        'jul' => 7, 'july' => 7, 'juli' => 7, 'julio' => 7, 'juil' => 7, 'juillet' => 7, 'tem' => 7, 'temmuz' => 7,
        'aug' => 8, 'august' => 8, 'ago' => 8, 'agosto' => 8, 'août' => 8, 'aout' => 8, 'ağu' => 8, 'ağustos' => 8, 'agustos' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9, 'septiembre' => 9, 'septembre' => 9, 'eyl' => 9, 'eylül' => 9, 'eylul' => 9,
        'oct' => 10, 'october' => 10, 'okt' => 10, 'oktober' => 10, 'octubre' => 10, 'octobre' => 10, 'eki' => 10, 'ekim' => 10,
        'nov' => 11, 'november' => 11, 'noviembre' => 11, 'novembre' => 11, 'kas' => 11, 'kasım' => 11, 'kasim' => 11,
        'dec' => 12, 'december' => 12, 'dez' => 12, 'dezember' => 12, 'dic' => 12, 'diciembre' => 12, 'déc' => 12, 'décembre' => 12, 'decembre' => 12, 'ara' => 12, 'aralık' => 12, 'aralik' => 12,
    ];

    /**
     * @param string|null $order DAY_FIRST, MONTH_FIRST, or null when the order of 01/06/2026 is not known
     * @param string      $why   where the order comes from, for the answer: '' when it is not known
     */
    private function __construct(public ?string $order, public string $why)
    {
    }

    /**
     * The dates of a column: the order of a date like 01/06/2026 is read
     * from its cells first, then taken from $asked.
     *
     * @param list<string> $cells
     */
    public static function ofColumn(array $cells, ?string $asked): self
    {
        $dayFirst = null;
        $monthFirst = null;
        $open = false;
        foreach ($cells as $cell) {
            if (1 !== preg_match(self::SLASHED, self::normal($cell), $m)) {
                continue;
            }
            [$first, $second, $year] = [(int) $m[1], (int) $m[2], self::year($m[3])];
            $open = $open || ($first <= 12 && $second <= 12 && $first !== $second);
            // Only a day that exists shows the order: 12/45/2026 is no date either way.
            if ($first > 12 && checkdate($second, $first, $year)) {
                $dayFirst ??= trim($cell);
            } elseif ($second > 12 && checkdate($first, $second, $year)) {
                $monthFirst ??= trim($cell);
            }
        }
        if (null !== $dayFirst && null !== $monthFirst) {
            return new self(null, sprintf('the column writes dates with the day first (%s) and with the month first (%s)', $dayFirst, $monthFirst));
        }
        if (null !== $dayFirst) {
            return new self(self::DAY_FIRST, sprintf('read day first, as the column shows with %s', $dayFirst));
        }
        if (null !== $monthFirst) {
            return new self(self::MONTH_FIRST, sprintf('read month first, as the column shows with %s', $monthFirst));
        }
        if (\in_array($asked, self::ORDERS, true)) {
            return new self($asked, !$open ? '' : (self::DAY_FIRST === $asked ? 'read day first, as asked' : 'read month first, as asked'));
        }

        return new self(null, '');
    }

    /** Only dates whose order needs no column: the value of a filter on a column of other dates. */
    public static function plain(): self
    {
        return new self(null, '');
    }

    /** Whether the column shows both orders, so a date like 01/06/2026 in it cannot be read. */
    public function conflicts(): bool
    {
        return null === $this->order && '' !== $this->why;
    }

    /** The key of a date (YYYY-MM-DD, then its clock time), or null when the text is no date this column can read. */
    public function key(string $text): ?string
    {
        $text = self::normal($text);
        if ('' === $text) {
            return null;
        }
        if (1 === preg_match(self::YEAR_FIRST, $text, $m)) {
            return self::made((int) $m[1], (int) $m[2], (int) $m[3], $m);
        }
        if (1 === preg_match(self::DOTTED, $text, $m)) {
            return self::made(self::year($m[3]), (int) $m[2], (int) $m[1], $m);
        }
        if (1 === preg_match(self::SLASHED, $text, $m)) {
            [$first, $second] = [(int) $m[1], (int) $m[2]];
            if ($first <= 12 && $second <= 12 && $first !== $second && null === $this->order) {
                return null;
            }
            $dayFirst = $first > 12 || (self::DAY_FIRST === $this->order && $second <= 12) || $first === $second;

            return $dayFirst ? self::made(self::year($m[3]), $second, $first, $m) : self::made(self::year($m[3]), $first, $second, $m);
        }
        if (1 === preg_match(self::DAY_NAMED, $text, $m) && isset(self::MONTHS[$m[2]])) {
            return self::made(self::year($m[3]), self::MONTHS[$m[2]], (int) $m[1], $m);
        }
        if (1 === preg_match(self::MONTH_NAMED, $text, $m) && isset(self::MONTHS[$m[1]])) {
            return self::made((int) $m[3], self::MONTHS[$m[1]], (int) $m[2], $m);
        }

        return null;
    }

    /** Whether the text is a date like 01/06/2026 that only the order of day and month could read. */
    public function needsOrder(string $text): bool
    {
        if (null !== $this->order || 1 !== preg_match(self::SLASHED, self::normal($text), $m)) {
            return false;
        }

        return (int) $m[1] <= 12 && (int) $m[2] <= 12 && (int) $m[1] !== (int) $m[2];
    }

    /**
     * A key cut to a part of the date, for grouping: day, week, month, quarter, year or weekday.
     */
    public static function part(string $key, string $part): string
    {
        $day = substr($key, 0, 10);
        $time = (int) strtotime($day.' 00:00:00 UTC');

        return match ($part) {
            'week' => gmdate('o', $time).'-W'.gmdate('W', $time),
            'month' => substr($key, 0, 7),
            'quarter' => substr($key, 0, 4).'-Q'.(intdiv((int) substr($key, 5, 2) - 1, 3) + 1),
            'year' => substr($key, 0, 4),
            'weekday' => gmdate('l', $time),
            default => $day,
        };
    }

    /** A cell as the patterns read it: lower case, single spaces, without a leading weekday; '' when it is too long for a date. */
    private static function normal(string $text): string
    {
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));

        return mb_strlen($text) > self::MAX_CHARS ? '' : (string) preg_replace(self::WEEKDAY, '', $text);
    }

    private static function year(string $digits): int
    {
        $year = (int) $digits;

        return 2 === \strlen($digits) ? $year + ($year < 70 ? 2000 : 1900) : $year;
    }

    /** @param array<int, string> $m the match, its clock time in groups 4 to 7 */
    private static function made(int $year, int $month, int $day, array $m): ?string
    {
        if ($year < 1000 || !checkdate($month, $day, $year)) {
            return null;
        }
        $key = sprintf('%04d-%02d-%02d', $year, $month, $day);
        if (!isset($m[4]) || '' === $m[4]) {
            return $key;
        }
        [$hour, $minute, $second] = [(int) $m[4], (int) $m[5], isset($m[6]) && '' !== $m[6] ? (int) $m[6] : null];
        $half = str_replace('.', '', $m[7] ?? '');
        if ('' !== $half) {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = ('pm' === $half ? 12 : 0) + $hour % 12;
        }
        if ($hour > 23 || $minute > 59 || ($second ?? 0) > 59) {
            return null;
        }

        return $key.sprintf(' %02d:%02d', $hour, $minute).(null === $second ? '' : sprintf(':%02d', $second));
    }
}
