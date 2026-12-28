<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use Sabre\VObject\Component;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Recur\RRuleIterator;

/**
 * The clock of a time zone a calendar file describes itself: how far it is
 * from UTC at a local time. Each part of the description says from when on
 * a clock holds, once or every year from then on.
 *
 * A yearly part is walked from its start as far as a time asks, and what
 * was walked is kept. Outlook starts its zones in the year 1601, and a file
 * from outside may describe a zone in thousands of parts: every year walked
 * and every part looked at is a step of the file.
 */
final class CalendarZoneClock
{
    /** @var list<\DateTimeImmutable> the changes that happen once, in order, each moment once */
    private array $once = [];

    /** @var list<array{order: int, to: string}> the clock from each of them on, and where its part stands in the file */
    private array $onceTo = [];

    /** @var list<array{dates: RRuleIterator, onsets: list<\DateTimeImmutable>, order: int, to: string}> */
    private array $yearly = [];

    private function __construct()
    {
    }

    /**
     * @return self|null null when the description cannot be followed: a clock that is no offset, a part
     *                   without a start, a rule that is not yearly or that the library does not walk correctly
     */
    public static function of(Component $zone): ?self
    {
        $clock = new self();
        $once = [];
        foreach ([...$zone->select('STANDARD'), ...$zone->select('DAYLIGHT')] as $order => $part) {
            if (!$part instanceof Component) {
                continue;
            }
            $to = (string) $part->__get('TZOFFSETTO');
            if (1 !== preg_match('/^[+-](0\d|1[0-4])[0-5]\d/', $to)) {
                return null;
            }
            $to = substr($to, 0, 3).':'.substr($to, 3, 2);
            // The time of day is the start's; Lotus Notes writes it into the rule once more.
            $rule = trim((string) preg_replace('/(^|;)BY(HOUR|MINUTE|SECOND)=[^;]*/', '', strtoupper(trim((string) $part->__get('RRULE')))), ';');
            try {
                $start = DateTimeParser::parseDateTime(rtrim(trim((string) $part->__get('DTSTART')), 'Z'));
                if ('' === $rule) {
                    $once[] = ['at' => $start, 'order' => $order, 'to' => $to];
                    continue;
                }
                if (1 !== preg_match('/(^|;)FREQ=YEARLY(;|$)/', $rule) || !(new CalendarSeriesRule($rule, $start, false, $start))->isWalked()) {
                    return null;
                }
                $clock->yearly[] = ['dates' => new RRuleIterator($rule, $start), 'onsets' => [], 'order' => $order, 'to' => $to];
            } catch (\Throwable) {
                // The library answers an odd start or rule with errors of many kinds.
                return null;
            }
        }
        // Of two parts that begin at the same moment the one that stands first in the file counts.
        usort($once, static fn (array $a, array $b): int => [$a['at'], $a['order']] <=> [$b['at'], $b['order']]);
        foreach ($once as $change) {
            if ([] === $clock->once || $change['at'] > $clock->once[array_key_last($clock->once)]) {
                $clock->once[] = $change['at'];
                $clock->onceTo[] = ['order' => $change['order'], 'to' => $change['to']];
            }
        }

        return $clock;
    }

    /**
     * @param \DateTimeImmutable $local as the clock of the zone shows it
     *
     * @return \DateTimeZone|null the clock as an offset; null before the zone's first part begins
     *
     * @throws CalendarFileRefused
     */
    public function at(\DateTimeImmutable $local, CalendarFileSteps $steps): ?\DateTimeZone
    {
        $steps->take(\count($this->yearly));
        $place = self::lastUpTo($this->once, $local);
        $latest = null === $place ? null : ['at' => $this->once[$place], ...$this->onceTo[$place]];
        foreach (array_keys($this->yearly) as $part) {
            $onsets = $this->walked($part, $local, $steps);
            $place = self::lastUpTo($onsets, $local);
            if (null === $place) {
                continue;
            }
            $order = $this->yearly[$part]['order'];
            if (null === $latest || $onsets[$place] > $latest['at'] || ($onsets[$place] == $latest['at'] && $order < $latest['order'])) {
                $latest = ['at' => $onsets[$place], 'order' => $order, 'to' => $this->yearly[$part]['to']];
            }
        }

        return null === $latest ? null : new \DateTimeZone($latest['to']);
    }

    /**
     * @return list<\DateTimeImmutable> the moments a yearly part begins, from its start up to the time at least
     */
    private function walked(int $part, \DateTimeImmutable $local, CalendarFileSteps $steps): array
    {
        $dates = $this->yearly[$part]['dates'];
        while ($dates->valid() && null !== ($next = $dates->current()) && $next <= $local) {
            $steps->take(CalendarFileSteps::OF_A_MONTH);
            $this->yearly[$part]['onsets'][] = \DateTimeImmutable::createFromInterface($next);
            $dates->next();
        }

        return $this->yearly[$part]['onsets'];
    }

    /**
     * @param list<\DateTimeImmutable> $moments in order
     *
     * @return int|null the place of the last one that is not after the time
     */
    private static function lastUpTo(array $moments, \DateTimeImmutable $at): ?int
    {
        $found = null;
        for ($low = 0, $high = \count($moments) - 1; $low <= $high;) {
            $middle = intdiv($low + $high, 2);
            if ($moments[$middle] <= $at) {
                $found = $middle;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return $found;
    }
}
