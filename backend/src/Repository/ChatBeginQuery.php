<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use Doctrine\DBAL\Connection;

/**
 * When a chat's first message was written.
 */
final readonly class ChatBeginQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Unix time of the first message of the chat. A failed turn is passed
     * over: it is never replayed and never summarized.
     */
    public function firstMessageTime(int $chatId): ?int
    {
        $time = $this->connection->fetchOne(
            'SELECT BUNIXTIMES FROM BMESSAGES WHERE BCHATID = :chat AND BTOPIC <> :failed ORDER BY BID ASC LIMIT 1',
            ['chat' => $chatId, 'failed' => Message::FAILED_TOPIC],
        );

        return false === $time ? null : (int) $time;
    }
}
