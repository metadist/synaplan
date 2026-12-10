<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Chat;
use App\Entity\Project;
use App\Repository\ProjectRepository;

/**
 * Resolves the project of a chat for one turn. The folder comes from the
 * chat's own `BPROJECTID`, never from a request parameter. A chat whose
 * project is gone, belongs to someone else, or whose owner has no projects
 * ({@see ProjectsAccess}), is a plain chat.
 */
final readonly class ProjectChatScope
{
    public function __construct(
        private ProjectsConfig $config,
        private ProjectRepository $projects,
        private ProjectsAccess $access,
        private ProjectOverview $overview,
    ) {
    }

    public function forChat(?Chat $chat): ?ProjectTurnContext
    {
        $project = $this->projectOf($chat);
        if (!$project instanceof Project) {
            return null;
        }

        return new ProjectTurnContext(
            $project->getGroupKey(),
            $project->getName(),
            $this->cut($project->getInstructions()),
            $this->overview->block($project, $chat),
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
