<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Repository\ProjectRepository;
use App\Service\Project\ProjectsAccess;

/**
 * Which chats other people can be let write in: those in a project of their
 * owner, while writing together is on for that owner (§0 #124). A plain chat
 * is written in by one person.
 */
final readonly class WritableChats
{
    public function __construct(
        private ProjectsAccess $access,
        private ProjectRepository $projects,
    ) {
    }

    public function isOnFor(Chat $chat): bool
    {
        return $this->access->allowsSharingOwner($chat->getUserId());
    }

    public function accepts(Chat $chat): bool
    {
        $projectId = $chat->getProjectId();
        if (null === $projectId || !$this->isOnFor($chat)) {
            return false;
        }
        $project = $this->projects->findById($projectId);

        return $project?->getUserId() === $chat->getUserId();
    }
}
