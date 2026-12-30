<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Service\Digest\MessageDigestMaintenance;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The digests that let other chats find this one. They leave the search with
 * the chat, their points in Qdrant after the commit.
 *
 * The digests are taken once more after the commit. The digest job holds no
 * lock; it looks whether the message exists before and after it writes. Until
 * the commit it still sees the message, so what it wrote meanwhile stays. A
 * digest written after the commit finds the message gone and removes itself.
 */
#[AsTaggedItem(priority: 50)]
final readonly class ChatDigestEraser implements ChatDataEraserInterface
{
    public function __construct(
        private MessageDigestMaintenance $digests,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $ids = $this->digests->deactivateRowsOfChats($erasure->ownerId, $erasure->chatIds);
        $erasure->afterCommit(function () use ($erasure, $ids): void {
            $late = $this->digests->deactivateRowsOfChats($erasure->ownerId, $erasure->chatIds);
            $this->digests->deletePoints($erasure->ownerId, [...$ids, ...$late]);
        });
    }

    public static function covers(): array
    {
        return [];
    }
}
