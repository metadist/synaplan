<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;

/**
 * What an event says differently from the date that stands for it: start,
 * end, all day, repetition, title and place. Nothing else counts as a
 * change (`03` §21).
 */
final class CalendarEventDiff
{
    /**
     * @return array<string, mixed> the changed fields as the API takes them
     */
    public static function of(CalendarEvent $event, string $title, ProjectItem $item, \DateTimeZone $zone): array
    {
        $fields = [];
        if ($event->span->allDay !== $item->isAllDay() || $event->span->startAt != $item->getStartAt() || $event->span->endAt != self::end($item)) {
            $fields = self::times($event);
        }
        if (self::rule($event->rrule, $event->span->startAt, $event->span->allDay, $zone) !== self::rule($item->getRrule(), $item->getStartAt(), $item->isAllDay(), $zone)) {
            $fields['rrule'] = $event->rrule;
        }
        if (self::line($title) !== self::line($item->getTitle())) {
            $fields['title'] = $title;
        }
        if (self::line($event->words->place) !== self::line($item->getPlace())) {
            $fields['place'] = $event->words->place;
        }

        return $fields;
    }

    /** @return array{startAt: string|null, endAt: string|null, allDay: bool} */
    public static function times(CalendarEvent $event): array
    {
        $written = static fn (?\DateTimeImmutable $at): ?string => $at?->format($event->span->allDay ? 'Y-m-d' : \DateTimeInterface::ATOM);

        return ['startAt' => $written($event->span->startAt), 'endAt' => $written($event->span->endAt), 'allDay' => $event->span->allDay];
    }

    /** An end at the start says nothing, and a calendar file does not carry it. */
    private static function end(ProjectItem $item): ?\DateTimeImmutable
    {
        return $item->getEndAt() == $item->getStartAt() ? null : $item->getEndAt();
    }

    /** One spelling of the rules that mean the same: calendar programs name the weekday of the start or leave it out. */
    private static function rule(?string $rule, ?\DateTimeImmutable $start, bool $allDay, \DateTimeZone $zone): ?string
    {
        if (null === $rule || null === $start) {
            return $rule;
        }
        $parts = explode(';', ProjectCalendarWriter::rule($rule, $allDay, $zone));
        $day = strtoupper(substr(($allDay ? $start : $start->setTimezone($zone))->format('D'), 0, 2));
        if (\in_array('FREQ=WEEKLY', $parts, true)) {
            $parts = array_diff($parts, ['BYDAY='.$day]);
        }
        sort($parts);

        return implode(';', $parts);
    }

    private static function line(?string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }
}
