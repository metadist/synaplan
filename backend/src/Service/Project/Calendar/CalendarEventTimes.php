<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Service\Project\Item\ProjectItemInput;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Property;

/**
 * Turns the events of one UID into dates as the board keeps them: a whole
 * event, a series, the next date of a series the board cannot hold, and
 * the occurrences that were changed one by one.
 */
final class CalendarEventTimes
{
    private const YEAR_MIN = 1970;
    private const YEAR_MAX = 2100;

    /** How far ahead two clocks have to agree for a series to keep its hour. */
    private const CLOCK_YEARS = 5;

    /**
     * @param CalendarFileSteps $steps of the file; its zones take from the same
     */
    public function __construct(
        private readonly CalendarFileZones $zones,
        private readonly \DateTimeZone $zone,
        private readonly \DateTimeImmutable $now,
        private readonly bool $cancels,
        private readonly CalendarFileSteps $steps,
    ) {
    }

    /**
     * @param list<VEvent> $events all with this UID
     *
     * @throws CalendarFileRefused
     */
    public function group(string $uid, array $events): ?CalendarEventGroup
    {
        $master = null;
        $moved = [];
        $originals = [];
        foreach ($events as $event) {
            try {
                $occurrence = $event->__get('RECURRENCE-ID');
                $read = $this->read($uid, $event, $occurrence instanceof Property ? $this->moment($occurrence)['utc'] : null);
            } catch (CalendarFileRefused $refused) {
                throw $refused;
            } catch (\Throwable) {
                continue;
            }
            if (null === $read->occurrence) {
                $master = null === $master || $read->version > $master[0]->version ? [$read, $event] : $master;
                continue;
            }
            $key = $read->occurrence->getTimestamp();
            if (!isset($moved[$key]) || $read->version > $moved[$key]->version) {
                $moved[$key] = $read;
            }
            $originals[$key] = true;
        }
        $single = [] === $moved ? null : new CalendarEventGroup($uid, null, null, array_values($moved), []);
        if (null === $master) {
            return $single;
        }
        try {
            return $this->withMaster($uid, $master[0], $master[1], $moved, $originals);
        } catch (CalendarFileRefused $refused) {
            throw $refused;
        } catch (\Throwable) {
            // A series nobody can follow (a rule that ends on the 99th, a date after the last year) is left out; its single days stay.
            return $single;
        }
    }

    /**
     * @param array<int, CalendarEvent> $moved     by original start
     * @param array<int, true>          $originals
     *
     * @throws \Throwable when the series cannot be followed: the library answers an odd rule or date with errors of many kinds
     */
    private function withMaster(string $uid, CalendarEvent $whole, VEvent $event, array $moved, array $originals): CalendarEventGroup
    {
        $rule = trim((string) $event->__get('RRULE'));
        $hasMore = [] !== $event->select('RDATE');
        if (('' === $rule && !$hasMore) || null === $whole->span->startAt) {
            return new CalendarEventGroup($uid, $whole, null, array_values($moved), []);
        }
        if ($whole->cancelled) {
            // A cancelled series is gone as a whole, whatever its rule: the board may hold one date of it only.
            return new CalendarEventGroup($uid, $whole, null, array_values($moved), []);
        }
        $start = $this->moment($event->__get('DTSTART') ?? throw new \UnexpectedValueException('no start'));
        $excluded = $this->moments($event, 'EXDATE');
        $more = $this->moments($event, 'RDATE');
        $series = new CalendarSeriesRule('' === $rule ? 'FREQ=DAILY;COUNT=1' : $rule, $start['local'], $whole->span->allDay, $this->now);
        $held = [] === $more && ($whole->span->allDay || $this->keepsHour($start['zone'], $whole->span->startAt)) ? $series->forBoard() : null;
        $whole = null === $held ? null : $whole->with(['rrule' => $held]);

        $left = $originals;
        foreach ($excluded as $at) {
            $left[$at->getTimestamp()] = true;
        }
        $first = $this->first($uid, $event, $series, $more, $left);
        $ahead = array_filter([$first, ...$moved], static fn (?CalendarEvent $event): bool => null !== $event && !$event->cancelled && !$event->span->over);
        usort($ahead, static fn (CalendarEvent $a, CalendarEvent $b): int => $a->span->startAt <=> $b->span->startAt);
        $next = $ahead[0] ?? null;

        return new CalendarEventGroup(
            $uid,
            $whole?->with(['span' => $whole->span->over(null === $next)]),
            $next?->with(['fromSeries' => true]),
            array_values($moved),
            $excluded,
            [] !== $left,
        );
    }

