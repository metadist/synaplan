<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\File;
use App\Entity\ProjectFile;
use App\Model\ProjectFileViewer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\ORM\QueryBuilder;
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

        return self::keyed($rows);
    }

    /**
     * The rows of these files, keyed by file ID; a file without a row is missing.
     *
     * @param list<int> $fileIds
     *
     * @return array<int, ProjectFile>
     */
    public function byFiles(int $projectId, array $fileIds): array
    {
        if ([] === $fileIds) {
            return [];
        }
        /** @var list<ProjectFile> $rows */
        $rows = $this->findBy(['projectId' => $projectId, 'fileId' => $fileIds]);

        return self::keyed($rows);
    }

    /**
     * The rows of these mails and of every mail they sit in, keyed by file
     * ID. One query however deep the mails sit; two that name each other end
     * it as well.
     *
     * @param list<int> $mailIds
     *
     * @return array<int, ProjectFile>
     */
    public function mailsAndThoseAbove(int $projectId, array $mailIds): array
    {
        if ([] === $mailIds) {
            return [];
        }
        $mapping = new ResultSetMappingBuilder($this->getEntityManager());
        $mapping->addRootEntityFromClassMetadata(ProjectFile::class, 'pf');
        /** @var list<ProjectFile> $rows */
        $rows = $this->getEntityManager()->createNativeQuery(
            'WITH RECURSIVE mails (id) AS (
                SELECT BFILEID FROM BPROJECTFILES WHERE BPROJECTID = :project AND BFILEID IN (:mails)
                UNION
                SELECT inner_mail.BPARENTFILEID
                  FROM BPROJECTFILES inner_mail
                  JOIN mails ON mails.id = inner_mail.BFILEID
                 WHERE inner_mail.BPROJECTID = :project AND inner_mail.BPARENTFILEID IS NOT NULL
             )
             SELECT pf.* FROM BPROJECTFILES pf JOIN mails ON mails.id = pf.BFILEID WHERE pf.BPROJECTID = :project',
            $mapping,
        )
            ->setParameter('project', $projectId, ParameterType::INTEGER)
            ->setParameter('mails', $mailIds, ArrayParameterType::INTEGER)
            ->getResult();

        return self::keyed($rows);
    }

    /**
     * How many files of the project's folder came in with each of these
     * mails. A file without a row names its mail itself: `BSOURCEID` of the
     * source an unpacked attachment has.
     *
     * @param list<int> $mailIds
     *
     * @return array<int, int> by the ID of the mail; one without attachments is missing
     */
    public function attachmentCounts(int $projectId, int $userId, string $groupKey, string $source, array $mailIds, ?ProjectFileViewer $viewer = null): array
    {
        if ([] === $mailIds) {
            return [];
        }
        $counts = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT mail, COUNT(*) FROM (
                SELECT COALESCE(pf.BPARENTFILEID, IF(f.BSOURCE = :source, f.BSOURCEID, NULL)) AS mail
                  FROM BFILES f
                  LEFT JOIN BPROJECTFILES pf ON pf.BFILEID = f.BID AND pf.BPROJECTID = :project
                 WHERE f.BUSERID IN (:accounts) AND f.BGROUPKEY = :folder'
                .(null === $viewer ? '' : ' AND ((pf.BFILEID IS NULL AND f.BUSERID = :withoutRow) OR pf.BVISIBILITY = :shown OR pf.BADDEDBY = :viewer)').'
             ) attached WHERE mail IN (:mails) GROUP BY mail',
            ['source' => $source, 'project' => $projectId, 'accounts' => $viewer->accounts ?? [$userId], 'folder' => $groupKey, 'mails' => array_map(strval(...), $mailIds), ...(null === $viewer ? [] : ['shown' => ProjectFile::VISIBILITY_PROJECT, 'viewer' => $viewer->userId, 'withoutRow' => $viewer->seesWithoutRow()])],
            ['project' => ParameterType::INTEGER, 'accounts' => ArrayParameterType::INTEGER, 'mails' => ArrayParameterType::STRING],
        )->fetchAllKeyValue();

        return array_map(intval(...), $counts);
    }

    /**
     * Whether a file with this text was already read for the board, whatever
     * its name, and everybody who sees this one sees what came of it.
     */
    public function wasReadForBoard(ProjectFile $row, string $hash): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare(
            'SELECT 1 FROM BPROJECTFILES WHERE BPROJECTID = :project AND JSON_VALUE(BMETA, :path) = :hash
               AND (BVISIBILITY = :shown OR (BADDEDBY = :person AND :visibility <> :shown)) LIMIT 1'
        );
        $statement->bindValue('project', $row->getProjectId());
        $statement->bindValue('shown', ProjectFile::VISIBILITY_PROJECT);
        $statement->bindValue('person', $row->getAddedBy());
        $statement->bindValue('visibility', $row->getVisibility());
        $statement->bindValue('path', '$.'.ProjectFile::META_BOARD_READ);
        $statement->bindValue('hash', $hash);

        return false !== $statement->executeQuery()->fetchOne();
    }

    /**
     * @param list<ProjectFile> $rows
     *
     * @return array<int, ProjectFile>
     */
    private static function keyed(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row->getFileId()] = $row;
        }

        return $out;
    }

    /** As it is stored now; null for a file without a row. */
    public function visibilityOf(int $projectId, int $fileId): ?string
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('SELECT BVISIBILITY FROM BPROJECTFILES WHERE BPROJECTID = :project AND BFILEID = :file');
        $statement->bindValue('project', $projectId);
        $statement->bindValue('file', $fileId);
        $visibility = $statement->executeQuery()->fetchOne();

        return false === $visibility ? null : (string) $visibility;
    }

    /** Whether the file lies in this folder of this account now. */
    public function isInFolder(int $fileId, int $userId, string $groupKey): bool
    {
        $statement = $this->getEntityManager()->getConnection()->prepare('SELECT 1 FROM BFILES WHERE BID = :file AND BUSERID = :user AND BGROUPKEY = :folder');
        $statement->bindValue('file', $fileId);
        $statement->bindValue('user', $userId);
        $statement->bindValue('folder', $groupKey);

        return false !== $statement->executeQuery()->fetchOne();
    }

    /**
     * In whose account each of these files lies, and who sees it in the
     * project; a file without a row says nothing about that.
     *
     * @param list<int> $fileIds
     *
     * @return array<int, array{account: int, visibility: string|null}>
     */
    public function accountsAndVisibility(int $projectId, array $fileIds): array
    {
        if ([] === $fileIds) {
            return [];
        }
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('f.id AS id, f.userId AS account, pf.visibility AS visibility')
            ->from(File::class, 'f')
            ->leftJoin(ProjectFile::class, 'pf', 'WITH', 'pf.fileId = f.id AND pf.projectId = :project')
            ->where('f.id IN (:files)')
            ->setParameter('project', $projectId)
            ->setParameter('files', $fileIds)
            ->getQuery()
            ->getArrayResult();
        $known = [];
        foreach ($rows as $row) {
            $known[(int) $row['id']] = ['account' => (int) $row['account'], 'visibility' => $row['visibility']];
        }

        return $known;
    }

    public function findInProject(int $projectId, int $fileId): ?ProjectFile
    {
        $row = $this->findOneBy(['projectId' => $projectId, 'fileId' => $fileId]);

        return $row instanceof ProjectFile ? $row : null;
    }

    /**
     * What the entries read from these files are named after. The calendar
     * file of a mail is called "invite.ics" by nearly every program, so it
     * goes by its mail as long as that is in the project.
     *
     * @param list<int>         $fileIds
     * @param ProjectFileViewer $viewer  who reads the names; a file they do not see is not named to them
     *
     * @return array<int, array{id: int, name: string}|null> file id => the file to name, null for one the person does not see
     */
    public function sourcesInProject(array $fileIds, ProjectFileViewer $viewer): array
    {
        if ([] === $fileIds) {
            return [];
        }
        $rows = $this->createQueryBuilder('pf')
            ->select('f.id AS id, f.userId AS account, f.fileName AS name, f.fileType AS type, m.id AS mailId, m.fileName AS mailName, pf.visibility AS visibility, pf.addedBy AS addedBy, pm.visibility AS mailVisibility, pm.addedBy AS mailAddedBy')
            ->innerJoin(File::class, 'f', 'WITH', 'f.id = pf.fileId')
            ->leftJoin(ProjectFile::class, 'pm', 'WITH', 'pm.projectId = pf.projectId AND pm.fileId = pf.parentFileId')
            ->leftJoin(File::class, 'm', 'WITH', 'm.id = pm.fileId')
            ->where('pf.projectId = :project')
            ->andWhere('pf.fileId IN (:files)')
            ->setParameter('project', $viewer->projectId)
            ->setParameter('files', $fileIds)
            ->getQuery()
            ->getArrayResult();
        $sources = [];
        foreach ($rows as $row) {
            if (!\in_array((int) $row['account'], $viewer->accounts, true) || (ProjectFile::VISIBILITY_PROJECT !== $row['visibility'] && $viewer->userId !== (int) $row['addedBy'])) {
                $sources[(int) $row['id']] = null;
                continue;
            }
            $byMail = null !== $row['mailId']
                && (ProjectFile::VISIBILITY_PROJECT === $row['mailVisibility'] || $viewer->userId === (int) $row['mailAddedBy'])
                && 'ics' === strtolower((string) $row['type']);
            $sources[(int) $row['id']] = $byMail
                ? ['id' => (int) $row['mailId'], 'name' => (string) $row['mailName']]
                : ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $sources;
    }

    /**
     * Moves these files of one group to another; onto an existing name the two
     * merge. The files count as placed by a person.
     *
     * @param list<int> $fileIds
     */
    public function renameGroup(int $projectId, string $from, string $to, array $fileIds): int
    {
        return (int) $this->createQueryBuilder('pf')
            ->update()
            ->set('pf.group', ':to')
            ->set('pf.groupBy', ':person')
            ->where('pf.projectId = :project')
            ->andWhere('pf.group = :from')
            ->andWhere('pf.fileId IN (:files)')
            ->setParameter('files', $fileIds)
            ->setParameter('to', $to)
            ->setParameter('person', ProjectFile::BY_PERSON)
            ->setParameter('project', $projectId)
            ->setParameter('from', $from)
            ->getQuery()
            ->execute();
    }

    /**
     * The files of one group a person sees, with the account each lies in.
     *
     * @return array<int, int> file ID => account
     */
    public function inGroup(string $folder, string $group, ProjectFileViewer $viewer): array
    {
        $rows = self::seenBy($this->createQueryBuilder('pf'), $viewer)
            ->select('f.id AS id, f.userId AS account')
            ->innerJoin(File::class, 'f', 'WITH', 'f.id = pf.fileId')
            ->andWhere('pf.projectId = :project')
            ->andWhere('pf.group = :group')
            ->andWhere('f.groupKey = :folder')
            ->andWhere('f.userId IN (:accounts)')
            ->setParameter('project', $viewer->projectId)
            ->setParameter('group', $group)
            ->setParameter('folder', $folder)
            ->setParameter('accounts', $viewer->accounts)
            ->getQuery()
            ->getArrayResult();

        return array_map(intval(...), array_column($rows, 'account', 'id'));
    }

    /**
     * The project's groups, the fullest first.
     *
     * @return list<string>
     */
    public function groupsInProject(int $projectId, ?ProjectFileViewer $viewer = null): array
    {
        $query = $this->createQueryBuilder('pf');
        if (null !== $viewer) {
            self::seenBy($query->innerJoin(File::class, 'f', 'WITH', 'f.id = pf.fileId'), $viewer)
                ->andWhere('f.userId IN (:accounts)')
                ->setParameter('accounts', $viewer->accounts);
        }
        $rows = $query
            ->select('pf.group AS name, COUNT(pf.fileId) AS files')
            ->andWhere('pf.projectId = :project')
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
    public function otherFilesInFolder(int $projectId, int $userId, string $groupKey, array $exceptFileIds, int $limit, ?ProjectFileViewer $viewer = null): array
    {
        $rows = self::seenBy($this->getEntityManager()->createQueryBuilder(), $viewer)
            ->select('f.fileName AS name, pf.group AS grp')
            ->from(File::class, 'f')
            ->leftJoin(ProjectFile::class, 'pf', 'WITH', 'pf.fileId = f.id AND pf.projectId = :project')
            ->andWhere('f.userId IN (:accounts)')
            ->andWhere('f.groupKey = :folder')
            ->andWhere('f.id NOT IN (:except)')
            ->andWhere('pf.parentFileId IS NULL')
            ->orderBy('f.id', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('project', $projectId)
            ->setParameter('accounts', $viewer->accounts ?? [$userId])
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
     *
     * @param list<int> $accounts in which the folder is
     */
    public function countFilesInFolder(array $accounts, string $groupKey, ?ProjectFileViewer $viewer = null): int
    {
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(f.id)')
            ->from(File::class, 'f')
            ->where('f.userId IN (:accounts)')
            ->andWhere('f.groupKey = :folder')
            ->setParameter('accounts', $accounts)
            ->setParameter('folder', $groupKey);

        return (int) self::rowsSeenBy($query, $viewer)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The files of the project's folder whose text is in the index, the
     * newest first: IDs only, a text can be megabytes.
     *
     * @param list<int> $accounts in which the folder is
     *
     * @return list<int>
     */
    public function indexedInFolder(array $accounts, string $groupKey): array
    {
        $ids = $this->getEntityManager()->createQueryBuilder()
            ->select('f.id')
            ->from(File::class, 'f')
            ->where('f.userId IN (:accounts)')
            ->andWhere('f.groupKey = :folder')
            ->andWhere('f.vectorState = :state')
            ->orderBy('f.id', 'DESC')
            ->setParameter('accounts', $accounts)
            ->setParameter('folder', $groupKey)
            ->setParameter('state', File::VECTOR_STATE_VECTORIZED)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * The files of the project a person sees, by the account they lie in,
     * the newest first: what a search of the folder may look into.
     *
     * @return array<int, non-empty-list<int>>
     */
    public function idsSeenBy(string $groupKey, ProjectFileViewer $viewer): array
    {
        $query = $this->getEntityManager()->createQueryBuilder()
            ->select('f.id AS id, f.userId AS account')
            ->from(File::class, 'f')
            ->where('f.userId IN (:accounts)')
            ->andWhere('f.groupKey = :folder')
            ->orderBy('f.id', 'DESC')
            ->setParameter('accounts', $viewer->accounts)
            ->setParameter('folder', $groupKey);
        $ids = [];
        foreach (self::rowsSeenBy($query, $viewer)->getQuery()->getArrayResult() as $row) {
            $ids[(int) $row['account']][] = (int) $row['id'];
        }

        return $ids;
    }

    /** Joins the project rows and leaves out what the person may not see. */
    private static function rowsSeenBy(QueryBuilder $query, ?ProjectFileViewer $viewer): QueryBuilder
    {
        return null === $viewer ? $query : self::seenBy($query, $viewer)
            ->leftJoin(ProjectFile::class, 'pf', 'WITH', 'pf.fileId = f.id AND pf.projectId = :project')
            ->setParameter('project', $viewer->projectId);
    }

    /** `f` is the file, `pf` its row in the project. */
    private static function seenBy(QueryBuilder $query, ?ProjectFileViewer $viewer): QueryBuilder
    {
        return null === $viewer ? $query : $query
            ->andWhere('((pf.fileId IS NULL AND f.userId = :withoutRow) OR pf.visibility = :shown OR pf.addedBy = :viewer)')
            ->setParameter('withoutRow', $viewer->seesWithoutRow())
            ->setParameter('shown', ProjectFile::VISIBILITY_PROJECT)
            ->setParameter('viewer', $viewer->userId);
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
