<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\ProjectItem;
use App\Repository\ProjectItemLogRepository;
use App\Service\Project\Item\ProjectItemSnapshot;

/**
 * How often the time of a date changed: its SEQUENCE in a calendar file.
 * Counted from the item's log, so it only ever grows; an undo is a change
 * of its own.
 */
final readonly class ProjectDateVersions
{
    private const TIME = ['startAt', 'endAt', 'allDay', 'rrule'];

    public function __construct(private ProjectItemLogRepository $log)
    {
    }

    /**
     * @param list<ProjectItem> $dates
     *
     * @return array<int, int> item id => how often its time changed
     */
    public function of(array $dates): array
    {
        $changes = [];
        $times = [];
        $ids = array_map(static fn (ProjectItem $date): int => (int) $date->getId(), $dates);
        foreach ($this->log->beforeOfItems($ids) as [$id, $before]) {
            $time = self::time($before);
            $changes[$id] = ($changes[$id] ?? 0) + (isset($times[$id]) && $times[$id] !== $time ? 1 : 0);
            $times[$id] = $time;
        }
        foreach ($dates as $date) {
            $id = (int) $date->getId();
            $now = self::time(ProjectItemSnapshot::of($date));
            $changes[$id] = ($changes[$id] ?? 0) + (isset($times[$id]) && $times[$id] !== $now ? 1 : 0);
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<mixed>
     */
    private static function time(array $fields): array
    {
        return array_map(static fn (string $field): mixed => $fields[$field] ?? null, self::TIME);
    }
}
