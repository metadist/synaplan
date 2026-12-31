<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Message\SearchIndexMessage;
use App\Repository\SearchIndexRepository;
use App\Service\SmartSearch\Index\Source\ChatDocumentSource;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The chat's row in the Smart Search index: its title and first questions. An
 * earlier owner can have one too. A worker that has read the chat before the commit can write the row back, so
 * the worker is told to remove it once more.
 */
#[AsTaggedItem(priority: 30)]
final readonly class ChatSearchEraser implements ChatDataEraserInterface
{
    public function __construct(
        private SearchIndexRepository $index,
        private MessageBusInterface $bus,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $this->index->deleteItemsOfEverybody(ChatDocumentSource::KIND, $erasure->chatRefs());
        $erasure->afterCommit(function () use ($erasure): void {
            foreach ($erasure->chatRefs() as $chatRef) {
                $this->bus->dispatch(new SearchIndexMessage(ChatDocumentSource::KIND, $erasure->ownerId, $chatRef, removed: true));
            }
        });
    }

    public static function covers(): array
    {
        return ['BSEARCHINDEX'];
    }
}
