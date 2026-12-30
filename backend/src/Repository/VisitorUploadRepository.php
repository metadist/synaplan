<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\WidgetSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Files a widget visitor uploaded. Such a file is bound to the visitor's
 * widget session (`BUSERSESSIONID`); no other file carries a session id.
 *
 * @extends ServiceEntityRepository<File>
 */
final class VisitorUploadRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, File::class);
    }

    /**
     * @param list<int> $fileIds
     *
     * @return list<int> the ids among them that are visitor uploads
     */
    public function idsAmong(array $fileIds): array
    {
        if ([] === $fileIds) {
            return [];
        }

        $ids = $this->createQueryBuilder('f')
            ->select('f.id')
            ->where('f.id IN (:ids)')
            ->andWhere('f.userSessionId IS NOT NULL')
            ->setParameter('ids', $fileIds)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * @return list<File>
     */
    public function ofSession(int $sessionRowId): array
    {
        return $this->findBy(['userSessionId' => $sessionRowId], ['id' => 'ASC']);
    }

    /**
     * Uploads whose session is deleted and that no stored message shows, in
     * id order: nobody can open them any more. A visitor has no account, so a
     * file that names one is never among them.
     *
     * @return list<int>
     */
    public function idsWithoutSessionAfter(int $afterId, int $createdBefore, int $limit): array
    {
        return array_map(intval(...), $this->createQueryBuilder('f')
            ->select('f.id')
            ->where('f.id > :after')
            ->andWhere('f.userId = 0')
            ->andWhere('f.userSessionId > 0')
            ->andWhere('f.createdAt < :createdBefore')
            ->andWhere(sprintf('NOT EXISTS (SELECT ws.id FROM %s ws WHERE ws.id = f.userSessionId)', WidgetSession::class))
            ->andWhere(sprintf('NOT EXISTS (SELECT m.id FROM %s m JOIN m.files mf WHERE mf.id = f.id)', Message::class))
            ->setParameter('after', $afterId)
            ->setParameter('createdBefore', $createdBefore)
            ->orderBy('f.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Visitor uploads in id order, one page at a time.
     *
     * @return list<File>
     */
    public function pageAfter(int $afterId, int $limit): array
    {
        return $this->createQueryBuilder('f')
            ->where('f.userSessionId IS NOT NULL')
            ->andWhere('f.id > :after')
            ->setParameter('after', $afterId)
            ->orderBy('f.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
