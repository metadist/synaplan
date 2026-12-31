<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\ChatRepository;
use App\Service\Project\Brief\ProjectBriefDispatcher;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * A deleted chat of a project must not live on in the project's brief. The
 * brief is written again from the chats that are left, so only after the
 * commit: before it, the rebuild would still read the deleted one.
 */
#[AsTaggedItem(priority: 20)]
final readonly class ChatProjectBriefEraser implements ChatDataEraserInterface
{
    public function __construct(
        private ChatRepository $chats,
        private ProjectBriefDispatcher $brief,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        foreach ($this->chats->projectsOf($erasure->chatIds) as $projectId) {
            $erasure->afterCommit(fn () => $this->brief->afterChatLeft($projectId, $erasure->ownerId));
        }
    }

    public static function covers(): array
    {
        return [];
    }
}
