<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Read the last exchange of a project chat for the board, once its answer
 * is stored. Carries ids, and what the person answered when the assistant
 * asked them back: that is kept with the run, not in the chat. The worker
 * reads the chat as it is stored.
 */
final readonly class ExtractProjectItemsCommand
{
    public function __construct(
        public int $chatId,
        public int $userId,
        public string $answered = '',
    ) {
    }
}
