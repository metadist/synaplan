<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Chat;
use App\Entity\Project;
use App\Repository\ChatRepository;
use App\Repository\ProjectFileRepository;

/**
 * Reads what a turn of a project chat is told about its project and hands
 * it to {@see ProjectOverviewBlock}. Every query names the project's owner
 * and the project, and each list is cut in the database, so the cost does
 * not grow with the project.
 */
final readonly class ProjectOverview
{
    public function __construct(
        private ProjectFileRepository $files,
        private ChatRepository $chats,
    ) {
    }

    /**
     * The block for a turn of `$chat`, which is left out of the chat titles.
     *
     * @param bool $otherChats false for a reader who may not know the project's other chats
     */
    public function block(Project $project, ?Chat $chat, bool $otherChats = true): string
    {
        $projectId = (int) $project->getId();
        $ownerId = $project->getUserId();
        $newest = $this->files->otherFilesInFolder($projectId, $ownerId, $project->getGroupKey(), [], ProjectOverviewBlock::MAX_FILES);

        return ProjectOverviewBlock::render(
            $project->getName(),
            $project->getDescription(),
            $this->files->countFilesInFolder($ownerId, $project->getGroupKey()),
            $this->files->groupsInProject($projectId),
            array_map(static fn (array $file): string => $file['name'], $newest),
            $otherChats ? $this->chats->latestTitlesInProject($ownerId, $projectId, $chat?->getId(), ProjectOverviewBlock::MAX_CHATS) : [],
        );
    }
}
