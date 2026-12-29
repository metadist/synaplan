<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Ask the worker to answer the next message that waits in a chat several
 * people write in. Two of these for one chat do no harm: one of them gets
 * the message.
 */
final readonly class AnswerWaitingMessagesCommand
{
    public function __construct(public int $chatId)
    {
    }
}
