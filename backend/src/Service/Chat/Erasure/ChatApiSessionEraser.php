<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Service\MessagesGateway\ApiSessionStates;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * What Redis remembers of the API session that wrote the chat. Otherwise the
 * next request of the session would open a new chat with the summary of the
 * deleted one.
 */
#[AsTaggedItem(priority: 55)]
final readonly class ChatApiSessionEraser implements ChatDataEraserInterface
{
    public function __construct(
        private ApiSessionStates $states,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $erasure->afterCommit(fn () => $this->states->forgetChats($erasure->chatIds));
    }

    public static function covers(): array
    {
        return [];
    }
}
