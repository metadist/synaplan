<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;
use App\Service\Project\Board\ProjectBoardWriter;

/**
 * The dates of a project that the events of one calendar file may stand
 * for, found by their UID or by when they are and what they are called.
 */
final class CalendarItemMatches
{
    /** @var array<string, list<ProjectItem>> by the hash of the UID they came with */
    private array $bySource = [];

    /** @var array<string, ProjectItem> */
    private array $byUuid = [];

    /** @var array<string, list<ProjectItem>> */
    private array $byStart = [];

    /**
     * @param list<ProjectItem> $dates
     * @param int|null          $mailId the mail the calendar file came in
     */
    public function __construct(array $dates, private readonly ?int $mailId)
    {
        foreach ($dates as $date) {
            $this->add($date);
        }
    }

    public function add(ProjectItem $date): void
    {
        $this->byUuid[$date->getUuid()] = $date;
        if (null !== $uid = $date->getSourceUid()) {
            $this->bySource[$uid][] = $date;
        }
        if (null !== $start = $date->getStartAt()) {
            $this->byStart[self::when($start, $date->isAllDay())][] = $date;
        }
    }

    /**
     * A UID is only ever compared as its hash, or with the id of a date of
     * this project: one that is written like a hash finds nothing. An event
     * another organizer names is another event, unless it has the date's own
     * id: the project wrote that one, and a calendar program may have put
     * its user into it.
     *
     * @return list<ProjectItem> the date with that id first, then those with the same organizer, then those where one side names none
     */
    public function of(CalendarEventGroup $group): array
    {
        $own = $this->byUuid[strtolower($group->uid)] ?? null;
        $by = $group->organizer();
        $found = array_values(array_filter(
            $this->bySource[hash('sha256', $group->uid)] ?? [],
            static fn (ProjectItem $date): bool => null === $by || null === $date->getSourceOrganizer() || $by === $date->getSourceOrganizer(),
        ));
        usort($found, static fn (ProjectItem $a, ProjectItem $b): int => ($b->getSourceOrganizer() === $by) <=> ($a->getSourceOrganizer() === $by));

        return null === $own || \in_array($own, $found, true) ? $found : [$own, ...$found];
    }

    /**
     * The date the board has for this event without knowing the event: the
     * same time under the same title, or, from the mail the file came in,
     * the same time under any title.
     */
    public function sameDate(CalendarEvent $event, string $title): ?ProjectItem
    {
        $title = ProjectBoardWriter::plain($title);
        $mail = null;
        foreach (null === $event->span->startAt ? [] : $this->byStart[self::when($event->span->startAt, $event->span->allDay)] ?? [] as $date) {
            if (ProjectBoardWriter::plain($date->getTitle()) === $title) {
                return $date;
            }
            if (null !== $this->mailId && null === $date->getSourceUid() && ProjectItem::SOURCE_FILE === $date->getSourceKind() && $this->mailId === $date->getSourceId()) {
                $mail ??= $date;
            }
        }

        return $mail;
    }

    private static function when(\DateTimeImmutable $start, bool $allDay): string
    {
        return $start->getTimestamp().($allDay ? 'd' : 't');
    }
}
