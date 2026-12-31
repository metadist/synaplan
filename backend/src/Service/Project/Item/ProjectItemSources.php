<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\ProjectItem;
use App\Repository\ChatRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectRepository;
use App\Service\Project\Sharing\ProjectFileSight;

/**
 * Where the items of a board come from: the file or the chat of the
 * message an item was read from. A file is named as long as it is in the
 * project. Only a chat that still is in the project and belongs to
 * the person who reads the list is named, so neither the title of a chat
 * someone else keeps nor one that was moved away shows up here.
 */
final readonly class ProjectItemSources
{
    public function __construct(
        private ChatRepository $chats,
        private ProjectFileRepository $files,
        private ProjectRepository $projects,
        private ProjectFileSight $sight,
    ) {
    }

    /**
     * @param list<ProjectItem> $items
     *
     * @return array<int, array{id: int, title: string|null}> message id => its chat
     */
    public function chatsOf(int $projectId, int $viewerId, array $items): array
    {
        $messageIds = self::ids($items, ProjectItem::SOURCE_MESSAGE);

        return [] === $messageIds ? [] : $this->chats->ofProjectMessages($projectId, $viewerId, $messageIds);
    }

    /**
     * @param list<ProjectItem> $items
     *
     * @return array<int, array{id: int, name: string}|null> file id => the file, or the mail an invitation came in; null for one the person does not see
     */
    public function filesOf(int $projectId, array $items, int $viewerId): array
    {
        $ids = array_fill_keys(self::ids($items, ProjectItem::SOURCE_FILE), true);
        foreach ($items as $item) {
            if (null !== $changedBy = $item->getProposedChange()['fileId'] ?? null) {
                $ids[$changedBy] = true;
            }
        }

        $project = [] === $ids ? null : $this->projects->findById($projectId);

        return null === $project ? [] : $this->files->sourcesInProject(array_keys($ids), $this->sight->viewer($project, $viewerId));
    }

    /**
     * @param list<ProjectItem> $items
     *
     * @return list<int>
     */
    private static function ids(array $items, string $sourceKind): array
    {
        $ids = [];
        foreach ($items as $item) {
            $id = $item->getSourceId();
            if (null !== $id && $sourceKind === $item->getSourceKind()) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }
}
