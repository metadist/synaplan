<?php

declare(strict_types=1);

namespace App\Service\Project\Brief;

use App\Entity\ProjectItemLog;
use App\Message\ForgetProjectNotesCommand;
use App\Repository\ProjectItemRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Asks for a brief without what a note said once the person deleted or
 * corrected it. Every change of an item writes one log row, whoever makes
 * it, so listening on that row covers the page, a yes to a proposed change
 * and an undo under an answer. A failed dispatch is logged and never
 * reaches the change itself.
 */
#[AsEntityListener(event: Events::postPersist, method: 'changed', entity: ProjectItemLog::class)]
final readonly class ProjectBriefNoteTrigger
{
    /** Long enough for the change to be committed before the worker reads it. */
    public const WAIT_MS = 2000;

    public function __construct(
        private ProjectItemRepository $items,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function changed(ProjectItemLog $row): void
    {
        $id = $row->getId();
        $userId = $row->getByUserId();
        if (null === $id || null === $userId) {
            return;
        }

        try {
            // Already in memory: the item was changed together with its row.
            if (!ProjectStaleNotes::touches($row, $this->items->find($row->getItemId()))) {
                return;
            }
            $this->bus->dispatch(new ForgetProjectNotesCommand($row->getProjectId(), $userId, $id), [new DelayStamp(self::WAIT_MS)]);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBriefNoteTrigger: dispatch failed', ['project_id' => $row->getProjectId(), 'error' => $e->getMessage()]);
        }
    }
}
