<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Write a project's brief again from the chats it still has, after one of
 * them was deleted or left the project.
 */
final readonly class RebuildProjectBriefCommand
{
    public function __construct(
        public int $projectId,
        public int $userId,
    ) {
    }
}
