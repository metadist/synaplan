<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Chat;
use App\Entity\Project;
use App\Model\ProjectFileViewer;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectRepository;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Project\Board\ProjectBoardContext;
use App\Service\Project\Board\ProjectNotesContext;
use App\Service\Project\Brief\ProjectBriefText;
use App\Service\Project\Sharing\ProjectChatReaders;

/**
 * Resolves the project of a chat for one turn. The folder comes from the
 * chat's own `BPROJECTID`, never from a request parameter. A chat whose
 * project is gone, belongs to somebody its person is no member of, or whose
 * owner has no projects ({@see ProjectsAccess}), is a plain chat.
 *
 * What goes into an answer is what everybody who reads it may know: in a
 * chat of one person what that person sees, in a chat shared with the
 * project what all its people see. Where somebody else reads along too, the
 * chat is told the instructions and the files, and nothing of the project's
 * other chats, its status text, its notes and its board.
 */
final readonly class ProjectChatScope
{
    public function __construct(
        private ProjectsConfig $config,
        private ProjectRepository $projects,
        private ProjectsAccess $access,
        private ProjectOverview $overview,
        private ProjectBriefRepository $briefs,
        private ProjectBoardContext $board,
        private ProjectNotesContext $notes,
        private SharedChats $shared,
        private ProjectChatReaders $readers,
    ) {
    }

    /**
     * @param string|null $screen the IANA zone of the screen the turn came from, when it named one
     */
    public function forChat(?Chat $chat, ?string $screen = null): ?ProjectTurnContext
    {
        $project = $this->readers->projectOf($chat);
        if (null === $chat || !$project instanceof Project) {
            return null;
        }
        $isShared = $this->shared->counts($chat);
        $readerId = $isShared ? ProjectFileViewer::EVERYBODY : $chat->getUserId();
        $folder = $this->readers->folder($project, $readerId);
        if ($isShared && !$this->readers->areThePeopleOf($project, $chat)) {
            // Without the project's id: nothing reads its other chats through this context.
            return new ProjectTurnContext($project->getGroupKey(), $project->getName(), $this->cut($project->getInstructions()), $this->overview->block($project, $chat, $readerId, false), folder: $folder);
        }

        return new ProjectTurnContext(
            $project->getGroupKey(),
            $project->getName(),
            $this->cut($project->getInstructions()),
            $this->overview->block($project, $chat, $readerId)
                .ProjectBriefText::block($this->briefs->current((int) $project->getId())['text'] ?? null),
            $this->notes->notes($project, $readerId),
            $this->board->block($project, $readerId, $screen),
            $isShared ? 0 : (int) $project->getId(),
            // Only the chats of the owner alone fill the board so far.
            !$isShared && $chat->getUserId() === $project->getUserId() && $this->access->allowsBoardOwner($project->getUserId()),
            $folder,
        );
    }

    /**
     * The project a chat writes into: its person's own. What is said and
     * attached in the chat of a member changes nothing there.
     */
    public function projectOf(?Chat $chat): ?Project
    {
        $projectId = $chat?->getProjectId();
        if (null === $chat || null === $projectId || !$this->access->allowsOwner($chat->getUserId())) {
            return null;
        }
        $project = $this->projects->findById($projectId);
        if (!$project instanceof Project || $project->getUserId() !== $chat->getUserId()) {
            return null;
        }

        return $project;
    }

    private function cut(?string $instructions): ?string
    {
        if (null === $instructions || '' === trim($instructions)) {
            return null;
        }

        return mb_substr($instructions, 0, $this->config->instructionsMaxChars());
    }
}
