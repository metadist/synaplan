<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Project;
use App\Realtime\Notifier\ProjectItemNotifier;
use App\Realtime\Notifier\ProjectStatusNotifier;
use App\Repository\ProjectItemRepository;

/**
 * Tells the open pages of the people in a project what changed. The others
 * hear only of what everybody sees, and never of the answer it came from.
 */
final readonly class ProjectLive
{
    public function __construct(
        private ProjectItemNotifier $items,
        private ProjectStatusNotifier $status,
        private ProjectItemRepository $stored,
        private ProjectMembers $members,
    ) {
    }

    /**
     * @param int                                                                 $userId    whose message or file it came from
     * @param int|null                                                            $messageId the answer the board changed after; null when a file was read
     * @param list<array{action: string, stage: int, item: string, kind: string}> $changes
     */
    public function wrote(Project $project, int $userId, ?int $messageId, array $changes): void
    {
        $this->items->wrote($project->getUuid(), $userId, $messageId, $changes);
        $others = [] === $changes ? [] : array_values(array_diff([$project->getUserId(), ...$this->members->idsOf($project)], [$userId]));
        if ([] === $others) {
            return;
        }
        $shared = $this->stored->sharedAmong((int) $project->getId(), array_column($changes, 'item'));
        $seen = array_values(array_filter($changes, static fn (array $change): bool => \in_array($change['item'], $shared, true)));
        foreach ($others as $other) {
            $this->items->wrote($project->getUuid(), $other, null, $seen);
        }
    }

    public function statusWritten(Project $project): void
    {
        foreach ([$project->getUserId(), ...$this->members->idsOf($project)] as $userId) {
            $this->status->wrote($project->getUuid(), $userId);
        }
    }
}
