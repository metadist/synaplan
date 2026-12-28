<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use Sabre\VObject\Component\VCalendar;

/**
 * Describes a time zone inside a calendar file (VTIMEZONE, RFC 5545
 * §3.6.5). A repeating date keeps its hour across a clock change only when
 * it names its zone, and a zone that is named has to be described.
 *
 * A clock that changes by the same rule every year is written as that
 * rule, so it holds for a series without an end. A zone without such a
 * rule gets every change of the coming years.
 */
final class CalendarZone
{
    /** After 28 years the weekdays fall on the same days again: a rule that holds that long holds. */
    private const YEARS = 28;
    private const WEEKDAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];
    private const LOCAL = 'Ymd\THis';

    private function __construct()
    {
    }

    /**
     * @param \DateTimeImmutable $from the first moment the file names in this zone
     */
    public static function describe(VCalendar $calendar, \DateTimeZone $zone, \DateTimeImmutable $from, \DateTimeImmutable $now): void
    {
        $component = $calendar->createComponent('VTIMEZONE', ['TZID' => $zone->getName()], false);
        $first = $from->modify('-1 year')->getTimestamp();
        $tail = max($from->getTimestamp(), $now->getTimestamp());
        $changes = self::changes($zone, $first, $tail + self::YEARS * 366 * 86400);

        $regular = array_values(array_filter($changes, static fn (array $c): bool => $c['at'] >= $tail - 366 * 86400));
        $rules = self::yearly($regular);
        $single = null === $rules ? $changes : array_values(array_filter($changes, static fn (array $c): bool => $c['at'] < $tail - 366 * 86400));

        if (null === $rules || [] !== $single) {
            // Not from the transitions: a zone that is only an offset ("+02:00") has none.
            $start = $zone->getOffset((new \DateTimeImmutable())->setTimestamp($first));
            self::observance($calendar, $component, false, $first, $start, $start, null);
        }
        foreach ($single as $change) {
            self::observance($calendar, $component, $change['dst'], $change['at'], $change['before'], $change['after'], null);
        }
        foreach ($rules ?? [] as [$change, $rule]) {
            self::observance($calendar, $component, $change['dst'], $change['at'], $change['before'], $change['after'], $rule);
        }
        $calendar->add($component);
    }

    /**
     * @return list<array{at: int, dst: bool, before: int, after: int}>
     */
    private static function changes(\DateTimeZone $zone, int $from, int $to): array
    {
        $changes = [];
        $before = null;
        foreach ($zone->getTransitions($from, $to) ?: [] as $transition) {
            // The first entry is the state at the start, not a change.
            if (null !== $before && $before !== $transition['offset']) {
                $changes[] = ['at' => $transition['ts'], 'dst' => $transition['isdst'], 'before' => $before, 'after' => $transition['offset']];
            }
            $before = $transition['offset'];
        }

        return $changes;
    }

    /**
     * The changes as yearly rules, null when they follow none.
     *
     * @param list<array{at: int, dst: bool, before: int, after: int}> $changes
     *
     * @return list<array{0: array{at: int, dst: bool, before: int, after: int}, 1: string}>|null
     */
    private static function yearly(array $changes): ?array
    {
        $groups = [];
        foreach ($changes as $change) {
            $groups[$change['before'].'/'.$change['after'].'/'.gmdate('n', $change['at'] + $change['before'])][] = $change;
        }
        if (2 !== \count($groups)) {
            return null;
        }
        $rules = [];
        foreach ($groups as $group) {
            $rule = self::rule($group);
            if (null === $rule) {
                return null;
            }
            $rules[] = [$group[0], $rule];
        }

        return $rules;
    }

    /**
     * @param non-empty-list<array{at: int, dst: bool, before: int, after: int}> $changes one a year
     */
    private static function rule(array $changes): ?string
    {
        $seen = [];
        $year = null;
        foreach ($changes as $change) {
            $local = $change['at'] + $change['before'];
            $day = (int) gmdate('j', $local);
            $seen['weekday'][gmdate('w His', $local)] = true;
            $seen['nth'][intdiv($day - 1, 7) + 1] = true;
            $seen['last'][$day + 7 > (int) gmdate('t', $local) ? 1 : 0] = true;
            if (null !== $year && $year + 1 !== (int) gmdate('Y', $local)) {
                return null;
            }
            $year = (int) gmdate('Y', $local);
        }
        if (\count($changes) < self::YEARS || 1 !== \count($seen['weekday'])) {
            return null;
        }
        $nth = match (true) {
            [1] === array_keys($seen['last']) => -1,
            1 === \count($seen['nth']) => array_key_first($seen['nth']),
            default => null,
        };
        if (null === $nth) {
            return null;
        }
        $local = $changes[0]['at'] + $changes[0]['before'];

        return 'FREQ=YEARLY;BYMONTH='.gmdate('n', $local).';BYDAY='.$nth.self::WEEKDAYS[(int) gmdate('w', $local)];
    }

    private static function observance(VCalendar $calendar, \Sabre\VObject\Component $zone, bool $dst, int $at, int $before, int $after, ?string $rule): void
    {
        $fields = [
            'DTSTART' => gmdate(self::LOCAL, $at + $before),
            'TZOFFSETFROM' => self::offset($before),
            'TZOFFSETTO' => self::offset($after),
        ];
        if (null !== $rule) {
            $fields['RRULE'] = $rule;
        }
        $zone->add($calendar->createComponent($dst ? 'DAYLIGHT' : 'STANDARD', $fields, false));
    }

    private static function offset(int $seconds): string
    {
        $all = abs($seconds);
        $text = ($seconds < 0 ? '-' : '+').\sprintf('%02d%02d', intdiv($all, 3600), intdiv($all % 3600, 60));

        return 0 === $all % 60 ? $text : $text.\sprintf('%02d', $all % 60);
    }
}
