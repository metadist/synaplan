<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;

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
            && $version !== self::asked($item);
    }

    public function isOlder(CalendarEvent $event, ProjectItem $item): bool
    {
        return strcmp($event->seenAs(), $this->held($event, $item)) < 0;
    }

    /** Whether the event is later than the change from a calendar file that waits on the date. */
    public static function settles(CalendarEvent $event, ProjectItem $item): bool
    {
        return 0 === ($item->getProposedChange()['messageId'] ?? null) && strcmp($event->seenAs(), self::asked($item) ?? '') > 0;
    }

    private static function asked(ProjectItem $item): ?string
    {
        return $item->getProposedChange()['event']['version'] ?? null;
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
