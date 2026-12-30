<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\ChatMessagePurge;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The conversation itself. The foreign key from a message to its chat only
 * empties the column (`ON DELETE SET NULL`), so removing the chat row alone
 * would leave the messages behind (#1811).
 */
#[AsTaggedItem(priority: 70)]
final readonly class ChatMessageEraser implements ChatDataEraserInterface
{
    public function __construct(
        private ChatMessagePurge $messages,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $this->messages->delete($erasure->messageIds);
    }

    public static function covers(): array
    {
        // The last three go with their message by foreign key.
        return ['BMESSAGES', 'BMESSAGEMETA', 'BMESSAGE_TASKS', 'BSEARCHRESULTS', 'BMESSAGE_FILE_ATTACHMENTS'];
    }
}
