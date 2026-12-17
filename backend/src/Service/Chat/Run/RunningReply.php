<?php

declare(strict_types=1);

namespace App\Service\Chat\Run;

use App\Entity\Message;

/**
 * A running turn may have stored its answer already: a spoken reply comes
 * after the text. A client that re-attaches gets that answer replayed, so a
 * history that also lists it would show it twice.
 */
final class RunningReply
{
    /**
     * @param array<Message>                          $messages
     * @param array{replyMessageId: int|null}|null $activeRun
     *
     * @return list<Message>
     */
    public static function leaveOut(array $messages, ?array $activeRun): array
    {
        $replyId = $activeRun['replyMessageId'] ?? null;
        if (null === $replyId) {
            return array_values($messages);
        }

        return array_values(array_filter($messages, static fn (Message $message): bool => $message->getId() !== $replyId));
    }
}
