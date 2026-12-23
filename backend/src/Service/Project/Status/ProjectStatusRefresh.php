<?php

declare(strict_types=1);

namespace App\Service\Project\Status;

use App\Entity\Project;
use App\Message\RefreshProjectStatusCommand;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Asks for a new status when someone opens a project and the page finds
 * its status of an earlier day, or finds none although something is open.
 * A status is written after a change; without this one a project that
 * nobody changes would say "is due tomorrow" for weeks. A project nobody
 * opens costs nothing.
 *
 * The page decides what an earlier day is, in the time of its screen. The
 * rules that keep the calls few are here: nothing is asked for while a
 * status is fresh, while a change still waits for its own status, when
 * nothing is open, or when it was asked for a moment ago.
 */
final readonly class ProjectStatusRefresh
{
    /** A status this young is not written again, and so long one asking holds for all. */
    public const FRESH_SECONDS = 300;

    private const LOCK_PREFIX = 'project-status-asked-';

    /** A change this young still has its own message under way: twice the wait of `ProjectStatusTrigger`. */
    private const PENDING_SECONDS = 60;

    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemLogRepository $logs,
        private LockFactory $locks,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool whether a new status is under way
     */
    public function ask(Project $project, int $viewerId): bool
    {
        $projectId = (int) $project->getId();
        $now = $this->clock->now()->getTimestamp();
        $at = $project->getStatusAt();
        if (null !== $at && $at->getTimestamp() > $now - self::FRESH_SECONDS) {
            return false;
        }
        $latest = $this->logs->latestOf($projectId, ProjectStatusTrigger::ACTIONS);
        if (null === $latest || $latest->getCreated()->getTimestamp() > $now - self::PENDING_SECONDS) {
            return false;
        }
        if ([] === $this->items->openForStatus($projectId, 1)) {
            return false;
        }
        // Held until it runs out: whoever asks next within that time gets the status this one writes.
        if (!$this->locks->createLock(self::LOCK_PREFIX.$projectId, self::FRESH_SECONDS, false)->acquire()) {
            return false;
        }
        $this->bus->dispatch(new RefreshProjectStatusCommand($projectId, $viewerId, (int) $latest->getId(), true));

        return true;
    }
}
