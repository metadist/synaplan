<?php

declare(strict_types=1);

namespace App\Service\Project\Brief;

use App\Entity\Chat;
use App\Message\RebuildProjectBriefCommand;
use App\Message\UpdateProjectBriefCommand;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues the work on a project's brief: the update once an answer in a
 * project chat is stored, the rebuild once a chat is gone from a project.
 * A chat outside a project queues nothing. A failed dispatch is logged
 * and never reaches the answer or the deletion.
 */
final readonly class ProjectBriefDispatcher
{
    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function afterAnswer(?Chat $chat): void
    {
        $chatId = $chat?->getId();
        if (null === $chat || null === $chatId || null === $chat->getProjectId()) {
            return;
        }

        try {
            $this->bus->dispatch(new UpdateProjectBriefCommand($chatId, $chat->getUserId()));
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBriefDispatcher: dispatch failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }

    public function afterChatLeft(int $projectId, int $userId): void
    {
        try {
            $this->bus->dispatch(new RebuildProjectBriefCommand($projectId, $userId));
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBriefDispatcher: rebuild dispatch failed', ['project_id' => $projectId, 'error' => $e->getMessage()]);
        }
    }
}