    /**
     * The next occurrence that stands as the series has it.
     *
     * @param list<\DateTimeImmutable> $more further original starts
     * @param array<int, true>         $left original starts that are left out or stand elsewhere
     */
    private function first(string $uid, VEvent $event, CalendarSeriesRule $series, array $more, array $left): ?CalendarEvent
    {
        $allDay = $this->isAllDay($event);
        $at = fn (\DateTimeImmutable $original): CalendarEvent => $this->read($uid, $event, self::utc($original, $allDay), $original);
        // Asked at every step of a series: only when it is, not what it says.
        $passed = fn (\DateTimeImmutable $original): bool => isset($left[self::utc($original, $allDay)->getTimestamp()]) || ($this->span($event, $original)->over ?? true);
        $date = $series->next($passed, $this->steps);
        $date = null === $date ? null : CalendarFileZones::firstOf($date);
        $coming = array_values(array_filter(null === $date ? $more : [$date, ...$more], static fn (\DateTimeImmutable $original): bool => !$passed($original)));
        // Only the one that comes first is read with its texts: a file may name extra dates by the ten thousand.
        usort($coming, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => self::utc($a, $allDay) <=> self::utc($b, $allDay));

        return [] === $coming ? null : $at($coming[0]);
    }

    /**
     * @param \DateTimeImmutable|null $occurrence as it is stored
     * @param \DateTimeImmutable|null $start      in place of the event's own start, in its zone
     */
    private function read(string $uid, VEvent $event, ?\DateTimeImmutable $occurrence, ?\DateTimeImmutable $start = null): CalendarEvent
    {
        $cancelled = $this->cancels || 'CANCELLED' === strtoupper(trim((string) $event->__get('STATUS')));
        $span = $this->span($event, $start);
        if (null === $span && !$cancelled) {
            throw new \UnexpectedValueException('an event without a start');
        }

        return new CalendarEvent(
            $uid,
            $occurrence,
            self::version($event),
            $cancelled,
            new CalendarEventWords(
                self::line((string) $event->__get('SUMMARY'), ProjectItemInput::TITLE_MAX),
                self::text((string) $event->__get('DESCRIPTION'), ProjectItemInput::DETAIL_MAX),
                self::line((string) $event->__get('LOCATION'), ProjectItemInput::PLACE_MAX) ?: null,
            ),
            $span ?? new CalendarEventSpan(null, null, false, false),
            organizer: CalendarOrganizer::hash($event),
        );
    }

    /**
     * When an event is, or one of its occurrences; null for an event without a start.
     *
     * @param \DateTimeImmutable|null $start in place of the event's own start, in its zone
     */
    private function span(VEvent $event, ?\DateTimeImmutable $start): ?CalendarEventSpan
    {
        $written = $event->__get('DTSTART');
        if (!$written instanceof Property) {
            return null;
        }
        $own = $this->moment($written);
        $from = $start ?? $own['local'];
        $end = $this->end($event, $own['local'], $from, 8 === \strlen(trim((string) $written)));
        $year = (int) $from->format('Y');
        if ($year < self::YEAR_MIN || $year > self::YEAR_MAX || (null !== $end && (int) $end->format('Y') > self::YEAR_MAX)) {
            throw new \UnexpectedValueException('an event out of range');
        }
        $allDay = $this->isAllDay($event);
        if ($allDay) {
            // A file names the day after the last one, the board the last day.
            $from = self::utc($from, true);
            $end = null === $end ? null : self::utc($end, true)->modify('-1 day');
        }
        $startAt = self::utc($from, $allDay);
        $endAt = null !== $end && $end > $from ? self::utc($end, $allDay) : null;

        return new CalendarEventSpan($startAt, $endAt, $allDay, self::isOver($startAt, $endAt, $allDay, $this->now, $this->zone), $own['known']);
    }

