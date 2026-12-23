<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Read the person's newest message of a project chat for the board while
 * the answer waits for them: the assistant asked something back and no
 * answer is stored yet. Carries ids, the run that asks, its question and
 * what the person answered on the run's earlier cards; the worker reads
 * the chat as it is stored.
 */
final readonly class ExtractProjectItemsWhileAskingCommand
{
    public function __construct(
        public int $chatId,
        public int $userId,
        public string $runId,
        public string $asked,
        public string $answered = '',
    ) {
    }
}
