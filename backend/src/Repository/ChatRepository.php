<?php

namespace App\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class ChatRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Chat::class);
    }

    /** The id of the newest chat there is; 0 without any. */
    public function highestId(): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT MAX(BID) FROM BCHATS');
    }

    public function findByUser(int $userId, ?bool $archived = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->where('c.userId = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('c.updatedAt', 'DESC');
        $this->applyArchived($qb, $archived);

        return $qb->getQuery()->getResult();
    }

    /**
     * A single page of a user's chats, most-recently-updated first.
     *
     * Used by the mobile history drawer's infinite scroll. `countByUser()`
     * provides the total so the client can decide whether more pages exist.
     *
     * @return list<Chat>
     */
    public function findByUserPaginated(int $userId, int $limit, int $offset, ?bool $archived = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->where('c.userId = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('c.updatedAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit);
        $this->applyArchived($qb, $archived);

        return $qb->getQuery()->getResult();
    }

    public function countByUser(int $userId, ?bool $archived = null): int
    {
        $qb = $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->where('c.userId = :userId')
            ->setParameter('userId', $userId);
        $this->applyArchived($qb, $archived);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function applyArchived(\Doctrine\ORM\QueryBuilder $qb, ?bool $archived): void
    {
        if (null === $archived) {
            return;
        }
        $qb->andWhere('c.archived = :archived')->setParameter('archived', $archived);
    }

    /**
     * Most-recently-updated chats for a user, each paired with its message count,
     * resolved in a single SQL-limited query.
     *
     * Avoids hydrating full message collections just to count them (the N+1 trap
     * of `getMessages()->count()` when the relation is not EXTRA_LAZY).
     *
     * @return list<array{chat: Chat, messageCount: int}>
     */
    public function findByUserWithMessageCount(int $userId, int $limit): array
    {
        /** @var array<int, array{0: Chat, messageCount: int|string}> $rows */
        $rows = $this->createQueryBuilder('c')
            ->select('c', 'COUNT(m.id) AS messageCount')
            ->leftJoin('c.messages', 'm')
            ->where('c.userId = :userId')
            ->setParameter('userId', $userId)
            ->groupBy('c.id')
            ->orderBy('c.updatedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (array $row): array => [
                'chat' => $row[0],
                'messageCount' => (int) $row['messageCount'],
            ],
            $rows,
        );
    }

    /**
     * The titles of the owner's latest chats in one project, the most
     * recently changed first. Owner and project are both named, so a chat of
     * another account or another project never comes back. Chats without a
     * title are left out.
     *
     * @return list<string>
     */
    public function latestTitlesInProject(int $userId, int $projectId, ?int $exceptChatId, int $limit): array
    {
        $query = $this->createQueryBuilder('c')
            ->select('c.title AS title')
            ->where('c.userId = :user')
            ->andWhere('c.projectId = :project')
            ->andWhere('c.title IS NOT NULL')
            ->andWhere("c.title <> ''")
            ->orderBy('c.updatedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('user', $userId)
            ->setParameter('project', $projectId);
        if (null !== $exceptChatId) {
            $query->andWhere('c.id <> :except')->setParameter('except', $exceptChatId);
        }

        return array_values(array_map(static fn (array $row): string => (string) $row['title'], $query->getQuery()->getArrayResult()));
    }

    /**
     * Chats for a page of share or audit rows, with messages already loaded
     * so display titles do not query once per chat.
     *
     * @param list<int> $ids
     *
     * @return list<Chat>
     */
    public function findByIdsWithMessages(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /** @var list<Chat> $chats */
        $chats = $this->createQueryBuilder('c')
            ->leftJoin('c.messages', 'm')
            ->addSelect('m')
            ->where('c.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        return $chats;
    }

    /**
     * Holds the chat's row until the open transaction ends. A row written
     * into the chat takes this lock before it touches the chat's messages,
     * as the deletion of a widget test does: taken in one order by both,
     * neither can wait for a lock the other holds.
     *
     * @return bool false when the chat is gone
     */
    public function lockForWrite(int $chatId): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('SELECT BID FROM BCHATS WHERE BID = :id FOR UPDATE');
        $statement->bindValue('id', $chatId);

        return false !== $statement->executeQuery()->fetchOne();
    }

    /**
     * Owner of each of these chats; ids of deleted chats are absent.
     *
     * @param list<int> $ids
     *
     * @return array<int, int> owner id by chat id
     */
    public function findOwnerIdsByChatId(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->createQueryBuilder('c')
            ->select('c.id, c.userId')
            ->where('c.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();

        $owners = [];
        foreach ($rows as $row) {
            $owners[(int) $row['id']] = (int) $row['userId'];
        }

        return $owners;
    }

    /**
     * The chats of one person in one project that hold these messages.
     *
     * @param list<int> $messageIds
     *
     * @return array<int, array{id: int, title: string|null}> message id => its chat
     */
    public function ofProjectMessages(int $projectId, int $userId, array $messageIds): array
    {
        /** @var list<array{message: int|string, chat: int|string, title: string|null}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('m.id AS message', 'c.id AS chat', 'c.title AS title')
            ->from(Message::class, 'm')
            ->innerJoin('m.chat', 'c')
            ->where('m.id IN (:messages)')
            ->andWhere('c.projectId = :project')
            ->andWhere('c.userId = :user')
            ->setParameter('messages', $messageIds)
            ->setParameter('project', $projectId)
            ->setParameter('user', $userId)
            ->getQuery()
            ->getArrayResult();

        $chats = [];
        foreach ($rows as $row) {
            $chats[(int) $row['message']] = ['id' => (int) $row['chat'], 'title' => $row['title']];
        }

        return $chats;
    }

    public function findByShareToken(string $token): ?Chat
    {
        return $this->findOneBy(['shareToken' => $token]);
    }

    public function findPublicByShareToken(string $token): ?Chat
    {
        return $this->findOneBy([
            'shareToken' => $token,
            'isPublic' => true,
        ]);
    }

    public function save(Chat $chat): void
    {
        $this->getEntityManager()->persist($chat);
        $this->getEntityManager()->flush();
    }

    /**
     * Remove a chat entity.
     */
    public function remove(Chat $chat, bool $flush = false): void
    {
        $this->getEntityManager()->remove($chat);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
