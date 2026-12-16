<?php

namespace App\Repository;

use App\Entity\Message;
use App\Entity\MessageMeta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MessageMeta>
 */
class MessageMetaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MessageMeta::class);
    }

    /**
     * Find all meta rows of a message.
     */
    public function findByMessage(int $messageId): array
    {
        return $this->createQueryBuilder('m')
            ->where('m.messageId = :messageId')
            ->setParameter('messageId', $messageId)
            ->getQuery()
            ->getResult();
    }

    /**
     * True when a message this user owns lists this file in shared_file_ref.
     */
    public function userHasSharedFileRef(int $userId, int $fileId): bool
    {
        $needle = (string) $fileId;
        $qb = $this->createQueryBuilder('meta');
        $count = $qb->select('COUNT(meta.id)')
            ->innerJoin('meta.message', 'm')
            ->where('m.userId = :userId')
            ->andWhere('meta.metaKey = :key')
            ->andWhere($qb->expr()->orX(
                'meta.metaValue = :exact',
                'meta.metaValue LIKE :prefix',
                'meta.metaValue LIKE :infix',
                'meta.metaValue LIKE :suffix',
            ))
            ->setParameter('userId', $userId)
            ->setParameter('key', 'shared_file_ref')
            ->setParameter('exact', $needle)
            ->setParameter('prefix', $needle.',%')
            ->setParameter('infix', '%,'.$needle.',%')
            ->setParameter('suffix', '%,'.$needle)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * Find one meta row of a message by key.
     */
    public function findByMessageAndKey(int $messageId, string $key): ?MessageMeta
    {
        return $this->createQueryBuilder('m')
            ->where('m.messageId = :messageId')
            ->andWhere('m.metaKey = :key')
            ->setParameter('messageId', $messageId)
            ->setParameter('key', $key)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The one message of a chat that carries a meta value, e.g. the reply
     * stamped with a research run id. Null when no message carries it.
     */
    public function findMessageInChatByMeta(int $chatId, string $key, string $value): ?Message
    {
        $result = $this->createQueryBuilder('x')
            ->select('x', 'm')
            ->innerJoin('x.message', 'm')
            ->where('m.chatId = :chatId')
            ->andWhere('x.metaKey = :key')
            ->andWhere('x.metaValue = :value')
            ->setParameter('chatId', $chatId)
            ->setParameter('key', $key)
            ->setParameter('value', $value)
            ->orderBy('m.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof MessageMeta ? $result->getMessage() : null;
    }

    /**
     * Persist a meta row.
     */
    public function save(MessageMeta $messageMeta, bool $flush = true): void
    {
        $this->getEntityManager()->persist($messageMeta);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function chatHasAgent(int $chatId, int $agentId): bool
    {
        $count = $this->createQueryBuilder('meta')
            ->select('COUNT(meta.id)')
            ->innerJoin('meta.message', 'm')
            ->where('m.chatId = :chatId')
            ->andWhere('meta.metaKey = :key')
            ->andWhere('meta.metaValue = :value')
            ->setParameter('chatId', $chatId)
            ->setParameter('key', 'AGENTID')
            ->setParameter('value', (string) $agentId)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    /**
     * Remove a meta row.
     */
    public function remove(MessageMeta $messageMeta, bool $flush = true): void
    {
        $this->getEntityManager()->remove($messageMeta);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * The chat id a message of this chat names under the given meta key, or
     * null. One query, whatever the length of the chat.
     */
    public function chatIdInMeta(int $chatId, string $metaKey): ?int
    {
        if ($chatId <= 0 || '' === $metaKey) {
            return null;
        }

        $values = $this->createQueryBuilder('meta')
            ->select('meta.metaValue')
            ->distinct()
            ->innerJoin(Message::class, 'message', 'WITH', 'message.id = meta.messageId')
            ->where('message.chatId = :chatId')
            ->andWhere('meta.metaKey = :metaKey')
            ->setParameter('chatId', $chatId)
            ->setParameter('metaKey', $metaKey)
            ->getQuery()
            ->getSingleColumnResult();

        foreach ($values as $raw) {
            if (is_string($raw) && ctype_digit($raw) && (int) $raw > 0 && (int) $raw !== $chatId) {
                return (int) $raw;
            }
        }

        return null;
    }
}
