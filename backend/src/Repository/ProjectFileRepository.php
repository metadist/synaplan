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
     * @param list<int> $fileIds
     *
     * @return array<int, string> file ID => name, only for files of this project
     */
    public function namesInProject(int $projectId, array $fileIds): array
    {
        if ([] === $fileIds) {
            return [];
        }
        $rows = $this->createQueryBuilder('pf')
            ->select('f.id AS id, f.fileName AS name')
            ->innerJoin(File::class, 'f', 'WITH', 'f.id = pf.fileId')
            ->where('pf.projectId = :project')
            ->andWhere('pf.fileId IN (:files)')
            ->setParameter('project', $projectId)
            ->setParameter('files', $fileIds)
            ->getQuery()
            ->getArrayResult();
        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        return $names;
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
     * The project's groups, the fullest first.
     *
     * @return list<string>
     */
    public function groupsInProject(int $projectId): array
    {
        $rows = $this->createQueryBuilder('pf')
            ->select('pf.group AS name, COUNT(pf.fileId) AS files')
            ->where('pf.projectId = :project')
            ->andWhere('pf.group IS NOT NULL')
            ->groupBy('pf.group')
            ->orderBy('files', 'DESC')
            ->addOrderBy('name', 'ASC')
            ->setParameter('project', $projectId)
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(static fn (array $row): string => (string) $row['name'], $rows));
    }

    /**
     * The other files of the project's folder with the group each has, the
     * newest first, for the sorter's view of the project. Attachments follow
     * their mail and are left out.
     *
     * @param list<int> $exceptFileIds the files being placed right now
     *
     * @return list<array{name: string, group: ?string}>
     */
    public function otherFilesInFolder(int $projectId, int $userId, string $groupKey, array $exceptFileIds, int $limit): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('f.fileName AS name, pf.group AS grp')
            ->from(File::class, 'f')
            ->leftJoin(ProjectFile::class, 'pf', 'WITH', 'pf.fileId = f.id AND pf.projectId = :project')
            ->where('f.userId = :user')
            ->andWhere('f.groupKey = :folder')
            ->andWhere('f.id NOT IN (:except)')
            ->andWhere('pf.parentFileId IS NULL')
            ->orderBy('f.id', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('project', $projectId)
            ->setParameter('user', $userId)
            ->setParameter('folder', $groupKey)
            ->setParameter('except', [] === $exceptFileIds ? [0] : $exceptFileIds)
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(
            static fn (array $row): array => ['name' => (string) $row['name'], 'group' => null !== $row['grp'] ? (string) $row['grp'] : null],
            $rows,
        ));
    }

    /**
     * The rows of one person in the project that the sorter has not placed:
     * no group, not placed by a person, not an attachment. The oldest first.
     *
     * @return list<ProjectFile>
     */
    public function unplacedBy(int $projectId, int $addedBy, int $limit): array
    {
        /** @var list<ProjectFile> $rows */
        $rows = $this->createQueryBuilder('pf')
            ->where('pf.projectId = :project')
            ->andWhere('pf.addedBy = :person')
            ->andWhere('pf.group IS NULL')
            ->andWhere('pf.groupBy = :by')
            ->andWhere('pf.parentFileId IS NULL')
            ->orderBy('pf.fileId', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('project', $projectId)
            ->setParameter('person', $addedBy)
            ->setParameter('by', ProjectFile::BY_AI)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * The attachments of one mail that sit in the project's folder: owner,
     * folder and mail are all named, so a file of another account or another
     * folder never comes back.
     *
     * @return list<File>
     */
    public function attachmentsInFolder(int $userId, string $groupKey, int $mailFileId, string $source): array
    {
        /** @var list<File> $files */
        $files = $this->getEntityManager()->createQueryBuilder()
            ->select('f')
            ->from(File::class, 'f')
            ->where('f.userId = :user')
            ->andWhere('f.groupKey = :folder')
            ->andWhere('f.source = :source')
            ->andWhere('f.sourceId = :mail')
            ->setParameter('user', $userId)
            ->setParameter('folder', $groupKey)
            ->setParameter('source', $source)
            ->setParameter('mail', (string) $mailFileId)
            ->getQuery()
            ->getResult();

        return $files;
    }

    /**
     * How many files of the project wait for the background unit: handed
     * over since `$since`, not yet in a group, and not placed by a person.
     */
    public function countWaiting(int $projectId, int $since): int
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT COUNT(*) FROM BPROJECTFILES
              WHERE BPROJECTID = :project
                AND BGROUP IS NULL
                AND BGROUPBY = :by
                AND CAST(JSON_VALUE(BMETA, :path) AS UNSIGNED) >= :since'
        );
        $statement->bindValue('project', $projectId);
        $statement->bindValue('by', ProjectFile::BY_AI);
        $statement->bindValue('path', '$.'.ProjectFile::META_READ_QUEUED);
        $statement->bindValue('since', $since);

        return (int) $statement->executeQuery()->fetchOne();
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

    /**
     * The files of the project's folder whose text is in the index, the
     * newest first: IDs only, a text can be megabytes.
     *
     * @return list<int>
     */
    public function indexedInFolder(int $userId, string $groupKey): array
    {
        $ids = $this->getEntityManager()->createQueryBuilder()
            ->select('f.id')
            ->from(File::class, 'f')
            ->where('f.userId = :user')
            ->andWhere('f.groupKey = :folder')
            ->andWhere('f.vectorState = :state')
            ->orderBy('f.id', 'DESC')
            ->setParameter('user', $userId)
            ->setParameter('folder', $groupKey)
            ->setParameter('state', File::VECTOR_STATE_VECTORIZED)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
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
