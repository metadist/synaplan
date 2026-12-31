<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\WidgetSessionRepository;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * What the session of a website visitor says about the chat: its title, the
 * fields the owner filled in, the country and the counts. The emptied row
 * stays. It is how a visitor who comes back is known, and an answer that is
 * still being written looks for it.
 */
#[AsTaggedItem(priority: 35)]
final readonly class ChatWidgetSessionEraser implements ChatDataEraserInterface
{
    public function __construct(
        private WidgetSessionRepository $sessions,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $this->sessions->forgetSessionsOfChats($erasure->chatIds);
    }

    public static function covers(): array
    {
        return ['BWIDGET_SESSIONS'];
    }
}
