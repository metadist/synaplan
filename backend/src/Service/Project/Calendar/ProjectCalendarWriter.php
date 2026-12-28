<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;
use Psr\Clock\ClockInterface;
use Sabre\VObject\Component\VCalendar;

/**
 * Writes dates of a project as iCalendar (RFC 5545): the one place where a
 * project's dates become a calendar file (`03` §21).
 *
 * A date carries its own id as UID, wherever it came from, so a calendar
 * that gets it twice shows it once. SEQUENCE is the number of times its
 * time changed, LAST-MODIFIED its last change, so a later file replaces an
 * earlier one. A single time is written in UTC; a repeating one in the
 * project's zone, or it would move by an hour with the clock.
 */
final readonly class ProjectCalendarWriter
{
    private const PRODID = '-//Synaplan//Projects//EN';
    private const DAY = 'Ymd';
    private const UTC_TIME = 'Ymd\THis\Z';

    public function __construct(private ClockInterface $clock)
    {
    }

    /**
     * @param list<ProjectItem> $dates   items of the kind date
     * @param array<int, int>   $changes item id => how often its time changed ({@see ProjectDateVersions})
     */
    public function write(array $dates, array $changes, \DateTimeZone $zone): string
    {
        $calendar = new VCalendar(['VERSION' => '2.0', 'PRODID' => self::PRODID, 'CALSCALE' => 'GREGORIAN'], false);
        $named = null;
        foreach ($dates as $date) {
            $start = $date->getStartAt();
            if (ProjectItem::KIND_DATE !== $date->getKind() || null === $start) {
                continue;
            }
            $this->event($calendar, $date, $start, $changes[(int) $date->getId()] ?? 0, $zone);
            if (null !== $date->getRrule() && !$date->isAllDay()) {
                $named = null === $named ? $start : min($named, $start);
            }
        }
        if (null !== $named && !self::isUtc($zone)) {
            CalendarZone::describe($calendar, $zone, $named, $this->clock->now());
        }

        return $calendar->serialize();
    }

    private function event(VCalendar $calendar, ProjectItem $date, \DateTimeImmutable $start, int $sequence, \DateTimeZone $zone): void
    {
        $changed = $date->getUpdated()->setTimezone(new \DateTimeZone('UTC'))->format(self::UTC_TIME);
        $event = $calendar->createComponent('VEVENT', [
            'UID' => $date->getUuid(),
            'DTSTAMP' => $changed,
            'LAST-MODIFIED' => $changed,
            'SEQUENCE' => (string) $sequence,
            'STATUS' => match ($date->getState()) {
                ProjectItem::STATE_PROPOSED => 'TENTATIVE',
                ProjectItem::STATE_DROPPED => 'CANCELLED',
                default => 'CONFIRMED',
            },
        ], false);

        $repeats = null !== $date->getRrule();
        $at = static function (string $name, \DateTimeImmutable $time) use ($event, $date, $repeats, $zone): void {
            $date->isAllDay()
                ? $event->add($name, $time->format(self::DAY), ['VALUE' => 'DATE'])
                : $event->add($name, $repeats ? $time->setTimezone($zone) : $time);
        };
        $at('DTSTART', $start);
        $end = $date->getEndAt();
        if (null !== $end && $date->isAllDay()) {
            // The board names the last day, a calendar file the day after it.
            $at('DTEND', $end->modify('+1 day'));
        } elseif (null !== $end && $end > $start) {
            $at('DTEND', $end);
        }
        if ($repeats) {
            $event->add('RRULE', self::rule((string) $date->getRrule(), $date->isAllDay(), $zone));
        }
        foreach (['SUMMARY' => $date->getTitle(), 'DESCRIPTION' => $date->getDetail(), 'LOCATION' => $date->getPlace(), 'CONTACT' => $date->getContact()] as $name => $text) {
            $text = self::text($text);
            if ('' !== $text) {
                $event->add($name, $text);
            }
        }
        $calendar->add($event);
    }

    /**
     * The rule with its end written like the start, as RFC 5545 wants it:
     * a day for an all-day date, else a moment in UTC. The board also
     * takes the other form.
     */
    private static function rule(string $rule, bool $allDay, \DateTimeZone $zone): string
    {
        return (string) preg_replace_callback('/(?<=UNTIL=)(\d{8})(T\d{6}Z)?/', static function (array $until) use ($allDay, $zone): string {
            $isDay = !isset($until[2]);
            if ($isDay === $allDay) {
                return $until[0];
            }
            $utc = new \DateTimeZone('UTC');

            return $isDay
                ? (new \DateTimeImmutable($until[1].' 23:59:59', $zone))->setTimezone($utc)->format(self::UTC_TIME)
                : (new \DateTimeImmutable($until[0], $utc))->setTimezone($zone)->format(self::DAY);
        }, $rule);
    }

    /** No control character but a line break gets into the file, whoever wrote the text. */
    private static function text(?string $text): string
    {
        return trim((string) preg_replace('/[^\P{Cc}\n]/u', '', mb_scrub((string) $text, 'UTF-8')));
    }

    private static function isUtc(\DateTimeZone $zone): bool
    {
        return \in_array($zone->getName(), ['UTC', 'GMT', 'Z', '+00:00'], true);
    }
}
