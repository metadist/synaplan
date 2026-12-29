<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;

/**
 * Which date of the project each event of a calendar file stands for
 * (`03` §21). An event is the same as a date when its UID is the one the
 * date came with, or the date's own. One occurrence of a series is known
 * by its original start beside the UID, and never touches the date that
 * stands for the whole series.
 */
final readonly class CalendarProposalPlan
{
    public function __construct(private \DateTimeImmutable $now, private \DateTimeZone $zone)
    {
    }

    /**
     * @param list<ProjectItem> $held the project's dates that stand for this event or a part of it
     *
     * @return list<CalendarProposal>
     */
    public function of(CalendarEventGroup $group, array $held): array
    {
        $whole = null;
        $parts = [];
        foreach ($held as $item) {
            $occurrence = strtolower($group->uid) === $item->getUuid() ? null : $item->getSourceOccurrence();
            if (null === $occurrence) {
                $whole ??= $item;
            } else {
                $parts[$occurrence->getTimestamp()] ??= $item;
            }
        }
        if (null !== $whole) {
            return $this->besideWhole($group, $whole, $parts);
        }

        return [] === $parts ? self::fresh($group) : $this->besideParts($group, $parts);
    }

    /** @return list<CalendarProposal> */
    private static function fresh(CalendarEventGroup $group): array
    {
        $whole = $group->whole;
        if (null !== $whole && ($whole->cancelled || $whole->span->over)) {
            return [];
        }
        if (null !== $whole && !$group->exceptions) {
            return [new CalendarProposal($whole)];
        }
        if (null !== $group->next) {
            return [new CalendarProposal($group->next)];
        }

        return self::coming($group);
    }

    /**
     * @param array<int, ProjectItem> $parts by original start
     *
     * @return list<CalendarProposal>
     */
    private function besideWhole(CalendarEventGroup $group, ProjectItem $item, array $parts): array
    {
        $event = $group->whole ?? $group->next;
        $plan = null === $event ? [] : [new CalendarProposal($event->with(['occurrence' => null]), $item)];
        foreach ($group->moved as $part) {
            $own = $parts[self::key($part)] ?? null;
            if (null !== $own) {
                $plan[] = new CalendarProposal($part, $own);
            } elseif (!$part->cancelled && !$part->span->over && ProjectItem::STATE_DROPPED !== $item->getState()) {
                $plan[] = new CalendarProposal($part, replaces: null === $item->getRrule() ? null : $part->occurrence);
            }
        }

        return $plan;
    }

    /**
     * @param array<int, ProjectItem> $parts by original start
     *
     * @return list<CalendarProposal>
     */
    private function besideParts(CalendarEventGroup $group, array $parts): array
    {
        if (true === $group->whole?->cancelled) {
            return array_map(static fn (ProjectItem $item): CalendarProposal => new CalendarProposal($group->whole->with(['occurrence' => $item->getSourceOccurrence()]), $item), array_values($parts));
        }
        $plan = [];
        foreach ($group->moved as $part) {
            if (isset($parts[self::key($part)])) {
                $plan[self::key($part)] = new CalendarProposal($part, $parts[self::key($part)]);
            }
        }
        $any = $group->whole ?? $group->next;
        foreach ($group->excluded as $start) {
            $key = $start->getTimestamp();
            if (null !== $any && isset($parts[$key])) {
                $plan[$key] ??= new CalendarProposal($any->with(['occurrence' => $start])->cancelled(), $parts[$key]);
            }
        }
        if (null === $any) {
            return [...array_values($plan), ...array_filter(self::coming($group), static fn (CalendarProposal $new): bool => !isset($parts[self::key($new->event)]))];
        }
        if (null === $group->next || isset($plan[self::key($group->next)])) {
            return array_values($plan);
        }

        return [...array_values($plan), ...$this->next($group->next, array_diff_key($parts, $plan))];
    }

    /**
     * The next date of a series the project holds single dates of: the one
     * it has already, that one at its new time when the series moved, or
     * another one once those it has are over.
     *
     * @param array<int, ProjectItem> $parts those the file says nothing else about, by original start
     *
     * @return list<CalendarProposal>
     */
    private function next(CalendarEvent $next, array $parts): array
    {
        if (isset($parts[self::key($next)])) {
            return [new CalendarProposal($next, $parts[self::key($next)])];
        }
        $day = $this->day($next->occurrence);
        $left = array_filter($parts, fn (ProjectItem $item): bool => ProjectItem::STATE_DROPPED !== $item->getState() && !$this->isOver($item));
        ksort($left);
        foreach ($left as $item) {
            if ($this->day($item->getSourceOccurrence()) === $day) {
                return [new CalendarProposal($next, $item)];
            }
        }
        if ([] === $left) {
            return [new CalendarProposal($next)];
        }
        $first = array_key_first($left);

        // The series has no such date any more, or it would be the next one.
        return $first < self::key($next) ? [new CalendarProposal($next, $left[$first])] : [];
    }

    /** @return list<CalendarProposal> the occurrences of a file that names no series */
    private static function coming(CalendarEventGroup $group): array
    {
        $coming = array_filter($group->moved, static fn (CalendarEvent $part): bool => !$part->cancelled && !$part->span->over);

        return array_map(static fn (CalendarEvent $part): CalendarProposal => new CalendarProposal($part), array_values($coming));
    }

    public function isOver(ProjectItem $item): bool
    {
        $start = $item->getStartAt();

        return null === $item->getRrule() && null !== $start && CalendarEventTimes::isOver($start, $item->getEndAt(), $item->isAllDay(), $this->now, $this->zone);
    }

    private function day(?\DateTimeImmutable $at): ?string
    {
        return $at?->setTimezone($this->zone)->format('Y-m-d');
    }

    private static function key(CalendarEvent $event): int
    {
        return $event->occurrence?->getTimestamp() ?? 0;
    }
}
