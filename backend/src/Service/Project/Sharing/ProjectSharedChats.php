<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Chat;
use App\Entity\Project;
use App\Repository\ChatRepository;
use App\Repository\ProjectRepository;

/**
 * The chats their people shared with a project. Everybody in the project
 * reads and writes in such a chat, and nobody through it who is not in the
 * project now (§0 #55).
 */
final readonly class ProjectSharedChats
{
    public function __construct(
        private ProjectMembers $members,
        private ProjectRepository $projects,
        private ChatRepository $chats,
    ) {
    }

    /** The project whose people work in this chat; null when the chat is not shared with one, or may not be any more. */
    public function projectOf(Chat $chat): ?Project
    {
        $projectId = $chat->getProjectId();
        if (null === $projectId || !$chat->isProjectShared()) {
            return null;
        }
        $project = $this->projects->findById($projectId);

        return $project instanceof Project && $this->members->worksIn($project, $chat->getUserId()) ? $project : null;
    }

    public function opens(Chat $chat, int $userId): bool
    {
        $project = $this->projectOf($chat);

        return null !== $project && $this->members->worksIn($project, $userId);
    }

    public function opensId(string $chatId, int $userId): bool
    {
        $chat = ctype_digit($chatId) ? $this->chats->find((int) $chatId) : null;

        return $chat instanceof Chat && $this->opens($chat, $userId);
    }

    /**
     * Whether others may come into this chat through its project, now or
     * when somebody joins. Asks the rows alone: what counts as shared stays
     * so while sharing is switched off.
     */
    public function isShared(Chat $chat): bool
    {
        $projectId = $chat->getProjectId();
        $project = null === $projectId || !$chat->isProjectShared() ? null : $this->projects->findById($projectId);

        return $project instanceof Project && $this->members->isShared($project);
    }

    /**
     * @return list<int> everybody else who works in this chat through its project
     */
    public function othersIn(Chat $chat): array
    {
        $project = $this->projectOf($chat);

        return null === $project ? [] : array_values(array_diff([$project->getUserId(), ...$this->members->idsOf($project)], [$chat->getUserId()]));
    }

    /**
     * @return list<int> the chats of others this person reads through a project
     */
    public function idsFor(int $userId): array
    {
        $projects = $this->members->workplacesOf($userId);

        return [] === $projects ? [] : $this->chats->idsSharedInProjects(array_map(static fn (Project $project): int => (int) $project->getId(), $projects), $userId);
    }
}
