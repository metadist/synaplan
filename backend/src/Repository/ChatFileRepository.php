<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\File;
use App\Entity\Message;
use App\Model\ProjectFolder;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Every file of one chat, uncapped and paged: files attached to its
 * messages, files made for its messages, and, when the chat is in a
 * project, the project's sources (its knowledge folder).
 *
 * Each query is bound to the owner of the chat: a file counts only when the
 * chat is theirs and the file is theirs or of somebody who wrote in it, so a
 * file ID from somewhere else never resolves. A project's sources are the
 * owner's alone.
 *
 * @extends ServiceEntityRepository<File>
 */
final class ChatFileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly SharedChatRepository $writers)
    {
        parent::__construct($registry, File::class);
    }

    /**
     * Newest first.
     *
     * @return list<File>
     */
    public function page(int $userId, int $chatId, ?ProjectFolder $folder, int $offset, int $limit): array
    {
        if ($chatId <= 0 || $limit <= 0) {
            return [];
        }

        /** @var list<File> $files */
        $files = $this->scoped($userId, $chatId, $folder)
            ->orderBy('f.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $files;
    }

    public function total(int $userId, int $chatId, ?ProjectFolder $folder): int
    {
        if ($chatId <= 0) {
            return 0;
        }

        return (int) $this->scoped($userId, $chatId, $folder)
            ->select('COUNT(DISTINCT f.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** The file with this ID when it belongs to the chat (or its project), else null. */
    public function findInChat(int $userId, int $chatId, ?ProjectFolder $folder, int $fileId): ?File
    {
        if ($chatId <= 0 || $fileId <= 0) {
            return null;
        }

        $file = $this->scoped($userId, $chatId, $folder)
            ->andWhere('f.id = :fileId')
            ->setParameter('fileId', $fileId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $file instanceof File ? $file : null;
    }

    /**
     * The files of an incognito session, newest first: the person's own
     * ephemeral files among $fileIds, which only the session lists.
     *
     * @param list<int> $fileIds
     *
     * @return list<File>
     */
    public function pageIncognito(int $userId, array $fileIds, int $offset, int $limit): array
    {
        if ([] === $fileIds) {
            return [];
        }

        /** @var list<File> $files */
        $files = $this->incognito($userId, $fileIds)
            ->orderBy('f.createdAt', 'DESC')
            ->addOrderBy('f.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();

        return $files;
    }

    /** @param list<int> $fileIds */
    public function totalIncognito(int $userId, array $fileIds): int
    {
        if ([] === $fileIds) {
            return 0;
        }

        return (int) $this->incognito($userId, $fileIds)
            ->select('COUNT(f.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The file with this ID when it is one of the incognito session's files.
     *
     * @param list<int> $fileIds
     */
    public function findIncognito(int $userId, array $fileIds, int $fileId): ?File
    {
        if ($fileId <= 0 || !\in_array($fileId, $fileIds, true)) {
            return null;
        }

        $file = $this->incognito($userId, [$fileId])
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $file instanceof File ? $file : null;
    }

    /** @param list<int> $fileIds */
    private function incognito(int $userId, array $fileIds): QueryBuilder
    {
        return $this->createQueryBuilder('f')
            ->where('f.userId = :userId')
            ->andWhere('f.ephemeral = true')
            ->andWhere('f.id IN (:ids)')
            ->setParameter('userId', $userId)
            ->setParameter('ids', $fileIds, ArrayParameterType::INTEGER);
    }

    private function scoped(int $userId, int $chatId, ?ProjectFolder $folder): QueryBuilder
    {
        $em = $this->getEntityManager();
        $messageIds = $em->createQueryBuilder()
            ->select('chatMessage.id')
            ->from(Message::class, 'chatMessage')
            ->where('chatMessage.chatId = :chatId')
            ->andWhere('chatMessage.userId = :userId')
            ->getDQL();
        $attachedIds = $em->createQueryBuilder()
            ->select('attached.id')
            ->from(Message::class, 'msg')
            ->innerJoin('msg.files', 'attached')
            ->where('msg.chatId = :chatId')
            ->andWhere('msg.userId = :userId')
            ->getDQL();

        $inChat = 'f.userId IN (:people) AND (f.messageId IN ('.$messageIds.') OR f.id IN ('.$attachedIds.'))';
        $qb = $this->createQueryBuilder('f')
            ->distinct()
            ->setParameter('people', [$userId, ...$this->writers->otherWriters($chatId)], ArrayParameterType::INTEGER)
            ->setParameter('userId', $userId)
            ->setParameter('chatId', $chatId);
        if (null === $folder || '' === $folder->groupKey || $folder->isEmpty()) {
            return $qb->where($inChat);
        }

        // A project source the cloud reported deleted, or an incognito
        // upload, is hidden from the Files list; a run does not see it either.
        $source = 'f.userId IN (:folderAccounts) AND f.groupKey = :groupKey AND f.sourceDeletedAt IS NULL AND f.ephemeral = false';
        $qb->setParameter('folderAccounts', $folder->accounts(), ArrayParameterType::INTEGER)->setParameter('groupKey', $folder->groupKey);
        if (null !== $folder->files) {
            $source .= ' AND f.id IN (:seen)';
            $qb->setParameter('seen', $folder->fileIds(), ArrayParameterType::INTEGER);
        }

        return $qb->where('(('.$inChat.') OR ('.$source.'))');
    }
}
