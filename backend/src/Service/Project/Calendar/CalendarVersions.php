<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;
use App\Service\Project\Item\ProjectItemQuestions;

/**
 * Whether an event says something new about a date (`03` §21). Only the
 * version the date holds sets the bar. One that waits for an answer or was
 * refused is not asked again, and holds nothing back: a file cannot prove
 * who sent it, so a high number alone must not count.
 */
final readonly class CalendarVersions
{
    /** @param array<int, int> $changes how often the time of each date changed, by its id */
    public function __construct(private array $changes)
    {
    }

    public function isNews(CalendarEvent $event, ProjectItem $item): bool
    {
        $version = $event->seenAs();

        return strcmp($version, $this->held($event, $item)) > 0
            && $version !== $item->getSourceRefused()
            && !\in_array($version, array_map(ProjectItemQuestions::versionOf(...), ProjectItemQuestions::of($item)), true);
    }

    public function isOlder(CalendarEvent $event, ProjectItem $item): bool
    {
        return strcmp($event->seenAs(), $this->held($event, $item)) < 0;
    }

    /** An event under the date's own id is a file the project wrote: it counts by how the date changed since. */
    private function held(CalendarEvent $event, ProjectItem $item): string
    {
        $held = (string) $item->getSourceVersion();
        if (strtolower($event->uid) !== $item->getUuid()) {
            return $held;
        }
        $own = \sprintf('%09d-%s', $this->changes[(int) $item->getId()] ?? 0, $item->getUpdated()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis'));

        return $item->getSourceUid() === $event->uidHash() ? max($held, $own) : $own;
    }
}
