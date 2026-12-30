<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Deletes the messages of chats together with their BMESSAGEMETA rows. What
 * else hangs on a message (its steps, its search results, the links to its
 * files) goes with it by foreign key.
 *
 * A worker can still write to a message while its chat is deleted: the memory
 * extraction stamps its outcome on the turn's messages after the memory is
 * saved. So the messages are locked before anything of them is deleted. Meta
 * written meanwhile waits for the commit and then finds its message gone,
 * instead of landing between the two deletes and failing the message delete
 * on the meta's foreign key.
 *
 * Both methods work in the transaction of the caller, who has locked the
 * chats before ({@see ChatRepository::lockOwned()}), so no message is added.
 */
final readonly class ChatMessagePurge
{
    private const BATCH = 500;

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param list<int> $chatIds
     *
     * @return array<int, int> who wrote it, by message id; a message without an author is its account's
     */
    public function lock(array $chatIds): array
    {
        if ([] === $chatIds) {
            return [];
        }

        $writers = [];
        foreach ($this->connection->fetchAllKeyValue(
            'SELECT BID, COALESCE(BAUTHORID, BUSERID) FROM BMESSAGES WHERE BCHATID IN (:chats) ORDER BY BID FOR UPDATE',
            ['chats' => $chatIds],
            ['chats' => ArrayParameterType::INTEGER],
        ) as $messageId => $writer) {
            $writers[(int) $messageId] = (int) $writer;
        }

        return $writers;
    }

    /**
     * @param list<int> $messageIds
     */
    public function delete(array $messageIds): void
    {
        foreach (array_chunk($messageIds, self::BATCH) as $batch) {
            foreach (['DELETE FROM BMESSAGEMETA WHERE BMESSAGEID IN (:ids)', 'DELETE FROM BMESSAGES WHERE BID IN (:ids)'] as $sql) {
                $this->connection->executeStatement($sql, ['ids' => $batch], ['ids' => ArrayParameterType::INTEGER]);
            }
        }
    }
}
