<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\DeleteWidgetConversations;
use App\Service\Widget\DeletedWidgetCleanup;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Works for a short while and hands the rest to the next message, so a large
 * widget does not hold back the other work of the queue.
 */
#[AsMessageHandler]
final readonly class DeleteWidgetConversationsHandler
{
    public const SECONDS = 20;

    public function __construct(
        private DeletedWidgetCleanup $cleanup,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(DeleteWidgetConversations $message): void
    {
        $result = $this->cleanup->ofWidget($message->widgetId, $message->afterSessionId, time() + self::SECONDS);

        if (null !== $result->continueAfter) {
            $this->bus->dispatch(new DeleteWidgetConversations($message->widgetId, $result->continueAfter));
        }
    }
}
