<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use App\Entity\MessageMeta;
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
 * anything and runs both deletes in that transaction. Meta or a message
 * written meanwhile waits for the commit and then finds its parent gone,
 * instead of landing between the meta and the message delete and failing
 * the message delete on the meta's foreign key.
 */
final readonly class ChatMessagePurge
{
    private const BATCH = 500;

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
            $deleted += $this->em->getConnection()->transactional(fn (): int => $this->deleteLocked($chatBatch));
        }

        return $deleted;
    }

    /**
     * Runs inside the caller's transaction: the row locks of the first query
     * hold until it commits.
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
