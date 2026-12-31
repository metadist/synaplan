<?php

namespace App\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

class ChatRepository extends ServiceEntityRepository
{
    /** The chats of a project a person sees: their own, and those shared with everybody in it. */
    private const SEEN = '(c.userId = :user OR c.projectShared = true)';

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
     * The titles of the latest chats of one project a person sees, the most
     * recently changed first: their own and those shared with the project.
     * Chats without a title are left out.
     *
     * @param int $userId 0 for the shared ones alone
     *
     * @return list<string>
     */
    public function latestTitlesInProject(int $userId, int $projectId, ?int $exceptChatId, int $limit): array
    {
        $query = $this->createQueryBuilder('c')
            ->select('c.title AS title')
            ->where(self::SEEN)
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
     * @param list<int> $projectIds
     *
     * @return list<int> the chats others shared with these projects, the newest first
     */
    public function idsSharedInProjects(array $projectIds, int $exceptUserId): array
    {
        return array_map(intval(...), $this->createQueryBuilder('c')
            ->select('c.id')
            ->where('c.projectId IN (:projects)')
            ->andWhere('c.projectShared = true')
            ->andWhere('c.userId <> :user')
            ->orderBy('c.updatedAt', 'DESC')
            ->setParameter('projects', $projectIds)
            ->setParameter('user', $exceptUserId)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * The newest chats of one person in one project.
     *
     * @param bool $sharedOnly only those shared with the project, as it is stored now
     *
     * @return list<int>
     */
    public function latestIdsInProject(int $userId, int $projectId, bool $sharedOnly, int $limit): array
    {
        $query = $this->createQueryBuilder('c')
            ->select('c.id')
            ->where('c.userId = :user')
            ->andWhere('c.projectId = :project')
            ->orderBy('c.id', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('user', $userId)
            ->setParameter('project', $projectId);
        if ($sharedOnly) {
            $query->andWhere('c.projectShared = true');
        }

        return array_map(intval(...), $query->getQuery()->getSingleColumnResult());
    }

    /**
     * The chats of one project a person sees, the most recently changed first.
     *
     * @return list<Chat>
     */
    public function visibleInProject(int $projectId, int $userId): array
    {
        /** @var list<Chat> $chats */
        $chats = $this->createQueryBuilder('c')
            ->where(self::SEEN)
            ->andWhere('c.projectId = :project')
            ->orderBy('c.updatedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setParameter('user', $userId)
            ->setParameter('project', $projectId)
            ->getQuery()
            ->getResult();

        return $chats;
    }

    /**
     * Whether the chat is in this project and shared with it, as it is
     * stored now: a process that works for a while must not go by what it
     * read before.
     */
    public function isSharedWithProject(int $chatId, int $projectId): bool
    {
        return $this->isShared('SELECT 1 FROM BCHATS c WHERE c.BID = :id AND c.BPROJECTID = :project AND c.BPROJECTSHARED = 1', $chatId, $projectId);
    }

    /** Like {@see isSharedWithProject()}, for the chat that holds this message. */
    public function isMessageSharedWithProject(int $messageId, int $projectId): bool
    {
        return $this->isShared(
            'SELECT 1 FROM BMESSAGES m INNER JOIN BCHATS c ON c.BID = m.BCHATID WHERE m.BID = :id AND c.BPROJECTID = :project AND c.BPROJECTSHARED = 1',
            $messageId,
            $projectId,
        );
    }

    private function isShared(string $sql, int $id, int $projectId): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare($sql);
        $statement->bindValue('id', $id);
        $statement->bindValue('project', $projectId);

        return false !== $statement->executeQuery()->fetchOne();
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
     * as the deletion of a chat does: taken in one order by both, neither can
     * wait for a lock the other holds.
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
     * Whether nothing is stored under this id any more. For work that knew the
     * chat when it began, and wrote for it for a while.
     */
    public function isDeleted(int $chatId): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('SELECT 1 FROM BCHATS WHERE BID = :id');
        $statement->bindValue('id', $chatId);

        return false === $statement->executeQuery()->fetchOne();
    }

    /**
     * The chat a message stands in, as the database knows it now.
     *
     * @return int|null 0 when it stands in none, null when the message is gone
     */
    public function idOfMessage(int $messageId): ?int
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('SELECT COALESCE(BCHATID, 0) FROM BMESSAGES WHERE BID = :id');
        $statement->bindValue('id', $messageId);
        $chatId = $statement->executeQuery()->fetchOne();

        return false === $chatId ? null : (int) $chatId;
    }

    /**
     * {@see lockForWrite()}, and the chat as it is stored now. Where it
     * belongs and who sees it are changed only under this lock.
     *
     * @return bool false when the chat is gone
     */
    public function holdAnew(Chat $chat): bool
    {
        if (!$this->lockForWrite((int) $chat->getId())) {
            return false;
        }
        $this->getEntityManager()->refresh($chat);

        return true;
    }

    /**
     * Puts the chat into a project or, with null, out of every one. It reads
     * the chat again first: shared in the meantime, it does not stay so in
     * another project.
     *
     * @return array{moved: bool, left: int|null} moved is false when the chat is gone or somebody else's by now; left is the project it was in
     */
    public function moveTo(Chat $chat, ?int $projectId): array
    {
        if (null === $chat->getId()) {
            $this->save($chat->setProjectId($projectId));

            return ['moved' => true, 'left' => null];
        }
        $userId = $chat->getUserId();

        return $this->getEntityManager()->wrapInTransaction(function () use ($chat, $projectId, $userId): array {
            if (!$this->holdAnew($chat) || $chat->getUserId() !== $userId) {
                return ['moved' => false, 'left' => null];
            }
            $left = $chat->getProjectId();
            $this->save($chat->setProjectId($projectId));

            return ['moved' => true, 'left' => $left];
        });
    }

    /**
     * The chat may have passed to somebody else since it was read: a turn
     * that began before goes on in the chat of its new owner.
     */
    public function followOwner(Chat $chat): void
    {
        $chatId = (int) $chat->getId();
        if ($chat->getUserId() !== ($this->findOwnerIdsByChatId([$chatId])[$chatId] ?? $chat->getUserId())) {
            $this->getEntityManager()->refresh($chat);
        }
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
     * The chats of one project a person sees that hold these messages.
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
            ->andWhere(self::SEEN)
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
     * @return list<int> every chat of this person, the oldest first
     */
    public function idsOf(int $userId): array
    {
        return array_map(intval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT BID FROM BCHATS WHERE BUSERID = :user ORDER BY BID',
            ['user' => $userId],
        ));
    }

    /**
     * Holds the rows of these chats until the open transaction ends, in one
     * order for everybody, so no two deletions wait for each other at once.
     *
     * @param list<int> $chatIds
     *
     * @return list<int> those that still exist and belong to this person
     */
    public function lockOwned(int $ownerId, array $chatIds): array
    {
        return array_map(intval(...), $this->columnOf(
            $chatIds,
            'SELECT BID FROM BCHATS WHERE BID IN (:ids) AND BUSERID = :owner ORDER BY BID FOR UPDATE',
            ['owner' => $ownerId],
        ));
    }

    /**
     * @param list<int> $chatIds
     *
     * @return list<int> the projects these chats are in
     */
    public function projectsOf(array $chatIds): array
    {
        return array_map(intval(...), $this->columnOf($chatIds, 'SELECT DISTINCT BPROJECTID FROM BCHATS WHERE BID IN (:ids) AND BPROJECTID IS NOT NULL'));
    }

    /**
     * @param list<int> $chatIds
     *
     * @return list<string> the stored preview pictures of their public links
     */
    public function previewImagesOf(array $chatIds): array
    {
        return array_map(strval(...), $this->columnOf($chatIds, "SELECT BOGIMAGEPATH FROM BCHATS WHERE BID IN (:ids) AND BOGIMAGEPATH <> ''"));
    }

    /**
     * Only the rows of the chats. What belongs to a chat goes before it, see
     * {@see \App\Service\Chat\ChatDeletionService}.
     *
     * @param list<int> $chatIds
     */
    public function deleteByIds(array $chatIds): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM BCHATS WHERE BID IN (:ids)',
            ['ids' => $chatIds],
            ['ids' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * @param list<int>          $chatIds
     * @param array<string, int> $parameters
     *
     * @return list<mixed>
     */
    private function columnOf(array $chatIds, string $sql, array $parameters = []): array
    {
        return [] === $chatIds ? [] : $this->getEntityManager()->getConnection()->fetchFirstColumn(
            $sql,
            ['ids' => $chatIds] + $parameters,
            ['ids' => ArrayParameterType::INTEGER],
        );
    }
}
