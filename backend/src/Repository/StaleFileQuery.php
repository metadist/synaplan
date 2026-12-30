<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\File;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/** Files whose reading or indexing gave no sign for a while. */
readonly class StaleFileQuery
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Ages from the last status change, so an old upload that is read again
     * is not treated as already expired. One file at a time: each row carries
     * the whole text of its file.
     *
     * @param list<string> $statuses
     *
     * @return iterable<File>
     */
    public function find(int $cutoffUnix, array $statuses, int $limit): iterable
    {
        $ids = $this->em->createQueryBuilder()
            ->select('f.id')
            ->from(File::class, 'f')
            ->where('f.status IN (:statuses)')
            ->andWhere('COALESCE(f.updatedAt, f.createdAt) < :cutoff')
            ->setParameter('statuses', $statuses, ArrayParameterType::STRING)
            ->setParameter('cutoff', $cutoffUnix)
            ->orderBy('f.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();
        foreach ($ids as $id) {
            $file = $this->em->find(File::class, $id);
            if (null !== $file) {
                yield $file;
            }
        }
    }
}