    /** The end as written, moved along with the start of an occurrence, in the zone of the start. */
    private function end(VEvent $event, \DateTimeImmutable $own, \DateTimeImmutable $from, bool $days): ?\DateTimeImmutable
    {
        $written = $event->__get('DTEND');
        if ($written instanceof Property) {
            $end = $this->moment($written)['local'];
            if ($from == $own) {
                return $end;
            }

            return $days
                ? $from->modify(\sprintf('+%d days', (int) $own->diff($end)->days))
                : $from->setTimestamp($from->getTimestamp() + $end->getTimestamp() - $own->getTimestamp());
        }
        $duration = trim((string) $event->__get('DURATION'));

        return '' === $duration ? null : $from->add(DateTimeParser::parseDuration($duration));
    }

    /**
     * @return array{local: \DateTimeImmutable, utc: \DateTimeImmutable, zone: \DateTimeZone, known: bool}
     */
    private function moment(Property $time): array
    {
        $written = trim((string) $time);
        if (8 === \strlen($written)) {
            $day = DateTimeParser::parseDate($written);

            return ['local' => $day, 'utc' => $day, 'zone' => $day->getTimezone(), 'known' => true];
        }
        $moment = $this->zones->moment($written, (string) $time['TZID']);

        return ['local' => $moment['at'], 'utc' => self::utc($moment['at'], false), 'zone' => $moment['zone'], 'known' => $moment['known']];
    }

    /**
     * @return list<\DateTimeImmutable>
     */
    private function moments(VEvent $event, string $name): array
    {
        $moments = [];
        foreach ($event->select($name) as $times) {
            foreach ($times instanceof Property ? $times->getParts() : [] as $written) {
                $written = (string) $written;
                $moments[] = 8 === \strlen($written)
                    ? DateTimeParser::parseDate($written)
                    : $this->zones->moment($written, (string) $times['TZID'])['at'];
            }
        }

        return $moments;
    }

    /** Outlook writes some all-day events as midnight to midnight and says so beside it. */
    private function isAllDay(VEvent $event): bool
    {
        $start = $event->__get('DTSTART');

        return $start instanceof Property
            && (8 === \strlen(trim((string) $start)) || 'TRUE' === strtoupper(trim((string) $event->__get('X-MICROSOFT-CDO-ALLDAYEVENT'))));
    }

    /** An all-day date lasts to the end of its last day where the project is. */
    public static function isOver(\DateTimeImmutable $start, ?\DateTimeImmutable $end, bool $allDay, \DateTimeImmutable $now, \DateTimeZone $zone): bool
    {
        $last = $end ?? $start;

        return $allDay ? $last->format('Y-m-d') < $now->setTimezone($zone)->format('Y-m-d') : $last < $now;
    }

    /** A series is kept in the project's zone: it stays right only where both clocks change together. */
    private function keepsHour(\DateTimeZone $theirs, \DateTimeImmutable $start): bool
    {
        if ($theirs->getName() === $this->zone->getName()) {
            return true;
        }
        $from = max($start->getTimestamp(), $this->now->getTimestamp() - 366 * 86400);
        $until = max($from, $this->now->getTimestamp()) + self::CLOCK_YEARS * 366 * 86400;
        $offsets = static fn (\DateTimeZone $zone): array => array_map(
            static fn (array $t): array => [$t['ts'], $t['offset']],
            $zone->getTransitions($from, $until) ?: [['ts' => $from, 'offset' => (new \DateTimeImmutable('@'.$from))->setTimezone($zone)->getOffset()]],
        );

        return $offsets($theirs) === $offsets($this->zone);
    }

    private static function utc(\DateTimeImmutable $at, bool $allDay): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        return $allDay ? new \DateTimeImmutable($at->format('Y-m-d').' 00:00:00', $utc) : $at->setTimezone($utc);
    }

    private static function version(VEvent $event): string
    {
        $sequence = min(max(0, (int) (string) $event->__get('SEQUENCE')), 999_999_999);
        $changed = trim((string) $event->__get('LAST-MODIFIED')) ?: trim((string) $event->__get('DTSTAMP'));

        return \sprintf('%09d-%s', $sequence, 1 === preg_match('/^\d{8}T\d{6}/', $changed, $match) ? $match[0] : '00000000T000000');
    }

    private static function line(string $text, int $max): string
    {
        return self::cut(trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', mb_scrub($text, 'UTF-8'))), $max);
    }

    private static function text(string $text, int $max): ?string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
        $text = trim((string) preg_replace(['/[^\P{Cc}\n]/u', '/\n{3,}/'], ['', "\n\n"], $text));

        return '' === $text ? null : self::cut($text, $max);
    }

    private static function cut(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text;
    }
}
