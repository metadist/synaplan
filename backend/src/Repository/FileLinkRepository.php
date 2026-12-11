<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FileLink;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Public links to files.
 *
 * @extends ServiceEntityRepository<FileLink>
 */
class FileLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FileLink::class);
    }

    public function findByToken(string $token): ?FileLink
    {
        return $this->findOneBy(['token' => $token]);
    }

    public function findForFile(int $fileId): ?FileLink
    {
        return $this->findOneBy(['fileId' => $fileId]);
    }

    /** Replaces the file's link with this one. */
    public function replace(FileLink $link): void
    {
        $this->removeForFile($link->getFileId());
        $this->getEntityManager()->persist($link);
        $this->getEntityManager()->flush();
    }

    public function removeForFile(int $fileId): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(FileLink::class, 'l')
            ->where('l.fileId = :file')
            ->setParameter('file', $fileId)
            ->getQuery()
            ->execute();
    }
}
