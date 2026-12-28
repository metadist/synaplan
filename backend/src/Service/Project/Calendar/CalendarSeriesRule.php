<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Service\Project\Item\RecurrenceRule;
use App\Service\Project\ProjectException;
use Sabre\VObject\InvalidDataException;
use Sabre\VObject\Recur\RRuleIterator;

/**
 * The repetition of an event in a calendar file: whether the board can hold
 * it as it is, and when it takes place next.
 *
 * Only rules the iterator walks correctly are walked, and only in bounded
 * steps: a rule from outside may repeat every second or never come true.
 */
final class CalendarSeriesRule
{
    /** Per file, shared by its events: ten years of 136 daily series. */
    public const STEPS_PER_FILE = 500_000;

    /** Looking through a month or a year costs this many times what a day or a week costs. */
    private const STEPS_OF_A_MONTH = 10;

    /** A rule that has not come true by then never does. */
    private const YEARS_AHEAD = 30;
    /** Every month has it, February in a leap year too. */
    private const SURE_DAY = 29;
    private const DAY_OF_MONTH = '-?([1-9]|[12]\d|3[01])';
    private const VALUES = [
        'BYDAY' => '[+-]?[1-5]?(MO|TU|WE|TH|FR|SA|SU)',
        'BYMONTHDAY' => self::DAY_OF_MONTH,
        'BYMONTH' => '([1-9]|1[0-2])',
        'BYSETPOS' => self::DAY_OF_MONTH,
    ];

    /** Which parts the iterator honours, per frequency; it leaves out any other without a word. */
    private const WALKED = [
        'DAILY' => ['BYDAY'],
        'WEEKLY' => ['BYDAY'],
        'MONTHLY' => ['BYDAY', 'BYMONTHDAY', 'BYSETPOS'],
        'YEARLY' => ['BYMONTH', 'BYDAY', 'BYMONTHDAY', 'BYSETPOS'],
    ];
    private const PLAIN_DAYS = '/^(MO|TU|WE|TH|FR|SA|SU)(,(MO|TU|WE|TH|FR|SA|SU))*$/';
    private const MAX_INTERVAL = 999;

    /** @var array<string, string> */
    private array $parts = [];

    public function __construct(string $rule, private readonly \DateTimeImmutable $start, private readonly bool $allDay)
    {
        foreach (explode(';', strtoupper(trim($rule))) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ('' !== $key) {
                $this->parts[$key] = $value;
            }
        }
        $this->dropWhatSaysNothing();
    }

    /** The rule as the board keeps it, null when it cannot. */
    public function forBoard(): ?string
    {
        if (\in_array($this->parts['FREQ'] ?? '', ['DAILY', 'WEEKLY'], true) && !$this->hasPlainDays()) {
            return null;
        }
        // In a year without a month the week days count through the whole year.
        if ('YEARLY' === ($this->parts['FREQ'] ?? '') && isset($this->parts['BYDAY'])) {
            return null;
        }
        try {
            return RecurrenceRule::normalize(self::written($this->parts));
        } catch (ProjectException) {
            return null;
        }
    }

    /**
     * The original starts from the first one that is not over, in order.
     *
     * @param \Closure(\DateTimeImmutable): bool $isOver
     * @param int                                $steps  what is left of the file's steps; counted down
     *
     * @return \DateTimeImmutable|null null when the series is over; of a rule that is not walked only the start is looked at
     *
     * @throws CalendarFileRefused
     */
    public function next(\Closure $isOver, int &$steps): ?\DateTimeImmutable
    {
        if (!$this->isWalked()) {
            return $isOver($this->start) ? null : $this->start;
        }
        try {
            $dates = new RRuleIterator($this->bounded(), $this->start);
        } catch (InvalidDataException) {
            return $isOver($this->start) ? null : $this->start;
        }
        $cost = \in_array($this->parts['FREQ'], ['MONTHLY', 'YEARLY'], true) ? self::STEPS_OF_A_MONTH : 1;
        while ($dates->valid() && null !== $current = $dates->current()) {
            $steps -= $cost;
            if ($steps < 0) {
                throw new CalendarFileRefused(CalendarFileRefusal::TooMany, 'the repetitions of the file take too many steps');
            }
            $date = \DateTimeImmutable::createFromInterface($current);
            if (!$isOver($date)) {
                return $date;
            }
            $dates->next();
        }

        return null;
    }

    /**
     * The rule with an end: the library looks for the next date of one
     * without an end up to the year 9999.
     */
    private function bounded(): string
    {
        $end = max($this->start, new \DateTimeImmutable('today'))->modify(\sprintf('+%d years', self::YEARS_AHEAD))->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $until = $this->parts['UNTIL'] ?? $end;

        return self::written(['UNTIL' => min($until, $end)] + $this->parts);
    }

