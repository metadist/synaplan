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
 * project's zone, or it would move by an hour with the clock. A task, which
 * only the subscription carries, is an all-day event on the day it is due.
 */
final readonly class ProjectCalendarWriter
{
    private const PRODID = '-//Synaplan//Projects//EN';
    private const DAY = 'Ymd';
    private const UTC_TIME = 'Ymd\THis\Z';
    /** How often a subscribed calendar is asked to look again; each program decides for itself. */
    private const REFRESH = 'PT1H';

    public function __construct(private ClockInterface $clock)
    {
    }

    /**
     * @param list<ProjectItem> $dates   items of the kind date
     * @param array<int, int>   $changes item id => how often its time changed ({@see ProjectDateVersions})
     */
    public function write(array $dates, array $changes, \DateTimeZone $zone): string
    {
        return $this->calendar([], array_filter($dates, static fn (ProjectItem $date): bool => ProjectItem::KIND_DATE === $date->getKind()), $changes, $zone);
    }

    /**
     * The calendar a person subscribed to: named after the project, with its
     * tasks that have a due day beside its dates.
     *
     * @param list<ProjectItem> $items   items of the kinds date and task
     * @param array<int, int>   $changes item id => how often its time changed ({@see ProjectDateVersions})
     */
    public function feed(string $name, array $items, array $changes, \DateTimeZone $zone): string
    {
        $name = str_replace("\n", ' ', self::text($name));

        return $this->calendar([
            'NAME' => $name,
            'X-WR-CALNAME' => $name,
            'X-PUBLISHED-TTL' => self::REFRESH,
        ], $items, $changes, $zone, self::REFRESH);
    }

    /**
     * @param array<string, string> $head    what the calendar says of itself
     * @param array<ProjectItem>    $items
     * @param array<int, int>       $changes
     */
    private function calendar(array $head, array $items, array $changes, \DateTimeZone $zone, ?string $refresh = null): string
    {
        $calendar = new VCalendar(['VERSION' => '2.0', 'PRODID' => self::PRODID, 'CALSCALE' => 'GREGORIAN'] + $head, false);
        if (null !== $refresh) {
            $calendar->add('REFRESH-INTERVAL', $refresh, ['VALUE' => 'DURATION']);
        }
        $named = null;
        foreach ($items as $date) {
            $start = ProjectItem::KIND_TASK === $date->getKind() ? self::dueDay($date, $zone) : $date->getStartAt();
            if (null === $start) {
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

        $isTask = ProjectItem::KIND_TASK === $date->getKind();
        $repeats = null !== $date->getRrule();
        $at = static function (string $name, \DateTimeImmutable $time) use ($event, $date, $isTask, $repeats, $zone): void {
            $isTask || $date->isAllDay()
                ? $event->add($name, $time->format(self::DAY), ['VALUE' => 'DATE'])
                : $event->add($name, $repeats ? $time->setTimezone($zone) : $time);
        };
        $at('DTSTART', $start);
        // What is due on a day does not make the person busy on it.
        if ($isTask) {
            $event->add('TRANSP', 'TRANSPARENT');
        }
        $end = $isTask ? null : $date->getEndAt();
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
    public static function rule(string $rule, bool $allDay, \DateTimeZone $zone): string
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

    /** The day a task is due on, where the project is; null without one. */
    private static function dueDay(ProjectItem $task, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $due = $task->getEndAt();

        return null === $due || $task->isAllDay() ? $due : $due->setTimezone($zone);
    }

    /**
     * No control character but a line break gets into the file, whoever wrote
     * the text. The two line breaks of Unicode are written as that one: some
     * readers end a line of the file at them.
     */
    private static function text(?string $text): string
    {
        $text = (string) preg_replace('/[\x{2028}\x{2029}]/u', "\n", mb_scrub((string) $text, 'UTF-8'));

        return trim((string) preg_replace('/[^\P{Cc}\n]/u', '', $text));
    }

    private static function isUtc(\DateTimeZone $zone): bool
    {
        return \in_array($zone->getName(), ['UTC', 'GMT', 'Z', '+00:00'], true);
    }
}
