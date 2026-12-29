<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Chat;
use App\Entity\Project;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectRepository;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Project\Board\ProjectBoardContext;
use App\Service\Project\Board\ProjectNotesContext;
use App\Service\Project\Brief\ProjectBriefText;

/**
 * Resolves the project of a chat for one turn. The folder comes from the
 * chat's own `BPROJECTID`, never from a request parameter. A chat whose
 * project is gone, belongs to someone else, or whose owner has no projects
 * ({@see ProjectsAccess}), is a plain chat.
 *
 * Where other people write, everybody reads the answers. Such a chat is told
 * the project's instructions and files, which its owner shares with the
 * right to write (§0 #71), and nothing of the project's other chats, its
 * status text, its notes and its board.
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
    ) {
    }

    /**
     * @param string|null $screen the IANA zone of the screen the turn came from, when it named one
     */
    public function forChat(?Chat $chat, ?string $screen = null): ?ProjectTurnContext
    {
        $project = $this->projectOf($chat);
        if (!$project instanceof Project) {
            return null;
        }
        if ($this->shared->counts($chat)) {
            // Without the project's id: nothing reads its other chats through this context.
            return new ProjectTurnContext($project->getGroupKey(), $project->getName(), $this->cut($project->getInstructions()), $this->overview->block($project, $chat, false));
        }

        return new ProjectTurnContext(
            $project->getGroupKey(),
            $project->getName(),
            $this->cut($project->getInstructions()),
            $this->overview->block($project, $chat)
                .ProjectBriefText::block($this->briefs->current((int) $project->getId())['text'] ?? null),
            // The chat's person is the project's owner ({@see projectOf()}): notes and board are read as that person sees them.
            $this->notes->notes($project, $project->getUserId()),
            $this->board->block($project, $project->getUserId(), $screen),
            (int) $project->getId(),
            $this->access->allowsBoardOwner($project->getUserId()),
        );
    }

    /**
     * The project a chat is in, under the same rules as {@see forChat()}.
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
