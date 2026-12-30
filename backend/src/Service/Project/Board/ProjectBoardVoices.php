<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Chat;
use App\Entity\Project;
use App\Repository\ChatRepository;
use App\Repository\ProjectRepository;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectMembers;

/**
 * Whose words fill the board of a project. Until it is shared, its owner's
 * alone; then those of its members as well, for as long as they are members.
 * Whoever may only write in a single chat of it never changes the board.
 *
 * It is asked when the work is queued and again when it is done: somebody may
 * have left in between. Where the words end up, in sight of everybody or of
 * the person alone, is {@see \App\Service\Project\Sharing\ProjectPrivacy}'s to say.
 *
 * The board is the owner's: a member needs neither the switch nor a plan.
 */
final readonly class ProjectBoardVoices
{
    public function __construct(
        private ProjectsAccess $access,
        private ProjectRepository $projects,
        private ProjectMembers $members,
        private ChatRepository $chats,
    ) {
    }

    /** The project whose board learns from what this person says in the chat; null when none does. */
    public function projectOf(?Chat $chat, int $personId): ?Project
    {
        $projectId = $chat?->getProjectId();
        $project = null === $projectId ? null : $this->projects->findById($projectId);
        if (null === $chat || !$project instanceof Project) {
            return null;
        }
        $ownerId = $project->getUserId();
        if (!$this->access->allowsOwner($ownerId) || !$this->access->allowsBoardOwner($ownerId)) {
            return null;
        }

        return $this->members->has($project, $personId) && $this->members->has($project, $chat->getUserId()) ? $project : null;
    }

    /** The same where only the chat's id is at hand. */
    public function hasIn(int $chatId, int $personId): bool
    {
        return $chatId > 0 && null !== $this->projectOf($this->chats->find($chatId), $personId);
    }
}
