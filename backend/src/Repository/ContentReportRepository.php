<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ContentReport;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ContentReport>
 */
class ContentReportRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ContentReport::class);
    }

    public function save(ContentReport $report, bool $flush = true): void
    {
        $this->getEntityManager()->persist($report);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @return ContentReport[]
     */
    public function findFiltered(?string $status, int $limit, int $offset): array
    {
        $qb = $this->createQueryBuilder('r')
            ->orderBy('r.id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);

        if (null !== $status && '' !== $status) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }

    public function countFiltered(?string $status): int
    {
        $qb = $this->createQueryBuilder('r')->select('COUNT(r.id)');

        if (null !== $status && '' !== $status) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * The reporter's open report on the same content, if any.
     */
    public function findOpenByReporter(int $reporterId, string $contentType, int $contentId): ?ContentReport
    {
        return $this->findOneBy([
            'reporterId' => $reporterId,
            'contentType' => $contentType,
            'contentId' => $contentId,
            'status' => ContentReport::STATUS_OPEN,
        ]);
    }

    /**
     * Open reports about shared content that point at the same chat (any of
     * its messages, or the chat as a whole) or the same file.
     *
     * @return list<ContentReport>
     */
    public function findOpenSharedFor(?int $chatId, ?int $fileId): array
    {
        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.status = :open')
            ->andWhere('r.kind = :shared')
            ->setParameter('open', ContentReport::STATUS_OPEN)
            ->setParameter('shared', ContentReport::KIND_SHARED_CONTENT);
        if (null !== $chatId) {
            $qb->andWhere('r.chatId = :chat')->setParameter('chat', $chatId);
        } elseif (null !== $fileId) {
            $qb->andWhere('r.contentType = :file AND r.contentId = :id')
                ->setParameter('file', ContentReport::CONTENT_TYPE_FILE)
                ->setParameter('id', $fileId);
        } else {
            return [];
        }

        /** @var list<ContentReport> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    /**
     * Account deletion. Reports that copy the person's content go: reports on
     * content they own, and their feedback on answers in their own chats.
     * A report they filed on someone else's content stays open for review,
     * as a report without a reporter.
     */
    public function eraseForUser(int $userId): void
    {
        $this->createQueryBuilder('r')
            ->delete()
            ->where('r.reportedUserId = :user OR (r.reporterId = :user AND r.kind = :feedback)')
            ->setParameter('user', $userId)
            ->setParameter('feedback', ContentReport::KIND_AI_OUTPUT)
            ->getQuery()
            ->execute();

        $this->createQueryBuilder('r')
            ->update()
            ->set('r.reporterId', ':anonymous')
            ->where('r.reporterId = :user')
            ->setParameter('anonymous', ContentReport::ANONYMOUS_REPORTER)
            ->setParameter('user', $userId)
            ->getQuery()
            ->execute();
    }
}
