<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Chat;
use App\Message\ExtractProjectItemsCommand;
use App\Service\Project\ProjectsAccess;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues the board's extraction once an answer in a project chat is
 * stored. With the board off for the chat's owner, or in a chat outside a
 * project, nothing is queued. A failed dispatch is logged and never reaches the answer.
 */
final readonly class ProjectBoardDispatcher
{
    public function __construct(
        private ProjectsAccess $access,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function afterAnswer(?Chat $chat): void
    {
        $chatId = $chat?->getId();
        if (null === $chat || null === $chatId || null === $chat->getProjectId() || !$this->access->allowsBoardOwner($chat->getUserId())) {
            return;
        }

        try {
            $this->bus->dispatch(new ExtractProjectItemsCommand($chatId, $chat->getUserId()));
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBoardDispatcher: dispatch failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }
}
