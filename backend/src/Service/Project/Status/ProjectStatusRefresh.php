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
 * opens costs nothing. It also asks when the page is in another language
 * than the status, for example after the person switched it.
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

    /** So long one asking for a language holds: someone who switches back and forth gets the last one soon. */
    private const LANGUAGE_SECONDS = 60;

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
     * @param ?string $language the language of the page, one of `AccountLanguage::SUPPORTED`
     *
     * @return bool whether a new status is under way
     */
    public function ask(Project $project, int $viewerId, ?string $language = null): bool
    {
        $projectId = (int) $project->getId();
        $now = $this->clock->now()->getTimestamp();
        $at = $project->getStatusAt();
        $foreign = ProjectStatusText::isForeignTo($project->getStatusText(), $language);
        if (!$foreign && null !== $at && $at->getTimestamp() > $now - self::FRESH_SECONDS) {
            return false;
        }
        $latest = $this->logs->latestOf($projectId, ProjectStatusTrigger::ACTIONS);
        if (null === $latest) {
            return false;
        }
        $changed = $latest->getCreated()->getTimestamp();
        // A status younger than the change is the one the change was waiting for.
        if ($changed > $now - self::PENDING_SECONDS && (null === $at || $at->getTimestamp() <= $changed)) {
            return false;
        }
        if ([] === $this->items->openForStatus($projectId, 1)) {
            return false;
        }
        // Held until it runs out: whoever asks next within that time gets the status this one writes.
        $lock = $foreign
            ? $this->locks->createLock(self::LOCK_PREFIX.$projectId.'-'.$language, self::LANGUAGE_SECONDS, false)
            : $this->locks->createLock(self::LOCK_PREFIX.$projectId, self::FRESH_SECONDS, false);
        if (!$lock->acquire()) {
            return false;
        }
        $this->bus->dispatch(new RefreshProjectStatusCommand($projectId, $viewerId, (int) $latest->getId(), true, $language));

        return true;
    }
}
