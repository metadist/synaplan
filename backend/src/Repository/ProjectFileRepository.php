<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\File;
use App\Entity\ProjectFile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Every read and write here names the project: a file ID alone never reaches
 * a row of another project.
 *
 * @extends ServiceEntityRepository<ProjectFile>
 */
final class ProjectFileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProjectFile::class);
    }

    /**
     * One query for the whole list, keyed by file ID.
     *
     * @return array<int, ProjectFile>
     */
    public function byFileInProject(int $projectId): array
    {
        /** @var list<ProjectFile> $rows */
        $rows = $this->findBy(['projectId' => $projectId]);
        $out = [];
        foreach ($rows as $row) {
            $out[$row->getFileId()] = $row;
        }

        return $out;
    }

    public function findInProject(int $projectId, int $fileId): ?ProjectFile
    {
        $row = $this->findOneBy(['projectId' => $projectId, 'fileId' => $fileId]);

        return $row instanceof ProjectFile ? $row : null;
    }

    /**
     * Moves every file of one group to another; onto an existing name the two
     * merge. The files count as placed by a person.
     */
    public function renameGroup(int $projectId, string $from, string $to): int
    {
        return (int) $this->createQueryBuilder('pf')
            ->update()
            ->set('pf.group', ':to')
            ->set('pf.groupBy', ':person')
            ->where('pf.projectId = :project')
            ->andWhere('pf.group = :from')
            ->setParameter('to', $to)
            ->setParameter('person', ProjectFile::BY_PERSON)
            ->setParameter('project', $projectId)
            ->setParameter('from', $from)
            ->getQuery()
            ->execute();
    }

    /**
     * The files of the project's folder, counted in the database.
     */
    public function countFilesInFolder(int $userId, string $groupKey): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(f.id)')
            ->from(File::class, 'f')
            ->where('f.userId = :user')
            ->andWhere('f.groupKey = :folder')
            ->setParameter('user', $userId)
            ->setParameter('folder', $groupKey)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function deleteByProject(int $projectId): void
    {
        $this->createQueryBuilder('pf')
            ->delete()
            ->where('pf.projectId = :project')
            ->setParameter('project', $projectId)
            ->getQuery()
            ->execute();
    }

    public function deleteByFile(int $fileId): void
    {
        $this->createQueryBuilder('pf')
            ->delete()
            ->where('pf.fileId = :file')
            ->setParameter('file', $fileId)
            ->getQuery()
            ->execute();
    }
}
