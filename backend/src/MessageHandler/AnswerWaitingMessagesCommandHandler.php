<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\AnswerWaitingMessagesCommand;
use App\Service\Chat\Shared\WaitingAnswers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Answers one message, then comes back for the next one. It never sits and
 * waits for a chat that is busy, so the worker is free for other work.
 */
#[AsMessageHandler]
final readonly class AnswerWaitingMessagesCommandHandler
{
    public function __construct(
        private WaitingAnswers $waiting,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(AnswerWaitingMessagesCommand $command): void
    {
        $seconds = $this->waiting->answerNext($command->chatId);
        if (null !== $seconds) {
            $this->bus->dispatch($command, $seconds > 0 ? [new DelayStamp($seconds * 1000)] : []);
        }
    }
}
