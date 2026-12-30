<?php

declare(strict_types=1);

namespace App\Service\Chat\Shared;

use App\Entity\Chat;
use App\Repository\ProjectRepository;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectSharedChats;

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
        private ProjectSharedChats $projectChats,
    ) {
    }

    /** Whether people can write together there: the owner of the chat decides, in a chat shared with a project the owner of the project. */
    public function isOnFor(Chat $chat): bool
    {
        return null !== $this->projectChats->projectOf($chat) || $this->access->allowsSharingOwner($chat->getUserId());
    }

    public function accepts(Chat $chat): bool
    {
        return null !== $this->projectChats->projectOf($chat) || $this->takesPeople($chat);
    }

    /**
     * Whether single people and groups can be let write in it: a chat in a
     * project of its own person. A member lets nobody into the project of
     * somebody else.
     */
    public function takesPeople(Chat $chat): bool
    {
        $projectId = $chat->getProjectId();
        if (null === $projectId || !$this->access->allowsSharingOwner($chat->getUserId())) {
            return false;
        }
        $project = $this->projects->findById($projectId);

        return $project?->getUserId() === $chat->getUserId();
    }
}
