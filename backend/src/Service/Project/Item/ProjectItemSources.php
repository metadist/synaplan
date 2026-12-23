<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\ProjectItem;
use App\Repository\ChatRepository;

/**
 * Where the items of a board were said: the chat of the message an item
 * was read from. Only a chat that still is in the project and belongs to
 * the person who reads the list is named, so neither the title of a chat
 * someone else keeps nor one that was moved away shows up here.
 */
final readonly class ProjectItemSources
{
    public function __construct(private ChatRepository $chats)
    {
    }

    /**
     * @param list<ProjectItem> $items
     *
     * @return array<int, array{id: int, title: string|null}> message id => its chat
     */
    public function chatsOf(int $projectId, int $viewerId, array $items): array
    {
        $messageIds = [];
        foreach ($items as $item) {
            $id = $item->getSourceId();
            if (null !== $id && ProjectItem::SOURCE_MANUAL !== $item->getSourceKind()) {
                $messageIds[$id] = true;
            }
        }

        return [] === $messageIds ? [] : $this->chats->ofProjectMessages($projectId, $viewerId, array_keys($messageIds));
    }
}
