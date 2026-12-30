<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Doctrine\ReadCommitted;
use App\Entity\Project;
use App\Message\RefreshProjectStatusCommand;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Repository\ProjectVisibilityRepository;
use App\Service\Project\Status\ProjectStatusTrigger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Lets somebody into a project. In the moment the first other person comes
 * in, everything that came out of the owner's chats becomes private, in one
 * transaction with the share itself: nobody sees it even for a moment
 * (§0 #55, #99).
 */
final readonly class ProjectOpening
{
    public function __construct(
        private ProjectPrivacy $privacy,
        private ProjectVisibilityRepository $visibility,
        private ProjectBriefRepository $briefs,
        private ProjectQuestionsInSight $questions,
        private ProjectItemLogRepository $logs,
        private ProjectItemRepository $items,
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** @param \Closure(): void $store writes the share */
    public function letIn(Project $project, \Closure $store): void
    {
        $isFirst = ReadCommitted::during($this->em->getConnection(), fn (): bool => $this->em->wrapInTransaction(function () use ($project, $store): bool {
            $held = $this->privacy->hold($project);
            $isFirst = !$this->privacy->isShared($held);
            if ($isFirst) {
                $this->close($held);
            }
            $store();

            return $isFirst;
        }));
        if ($isFirst) {
            $this->writeStatusAnew($project);
        }
    }

    /** The status is written from what everybody sees; what stood there is gone or no longer says it all. */
    public function writeStatusAnew(Project $project): void
    {
        $projectId = (int) $project->getId();
        try {
            $latest = $this->logs->latestIdOf($projectId, ProjectStatusTrigger::ACTIONS);
            if (null !== $latest && [] !== $this->items->openForStatus($projectId, 1)) {
                $this->bus->dispatch(new RefreshProjectStatusCommand($projectId, $project->getUserId(), $latest));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectOpening: the status was not asked for', ['project_id' => $projectId, 'error' => $e->getMessage()]);
        }
    }

    private function close(Project $project): void
    {
        $projectId = (int) $project->getId();
        $this->visibility->hideWhatChatsBrought($projectId, $project->getUserId(), $project->getGroupKey());
        $this->questions->keepOnlyWhatEverybodySees($projectId);
        // Both were written from everything the owner had.
        if (null !== $project->getStatusText()) {
            $project->writeStatus(null, \DateTimeImmutable::createFromInterface($this->clock->now()));
        }
        $this->briefs->replaceAll($projectId, '', $this->clock->now()->getTimestamp());
        $this->em->flush();
    }
}
