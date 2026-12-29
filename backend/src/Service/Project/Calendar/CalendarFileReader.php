<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use Psr\Clock\ClockInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * Reads the events of a calendar file (RFC 5545) without knowing the
 * project. The file is untrusted: {@see CalendarFileText} bounds it before
 * it is parsed, {@see CalendarSeriesRule} bounds every repetition, and an
 * event that cannot be read is left out without taking the others along.
 */
final readonly class CalendarFileReader
{
    /** Answers of a guest and questions to the organiser say nothing about the date itself. */
    private const NOT_A_DATE = ['REPLY', 'REFRESH', 'COUNTER', 'DECLINECOUNTER'];

    public function __construct(private ClockInterface $clock)
    {
    }

    /**
     * @param \DateTimeZone $zone of the project: of a time that names none
     *
     * @return list<CalendarEventGroup> one per UID, in the order of the file
     *
     * @throws CalendarFileRefused
     */
    public function read(string $file, \DateTimeZone $zone, int $maxEvents): array
    {
        $calendar = self::parse(CalendarFileText::check($file, $maxEvents));
        $method = strtoupper(trim((string) $calendar->__get('METHOD')));
        if (\in_array($method, self::NOT_A_DATE, true)) {
            return [];
        }
        $byUid = [];
        foreach ($calendar->select('VEVENT') as $event) {
            if ($event instanceof VEvent) {
                $byUid['u:'.self::uid($event)][] = $event;
            }
        }
        $steps = new CalendarFileSteps();
        $times = new CalendarEventTimes(new CalendarFileZones($calendar, $zone, $steps), $zone, $this->clock->now(), 'CANCEL' === $method, $steps);

        $groups = [];
        foreach ($byUid as $uid => $events) {
            $group = $times->group(substr((string) $uid, 2), $events);
            if (null !== $group) {
                $groups[] = $group->ofOneOrganizer();
            }
        }

        return $groups;
    }

    private static function parse(string $text): VCalendar
    {
        try {
            $calendar = Reader::read($text, Reader::OPTION_FORGIVING | Reader::OPTION_IGNORE_INVALID_LINES);
        } catch (\Throwable $e) {
            // The library answers odd input with errors of many kinds, not only its own.
            throw new CalendarFileRefused(CalendarFileRefusal::Unreadable, 'the file is not a calendar: '.$e->getMessage(), $e);
        }
        if (!$calendar instanceof VCalendar) {
            throw new CalendarFileRefused(CalendarFileRefusal::Unreadable, 'the file is not a calendar');
        }

        return $calendar;
    }

    /** An event without the UID it must have gets one from what it says, so the same file read twice stays one event. */
    private static function uid(VEvent $event): string
    {
        $uid = trim((string) $event->__get('UID'));

        return '' !== $uid ? $uid : 'none:'.hash('sha256', $event->__get('SUMMARY')."\n".$event->__get('DTSTART'));
    }
}
