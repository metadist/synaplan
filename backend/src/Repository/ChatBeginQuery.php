<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * When the part of a chat began that a summary of its older turns can
 * retell.
 */
final readonly class ChatBeginQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The earliest time of a message the rolling summary reads
     * ({@see \App\Service\Message\ConversationSummaryService}): not the
     * hidden request of a "Continue response", and not a message that
     * waits for its answer or gets none. A failed turn counts: the summary
     * keeps it. The earliest time is not always the lowest id, because a
     * messenger keeps the sender's time and can deliver out of order.
     */
    public function firstMessageTime(int $chatId): ?int
    {
        $time = $this->connection->fetchOne(
            'SELECT MIN(BUNIXTIMES) FROM BMESSAGES'
            .' WHERE BCHATID = :chat AND BSTATUS NOT IN (:leftOut) AND NOT (BDIRECT = :in AND BTOPIC = :continue)',
            [
                'chat' => $chatId,
                'leftOut' => [Message::STATUS_HIDDEN, ...Message::NOT_FOR_THE_MODEL],
                'in' => 'IN',
                'continue' => Message::CONTINUE_TOPIC,
            ],
            ['leftOut' => ArrayParameterType::STRING],
        );

        return null === $time || false === $time ? null : (int) $time;
    }
}
