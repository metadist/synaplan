<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\ChatRepository;
use App\Repository\ShareRepository;
use App\Service\File\OgImageService;
use App\Service\Iam\ResourceKind\ConversationKind;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * What let others see the chat: its shares, and the preview picture of its
 * public link, which is a copy of the first picture in the chat.
 */
#[AsTaggedItem(priority: 40)]
final readonly class ChatShareEraser implements ChatDataEraserInterface
{
    public function __construct(
        private ShareRepository $shares,
        private ChatRepository $chats,
        private OgImageService $previewImages,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $this->shares->deleteByResources(ConversationKind::KEY, $erasure->chatRefs());
        foreach ($this->chats->previewImagesOf($erasure->chatIds) as $path) {
            $erasure->afterCommit(fn () => $this->previewImages->deleteStoredImage($path));
        }
    }

    public static function covers(): array
    {
        return ['BSHARES'];
    }
}
