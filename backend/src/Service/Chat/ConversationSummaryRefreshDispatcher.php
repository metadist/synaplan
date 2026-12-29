<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Message\DigestOtherChatsCommand;
use App\Message\RefreshConversationSummaryCommand;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Forwards a {@see RefreshConversationSummaryCommand} and a
 * {@see DigestOtherChatsCommand} to the messenger bus after a chat turn.
 *
 * Bus failures are logged and never re-thrown — a missed refresh is
 * recovered on the next turn; corrupting the user-facing response is not.
 */
final readonly class ConversationSummaryRefreshDispatcher
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param int      $userId  whose chat it is
     * @param int|null $payerId who wrote the message, when that is somebody else: they pay, and their other chats are digested
     */
    public function dispatch(int $chatId, int $userId, ?int $payerId = null): void
    {
        if ($chatId <= 0 || $userId <= 0) {
            return;
        }

        try {
            $this->messageBus->dispatch(new RefreshConversationSummaryCommand($chatId, $userId, $payerId));

            $this->logger->info('ConversationSummaryRefreshDispatcher: dispatched', [
                'chat_id' => $chatId,
                'user_id' => $userId,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('ConversationSummaryRefreshDispatcher: dispatch failed', [
                'chat_id' => $chatId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }

        // Widget visitor turns also land here, for the widget owner. The pass
        // only sends owner messages that no earlier pass scanned, so visitor
        // traffic does not bill the owner for the same messages again.
        try {
            $this->messageBus->dispatch(new DigestOtherChatsCommand($payerId ?? $userId, $chatId));

            $this->logger->info('ConversationSummaryRefreshDispatcher: other-chat digest dispatched', [
                'chat_id' => $chatId,
                'user_id' => $userId,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('ConversationSummaryRefreshDispatcher: other-chat digest dispatch failed', [
                'chat_id' => $chatId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
