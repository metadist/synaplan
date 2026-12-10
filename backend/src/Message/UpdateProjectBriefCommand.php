<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Bring a project's brief up to date after an answer in one of its chats.
 * Carries ids only: the worker reads the chat as it is stored.
 */
final readonly class UpdateProjectBriefCommand
{
    public function __construct(
        public int $chatId,
        public int $userId,
    ) {
    }
}
