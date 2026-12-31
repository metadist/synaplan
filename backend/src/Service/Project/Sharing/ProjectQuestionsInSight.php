<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\ProjectFile;
use App\Repository\ChatRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemQuestions;

/**
 * A proposed change waits on the item it is about and is shown with it. On
 * an item everybody sees, only one stays that comes from a chat or a file
 * everybody sees.
 */
final readonly class ProjectQuestionsInSight
{
    public function __construct(
        private ProjectItemRepository $items,
        private ProjectFileRepository $files,
        private ChatRepository $chats,
    ) {
    }

    /** The caller flushes. */
    public function keepOnlyWhatEverybodySees(int $projectId): void
    {
        foreach ($this->items->sharedWithQuestion($projectId) as $item) {
            $messageId = $item->getProposedChange()['messageId'] ?? 0;
            if (0 !== $messageId) {
                if (!$this->chats->isMessageSharedWithProject($messageId, $projectId)) {
                    $item->setProposedChange(null);
                }

                continue;
            }
            ProjectItemQuestions::put($item, array_values(array_filter(
                ProjectItemQuestions::of($item),
                fn (array $question): bool => ProjectFile::VISIBILITY_PROJECT === $this->files->visibilityOf($projectId, $question['fileId'] ?? 0),
            )));
        }
    }
}
