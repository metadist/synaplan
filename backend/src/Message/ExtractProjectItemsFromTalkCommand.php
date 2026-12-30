<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Read for the board what a person said to the others in a project chat. The
 * AI was not asked, so there is no answer to wait for. Carries ids; the
 * worker reads the message as it is stored.
 */
final readonly class ExtractProjectItemsFromTalkCommand
{
    /**
     * @param bool $reworded the person changed a message that was read before
     */
    public function __construct(
        public int $chatId,
        public int $userId,
        public int $messageId,
        public bool $reworded = false,
    ) {
    }
}
