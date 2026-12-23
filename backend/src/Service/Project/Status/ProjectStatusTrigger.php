<?php

declare(strict_types=1);

namespace App\Service\Project\Status;

use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Message\RefreshProjectStatusCommand;
use App\Repository\ProjectItemRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Asks for a new status whenever the board changed. Every change of an
 * item writes one log row, whoever makes it (the page, the chat's
 * extraction, an undo), so listening on that row covers all of them
 * without each one knowing about the status.
 *
 * A proposal changes nothing a status talks about: a row that only
 * proposes, turns a proposal down, or adds an item that still waits for a
 * yes asks for nothing. A failed dispatch is logged and never reaches the
 * change itself.
 */
#[AsEntityListener(event: Events::postPersist, method: 'changed', entity: ProjectItemLog::class)]
final readonly class ProjectStatusTrigger
{
    /** How long the worker waits for further changes before it writes. */
    public const WAIT_MS = 30000;

    /** The actions after which the status is written again. */
    public const ACTIONS = [
        ProjectItemLog::ACTION_CREATED,
        ProjectItemLog::ACTION_UPDATED,
        ProjectItemLog::ACTION_DONE,
        ProjectItemLog::ACTION_DROPPED,
        ProjectItemLog::ACTION_RESTORED,
        ProjectItemLog::ACTION_ACCEPTED,
        ProjectItemLog::ACTION_UNDONE,
    ];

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
        if (null === $id || null === $userId || !\in_array($row->getAction(), self::ACTIONS, true)) {
            return;
        }

        try {
            if (ProjectItemLog::ACTION_CREATED === $row->getAction()) {
                // Already in memory: the item was written just before its row.
                $item = $this->items->find($row->getItemId());
                if ($item instanceof ProjectItem && ProjectItem::STATE_PROPOSED === $item->getState()) {
                    return;
                }
            }
            $this->bus->dispatch(new RefreshProjectStatusCommand($row->getProjectId(), $userId, $id), [new DelayStamp(self::WAIT_MS)]);
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectStatusTrigger: dispatch failed', ['project_id' => $row->getProjectId(), 'error' => $e->getMessage()]);
        }
    }
}