    private function isWalked(): bool
    {
        $frequency = $this->parts['FREQ'] ?? '';
        $by = array_filter(array_keys($this->parts), static fn (string $key): bool => str_starts_with($key, 'BY'));
        if (!isset(self::WALKED[$frequency]) || [] !== array_diff($by, self::WALKED[$frequency])) {
            return false;
        }
        foreach ($by as $key) {
            if (1 !== preg_match('/^'.self::VALUES[$key].'(,'.self::VALUES[$key].')*$/', $this->parts[$key])) {
                return false;
            }
        }
        $interval = (int) ($this->parts['INTERVAL'] ?? 1);
        if ($interval < 1 || $interval > self::MAX_INTERVAL) {
            return false;
        }

        return match ($frequency) {
            // Every so many days and only on some week days may never come true.
            'DAILY' => !isset($this->parts['BYDAY']) || (1 === $interval && $this->hasPlainDays()),
            'WEEKLY' => $this->hasPlainDays(),
            'YEARLY' => $this->comesTrueYearly(array_values($by)),
            default => true,
        };
    }

    /**
     * The library looks for a yearly date up to the year 9999, so one that
     * may never come is not looked for: 30 February, Monday the 30th, the
     * ninth of four Mondays.
     *
     * @param list<string> $by
     */
    private function comesTrueYearly(array $by): bool
    {
        if ([] === $by) {
            return true;
        }
        $days = explode(',', $this->parts['BYDAY'] ?? '');
        $daysOfMonth = array_map(static fn (string $day): int => abs((int) $day), explode(',', $this->parts['BYMONTHDAY'] ?? '1'));
        $places = array_map(static fn (string $place): int => abs((int) $place), explode(',', $this->parts['BYSETPOS'] ?? '1'));

        return isset($this->parts['BYMONTH'])
            && !isset($this->parts['BYDAY'], $this->parts['BYMONTHDAY'])
            && min($daysOfMonth) <= self::SURE_DAY
            && (!isset($this->parts['BYSETPOS']) || (isset($this->parts['BYDAY']) && $this->hasPlainDays() && min($places) <= 4 * \count($days)));
    }

    /** @param array<string, string> $parts */
    private static function written(array $parts): string
    {
        return implode(';', array_map(static fn (string $key, string $value): string => $key.'='.$value, array_keys($parts), $parts));
    }

    private function hasPlainDays(): bool
    {
        return !isset($this->parts['BYDAY']) || 1 === preg_match(self::PLAIN_DAYS, $this->parts['BYDAY']);
    }

    /**
     * Calendar programs write out what the start says already: the day of
     * the month, the month, the first day of the week. Without it, more
     * series fit on the board.
     */
    private function dropWhatSaysNothing(): void
    {
        $frequency = $this->parts['FREQ'] ?? '';
        if ('WEEKLY' !== $frequency || 'MO' === ($this->parts['WKST'] ?? '') || 1 === (int) ($this->parts['INTERVAL'] ?? 1)) {
            unset($this->parts['WKST']);
        }
        if ('1' === ($this->parts['INTERVAL'] ?? '')) {
            unset($this->parts['INTERVAL']);
        }
        $sameDay = ($this->parts['BYMONTHDAY'] ?? '') === $this->start->format('j');
        $sameMonth = ($this->parts['BYMONTH'] ?? '') === $this->start->format('n');
        if ('MONTHLY' === $frequency && $sameDay && !isset($this->parts['BYDAY'])) {
            unset($this->parts['BYMONTHDAY']);
        }
        if ('YEARLY' === $frequency && $sameMonth && !isset($this->parts['BYDAY']) && ($sameDay || !isset($this->parts['BYMONTHDAY']))) {
            unset($this->parts['BYMONTH'], $this->parts['BYMONTHDAY']);
        }
        $this->endLikeTheStart();
    }

    /** The end is written like the start: a day for an all-day series, else a moment in UTC; a day alone counts to its end. */
    private function endLikeTheStart(): void
    {
        if (1 !== preg_match('/^(\d{8})(?:T(\d{6})(Z?))?$/', $this->parts['UNTIL'] ?? '', $until)) {
            return;
        }
        [, $day, $time, $isUtc] = [...$until, '', ''];
        $utc = new \DateTimeZone('UTC');
        $zone = $this->start->getTimezone();
        if ($this->allDay) {
            $this->parts['UNTIL'] = $day;
        } elseif ('' === $isUtc) {
            $this->parts['UNTIL'] = (new \DateTimeImmutable($day.'T'.('' === $time ? '235959' : $time), $zone))->setTimezone($utc)->format('Ymd\THis\Z');
        }
    }
}
