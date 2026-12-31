<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Chat;
use App\Entity\Project;
use App\Model\ProjectFileViewer;
use App\Model\ProjectFolder;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;
use App\Repository\ShareRepository;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Project\ProjectsAccess;

/**
 * Who reads the answers of a chat in a project, and what of the project may
 * therefore go into them.
 */
final readonly class ProjectChatReaders
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectsAccess $access,
        private ProjectMembers $members,
        private ProjectFileSight $sight,
        private ProjectFileRepository $files,
        private ShareRepository $shares,
    ) {
    }

    /** The project of a chat, when the chat's person is its owner or a member of it now. */
    public function projectOf(?Chat $chat): ?Project
    {
        $projectId = $chat?->getProjectId();
        $project = null === $projectId ? null : $this->projects->findById($projectId);
        if (null === $chat || !$project instanceof Project || !$this->access->allowsOwner($project->getUserId())) {
            return null;
        }

        return $this->members->has($project, $chat->getUserId()) ? $project : null;
    }

    /** {@see projectOf()}, when this person is in it as well. */
    public function projectFor(?Chat $chat, int $userId): ?Project
    {
        $project = $this->projectOf($chat);

        return null !== $project && $this->members->has($project, $userId) ? $project : null;
    }

    /**
     * Whether a chat several people read is read by the people of its
     * project and by nobody else. Whoever has the chat itself shared with
     * them needs not be one of them.
     */
    public function areThePeopleOf(Project $project, Chat $chat): bool
    {
        return $chat->isProjectShared()
            && !$chat->isPublic()
            && $this->members->isShared($project)
            && !$this->shares->existsFor(ConversationKind::KEY, (string) $chat->getId());
    }

    /**
     * The project's folder for these readers.
     *
     * @param int $readerId the chat's person, or {@see ProjectFileViewer::EVERYBODY} where others read the answers
     *
     * @return ProjectFolder|null null for the whole folder: nobody else is in the project
     */
    public function folder(Project $project, int $readerId): ?ProjectFolder
    {
        $viewer = $this->sight->of($project, $readerId);

        return null === $viewer ? null : new ProjectFolder(
            $project->getUserId(),
            $project->getGroupKey(),
            $this->files->idsSeenBy($project->getGroupKey(), $viewer),
        );
    }
}
