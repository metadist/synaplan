<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Service\Digest\MessageDigestMaintenance;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The digests that let other chats find this one. With the chat they lose
 * their titles, which quote it, and leave the search. After the commit their
 * points in Qdrant go, and then the rows.
 *
 * The digests are looked up once more after the commit. The digest job holds
 * no lock; it looks whether the message exists before and after it writes.
 * Until the commit it still sees the message, so what it wrote meanwhile
 * stays. A digest written after the commit finds the message gone and removes
 * itself.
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
        $this->digests->forgetChats($erasure->chatIds);
        $erasure->afterCommit(function () use ($erasure): void {
            $this->digests->deleteForgotten($this->digests->forgetChats($erasure->chatIds));
        });
    }

    public static function covers(): array
    {
        return ['BMESSAGEDIGESTS'];
    }
}
