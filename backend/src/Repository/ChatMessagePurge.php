<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use App\Entity\MessageMeta;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes the messages of chats together with their BMESSAGEMETA rows.
 *
 * Bulk DQL skips Doctrine orphanRemoval, and BMESSAGEMETA has no
 * ON DELETE CASCADE, so meta must be removed first (#1811).
 *
 * A worker can still write into a chat while it is deleted: the memory
 * extraction stamps its outcome on the turn's messages after the memory is
 * saved. Each batch therefore locks the chat's messages before it deletes
 * anything and runs both deletes in that transaction. Meta written
 * meanwhile waits for the commit and then finds its message gone, instead
 * of landing between the two deletes and failing the message delete on the
 * meta's foreign key. A message added to the chat meanwhile waits as well
 * and is detached when the chat row goes, as before.
 *
 * The lock holds on one database node only. On a multi-writer cluster a
 * write from another node shows up as a deadlock at the latest on commit,
 * so a batch that deadlocks runs again and deletes what arrived.
 */
final readonly class ChatMessagePurge
{
    private const BATCH = 500;
    private const ATTEMPTS = 3;

    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param array<int> $chatIds
     *
     * @return int Number of deleted messages
     */
    public function deleteByChatIds(array $chatIds): int
    {
        $deleted = 0;
        foreach (array_chunk(array_values(array_unique($chatIds)), self::BATCH) as $chatBatch) {
            $deleted += $this->deleteBatch($chatBatch);
        }

        return $deleted;
    }

    /**
     * A deadlock rolls the whole transaction back. Inside a caller's
     * transaction that took the caller's work too, so it is not retried.
     *
     * @param list<int> $chatIds
     */
    private function deleteBatch(array $chatIds): int
    {
        $connection = $this->em->getConnection();
        for ($attempt = 1;; ++$attempt) {
            try {
                return $connection->transactional(fn (): int => $this->deleteLocked($chatIds));
            } catch (DeadlockException $e) {
                if ($attempt >= self::ATTEMPTS || $connection->isTransactionActive()) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Runs inside a transaction: the row locks of the first query hold until
     * it ends.
     *
     * @param list<int> $chatIds
     */
    private function deleteLocked(array $chatIds): int
    {
        $ids = $this->em->createQueryBuilder()
            ->select('m.id')
            ->from(Message::class, 'm')
            ->where('m.chatId IN (:chatIds)')
            ->setParameter('chatIds', $chatIds)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleColumnResult();

        $messageIds = array_values(array_map(static fn (mixed $id): int => (int) $id, $ids));
        $deleted = 0;
        foreach (array_chunk($messageIds, self::BATCH) as $idBatch) {
            $this->em->createQueryBuilder()
                ->delete(MessageMeta::class, 'meta')
                ->where('meta.messageId IN (:ids)')
                ->setParameter('ids', $idBatch)
                ->getQuery()
                ->execute();

            $deleted += (int) $this->em->createQueryBuilder()
                ->delete(Message::class, 'm')
                ->where('m.id IN (:ids)')
                ->setParameter('ids', $idBatch)
                ->getQuery()
                ->execute();
        }

        return $deleted;
    }
}
