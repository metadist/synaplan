<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<File>
 */
class FileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, File::class);
    }

    public function save(File $file, bool $flush = true): void
    {
        $this->getEntityManager()->persist($file);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * @param array<int>                                                                                                                                                                                                  $vectorFileIds
     * @param array{search?: ?string, file_type?: ?string, date_from?: ?int, date_to?: ?int, source?: ?string, exclude_source?: ?string, vector_state?: ?string, origin_kind?: ?string, incoming?: ?bool, sort?: ?string} $filters
     *
     * @return array{files: File[], total: int}
     */
    public function findByUserPaginated(
        int $userId,
        ?string $groupKey,
        int $offset,
        int $limit,
        array $vectorFileIds = [],
        array $filters = [],
    ): array {
        $qb = $this->libraryRows('mf', $userId);

        // "0" is a legal folder name. A truthy check would drop the filter.
        if (null !== $groupKey && '' !== $groupKey) {
            if (!empty($vectorFileIds)) {
                $qb->andWhere('(mf.groupKey = :groupKey OR mf.id IN (:vectorFileIds))')
                    ->setParameter('groupKey', $groupKey)
                    ->setParameter('vectorFileIds', $vectorFileIds);
            } else {
                $qb->andWhere('mf.groupKey = :groupKey')
                    ->setParameter('groupKey', $groupKey);
            }
        }

        $this->applyListingFilters($qb, 'mf', $filters);

        [$sortField, $sortDir] = $this->resolveSort($filters['sort'] ?? null);
        $qb->orderBy('mf.'.$sortField, $sortDir);

        $total = (int) (clone $qb)->select('COUNT(DISTINCT mf.id)')->getQuery()->getSingleScalarResult();

        $files = $qb->select('DISTINCT mf')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return ['files' => $files, 'total' => $total];
    }

    /**
     * True when the account holds a file: the owner's files, a project's
     * sources included, without incognito uploads.
     */
    public function existsForUser(int $userId): bool
    {
        $found = $this->createQueryBuilder('mf')
            ->select('mf.id')
            ->where('mf.userId = :userId')
            ->andWhere('mf.ephemeral = false')
            ->setParameter('userId', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();

        return [] !== $found;
    }

    /**
     * The rows the Library and the file pickers show: the owner's files,
     * without incognito uploads and without the sources of a project, which
     * live in the project (folder `project:<uuid>`).
     */
    private function libraryRows(string $alias, int $userId): QueryBuilder
    {
        return $this->createQueryBuilder($alias)
            ->where(sprintf('%s.userId = :userId', $alias))
            ->andWhere(sprintf('%s.ephemeral = false', $alias))
            ->andWhere(sprintf('(%1$s.groupKey IS NULL OR %1$s.groupKey NOT LIKE :projectFolders)', $alias))
            ->setParameter('userId', $userId)
            ->setParameter('projectFolders', Project::GROUP_KEY_LIKE);
    }

    /**
     * Map a client sort token to a safe (field, direction) pair. Defaults to
     * newest first; unknown tokens fall back to the default to avoid DQL
     * injection via the order-by clause.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveSort(?string $sort): array
    {
        return match ($sort) {
            'name_asc' => ['fileName', 'ASC'],
            'name_desc' => ['fileName', 'DESC'],
            'size_asc' => ['fileSize', 'ASC'],
            'size_desc' => ['fileSize', 'DESC'],
            'date_asc' => ['createdAt', 'ASC'],
            default => ['createdAt', 'DESC'],
        };
    }

    /**
     * Faceted counts for the file manager filter bar + Incoming tab badge
     * (03_file-management.md §5, GET /files/facets). One grouped query per
     * dimension keeps this fast and index-friendly.
     *
     * @return array{source: array<string, int>, vector_state: array<string, int>, incoming: int, total: int}
     */
    public function getFacetsByUser(int $userId): array
    {
        $sourceRows = $this->libraryRows('f', $userId)
            ->select('f.source AS k, COUNT(f.id) AS c')
            ->groupBy('f.source')
            ->getQuery()
            ->getResult();

        $stateRows = $this->libraryRows('f', $userId)
            ->select('f.vectorState AS k, COUNT(f.id) AS c')
            ->groupBy('f.vectorState')
            ->getQuery()
            ->getResult();

        $bySource = [];
        $total = 0;
        foreach ($sourceRows as $row) {
            $count = (int) $row['c'];
            $bySource[(string) $row['k']] = $count;
            $total += $count;
        }

        $byState = [];
        foreach ($stateRows as $row) {
            $byState[(string) $row['k']] = (int) $row['c'];
        }

        $incoming = (int) $this->libraryRows('f', $userId)
            ->select('COUNT(f.id)')
            ->andWhere('f.incoming = true')
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'source' => $bySource,
            'vector_state' => $byState,
            'incoming' => $incoming,
            'total' => $total,
        ];
    }

    /**
     * Find the user's files matching the given ids (for bulk triage / accept).
     *
     * @param array<int> $ids
     *
     * @return File[]
     */
    public function findByUserAndIds(int $userId, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return $this->createQueryBuilder('f')
            ->where('f.userId = :userId')
            ->andWhere('f.id IN (:ids)')
            ->setParameter('userId', $userId)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * Image files linked to the given chat messages, newest first.
     *
     * Generated media rides the legacy path channel on the message and is only
     * connected to BFILES through BMESSAGEID, so a picture created earlier in
     * the conversation is invisible to the message relation (#1382).
     *
     * @param list<int> $messageIds
     *
     * @return list<File>
     */
    public function findImagesByMessageIds(int $userId, array $messageIds, int $limit = 30): array
    {
        return $this->findByMessageIds($userId, $messageIds, $limit, true);
    }

    /**
     * Every file linked to the given chat messages, newest first.
     *
     * The unfiltered sibling of {@see findImagesByMessageIds()}: a follow-up
     * request can reference any artifact of the conversation, not just a
     * picture, so the shared conversation catalog needs documents and audio
     * through the same BMESSAGEID channel.
     *
     * @param list<int> $messageIds
     *
     * @return list<File>
     */
    public function findFilesByMessageIds(int $userId, array $messageIds, int $limit = 30): array
    {
        return $this->findByMessageIds($userId, $messageIds, $limit, false);
    }

    /**
     * Every file linked to any message in this chat, newest first.
     *
     * The history window can drop the upload turn, so a follow-up that only
     * walks the messages still in the thread will miss the PDF. Chat-scoped
     * lookup keeps those files available for the catalog and DAG fallback.
     *
     * Query by chat via subselects so a long conversation does not materialize
     * every message ID into an `IN (...)` list before `$limit` can apply.
     *
     * @return list<File>
     */
    public function findFilesByChatId(int $userId, int $chatId, int $limit = 30): array
    {
        if ($chatId <= 0) {
            return [];
        }

        return $this->filesOfChat($userId, $chatId)
            ->orderBy('f.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The file, when a message of this chat made it or carries it.
     */
    public function findOneInChat(int $fileId, int $userId, int $chatId): ?File
    {
        if ($fileId <= 0 || $chatId <= 0) {
            return null;
        }

        $file = $this->filesOfChat($userId, $chatId)
            ->andWhere('f.id = :fileId')
            ->setParameter('fileId', $fileId)
            ->getQuery()
            ->getOneOrNullResult();

        return $file instanceof File ? $file : null;
    }

    private function filesOfChat(int $userId, int $chatId): QueryBuilder
    {
        $messageIdsDql = $this->getEntityManager()->createQueryBuilder()
            ->select('chatMessage.id')
            ->from(Message::class, 'chatMessage')
            ->where('chatMessage.chatId = :chatId')
            ->andWhere('chatMessage.userId = :userId')
            ->getDQL();

        $attachedIdsDql = $this->getEntityManager()->createQueryBuilder()
            ->select('attached.id')
            ->from(Message::class, 'msg')
            ->innerJoin('msg.files', 'attached')
            ->where('msg.chatId = :chatId')
            ->andWhere('msg.userId = :userId')
            ->andWhere('attached.userId = :userId')
            ->getDQL();

        return $this->createQueryBuilder('f')
            ->distinct()
            ->where('f.userId = :userId')
            ->andWhere('(f.messageId IN ('.$messageIdsDql.') OR f.id IN ('.$attachedIdsDql.'))')
            ->setParameter('userId', $userId)
            ->setParameter('chatId', $chatId);
    }

    /**
     * Every file linked to the given chat messages, without a result cap.
     *
     * Used by conversation cleanup, where truncating the result would leave
     * rows pointing at deleted messages (#1826).
     *
     * @param list<int> $messageIds
     *
     * @return list<File>
     */
    public function findAllFilesByMessageIds(int $userId, array $messageIds): array
    {
        return $this->findByMessageIds($userId, $messageIds, null, false);
    }

    /**
     * @param list<int> $messageIds
     *
     * @return list<File>
     */
    private function findByMessageIds(int $userId, array $messageIds, ?int $limit, bool $imagesOnly): array
    {
        if ([] === $messageIds) {
            return [];
        }

        // Generated documents are stored with a null BMESSAGEID and linked
        // through BMESSAGE_FILE_ATTACHMENTS (`Message::addFile()`). Cleanup
        // and the conversation file list must see both channels.
        $attachedIds = $this->getEntityManager()->createQueryBuilder()
            ->select('attached.id')
            ->from(Message::class, 'msg')
            ->innerJoin('msg.files', 'attached')
            ->where('msg.id IN (:messageIds)')
            ->andWhere('attached.userId = :userId')
            ->getDQL();

        $qb = $this->createQueryBuilder('f')
            ->distinct()
            ->where('f.userId = :userId')
            ->andWhere('(f.messageId IN (:messageIds) OR f.id IN ('.$attachedIds.'))')
            ->setParameter('userId', $userId)
            ->setParameter('messageIds', $messageIds)
            ->orderBy('f.id', 'DESC');

        if (null !== $limit) {
            $qb->setMaxResults($limit);
        }

        if ($imagesOnly) {
            $qb->andWhere('f.fileMime LIKE :imageMime OR f.fileType IN (:imageTypes)')
                ->setParameter('imageMime', 'image/%')
                ->setParameter('imageTypes', ['image', 'png', 'jpg', 'jpeg', 'gif', 'webp']);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Resolve the existing file to replace for a CORE-4 overwrite upload.
     *
     * Primary match is the stable external identity (user, source, source_id);
     * when the source carries no id we fall back to (user, group_key,
     * original_name) so a re-sync of the same document still overwrites in place
     * instead of duplicating. Returns the most recent match, or null when this
     * is genuinely a new file.
     */
    public function findForOverwrite(
        int $userId,
        string $source,
        ?string $sourceId,
        ?string $groupKey,
        ?string $originalName,
        ?string $sourceInstance = null,
    ): ?File {
        if (null !== $sourceId && '' !== trim($sourceId)) {
            $qb = $this->createQueryBuilder('f')
                ->where('f.userId = :userId')
                ->andWhere('f.source = :source')
                ->andWhere('f.sourceId = :sourceId')
                ->setParameter('userId', $userId)
                ->setParameter('source', $source)
                ->setParameter('sourceId', trim($sourceId));
            $this->preferExactInstance($qb, $sourceInstance);

            return $this->claim($qb->setMaxResults(1)->getQuery()->getOneOrNullResult(), $userId, $source, $sourceInstance);
        }

        if (null !== $originalName && '' !== trim($originalName)) {
            $qb = $this->createQueryBuilder('f')
                ->where('f.userId = :userId')
                ->andWhere('f.source = :source')
                ->andWhere('f.originalName = :originalName')
                ->setParameter('userId', $userId)
                ->setParameter('source', $source)
                ->setParameter('originalName', trim($originalName));

            if (null !== $groupKey && '' !== $groupKey) {
                $qb->andWhere('f.groupKey = :groupKey')->setParameter('groupKey', $groupKey);
            }
            $this->preferExactInstance($qb, $sourceInstance);

            return $this->claim($qb->setMaxResults(1)->getQuery()->getOneOrNullResult(), $userId, $source, $sourceInstance);
        }

        return null;
    }

    /**
     * Load a user's files for the given external source ids, keyed by source id,
     * for the CORE-4 bulk stale check. When several rows share a source id (a
     * pre-overwrite duplicate) the most recent wins.
     *
     * @param array<int, string> $sourceIds
     *
     * @return array<string, File>
     */
    public function findByUserSourceIds(int $userId, string $source, array $sourceIds, ?string $sourceInstance = null): array
    {
        $sourceIds = array_values(array_filter(array_map('trim', $sourceIds), static fn (string $s): bool => '' !== $s));
        if ([] === $sourceIds) {
            return [];
        }

        $qb = $this->createQueryBuilder('f')
            ->where('f.userId = :userId')
            ->andWhere('f.source = :source')
            ->andWhere('f.sourceId IN (:sourceIds)')
            ->setParameter('userId', $userId)
            ->setParameter('source', $source)
            ->setParameter('sourceIds', $sourceIds)
            ->orderBy('f.id', 'ASC');
        $this->restrictInstance($qb, $sourceInstance);
        $rows = $qb->getQuery()->getResult();
        foreach ($rows as $index => $row) {
            $claimed = $this->claim($row, $userId, $source, $sourceInstance);
            if (!$claimed instanceof File) {
                unset($rows[$index]);
            }
        }

        $map = [];
        foreach ($rows as $file) {
            $sid = $file->getSourceId();
            if (null !== $sid) {
                $map[$sid] = $file;
            }
        }

        return $map;
    }

    private function preferExactInstance(QueryBuilder $qb, ?string $sourceInstance): void
    {
        $this->restrictInstance($qb, $sourceInstance);
        if (null === $sourceInstance || '' === $sourceInstance) {
            $qb->orderBy('f.id', 'DESC');

            return;
        }

        $qb->addSelect('CASE WHEN f.sourceInstance = :sourceInstance THEN 0 ELSE 1 END AS HIDDEN preferExact')
            ->orderBy('preferExact', 'ASC')
            ->addOrderBy('f.id', 'DESC');
    }

    private function restrictInstance(QueryBuilder $qb, ?string $sourceInstance): void
    {
        if (null === $sourceInstance || '' === $sourceInstance) {
            $qb->andWhere('f.sourceInstance IS NULL');

            return;
        }

        $qb->andWhere('f.sourceInstance = :sourceInstance OR f.sourceInstance IS NULL')
            ->setParameter('sourceInstance', $sourceInstance);
    }

    private function claim(?File $file, int $userId, string $source, ?string $sourceInstance): ?File
    {
        if (!$file instanceof File || null === $sourceInstance || '' === $sourceInstance || $file->getSourceInstance() === $sourceInstance) {
            return $file;
        }
        if (null !== $file->getSourceInstance() || !$this->mayClaimUnscoped($userId, $source, $sourceInstance)) {
            return null;
        }
        $file->setSourceInstance($sourceInstance);

        return $file;
    }

    private function mayClaimUnscoped(int $userId, string $source, string $sourceInstance): bool
    {
        /** @var list<array{instanceId: string}> $rows */
        $rows = $this->getEntityManager()->createQuery(
            'SELECT e.instanceId FROM App\Entity\ExternalIdentity e WHERE e.userId = :user AND e.source = :source'
        )->setParameter('user', $userId)->setParameter('source', $source)->setMaxResults(2)->getResult();
        if (1 !== count($rows)) {
            return false;
        }

        $only = (string) $rows[0]['instanceId'];

        return '' === $only || $only === $sourceInstance;
    }

    /**
     * @return list<File>
     */
    public function findByUserAndGroupKey(int $userId, string $groupKey): array
    {
        return $this->createQueryBuilder('f')
            ->where('f.userId = :userId')
            ->andWhere('f.groupKey = :groupKey')
            ->setParameter('userId', $userId)
            ->setParameter('groupKey', $groupKey)
            ->getQuery()
            ->getResult();
    }

    public function existsForUserAndGroupKey(int $userId, string $groupKey): bool
    {
        $count = (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->where('f.userId = :userId')
            ->andWhere('f.groupKey = :groupKey')
            ->andWhere('f.ephemeral = false')
            ->andWhere('f.groupKey IS NOT NULL')
            ->andWhere("f.groupKey != ''")
            ->setParameter('userId', $userId)
            ->setParameter('groupKey', $groupKey)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * @param array{search?: ?string, file_type?: ?string, date_from?: ?int, date_to?: ?int, source?: ?string, exclude_source?: ?string, vector_state?: ?string, origin_kind?: ?string, incoming?: ?bool, sort?: ?string} $filters
     *
     * @return array<string, int> group name => file count
     */
    public function getGroupCountsByUser(int $userId, array $filters = []): array
    {
        $qb = $this->libraryRows('f', $userId)
            ->select('f.groupKey AS name, COUNT(f.id) AS cnt')
            ->andWhere('f.groupKey IS NOT NULL')
            ->andWhere("f.groupKey != ''")
            ->andWhere("f.groupKey != 'DEFAULT'")
            ->groupBy('f.groupKey')
            ->orderBy('f.groupKey', 'ASC');

        $this->applyListingFilters($qb, 'f', $filters);

        $groups = [];
        foreach ($qb->getQuery()->getResult() as $row) {
            $groups[$row['name']] = (int) $row['cnt'];
        }

        return $groups;
    }

    /**
     * Same predicates as the file list, so a folder count only includes files
     * the current search or filters would actually show.
     *
     * @param array{search?: ?string, file_type?: ?string, date_from?: ?int, date_to?: ?int, source?: ?string, exclude_source?: ?string, vector_state?: ?string, origin_kind?: ?string, incoming?: ?bool, sort?: ?string} $filters
     */
    private function applyListingFilters(QueryBuilder $qb, string $alias, array $filters): void
    {
        $search = $filters['search'] ?? null;
        if (null !== $search && '' !== $search) {
            $qb->andWhere(sprintf('(%1$s.fileName LIKE :search OR %1$s.originalName LIKE :search OR %1$s.fileText LIKE :search)', $alias))
                ->setParameter('search', '%'.$search.'%');
        }

        $fileType = $filters['file_type'] ?? null;
        if (null !== $fileType && '' !== $fileType) {
            $types = array_values(array_filter(array_map('trim', explode(',', $fileType))));
            if (1 === count($types)) {
                $qb->andWhere(sprintf('%s.fileType = :fileType', $alias))
                    ->setParameter('fileType', $types[0]);
            } elseif (count($types) > 1) {
                $qb->andWhere(sprintf('%s.fileType IN (:fileTypes)', $alias))
                    ->setParameter('fileTypes', $types);
            }
        }

        $source = $filters['source'] ?? null;
        if (null !== $source && '' !== $source) {
            $sources = array_filter(array_map('trim', explode(',', $source)));
            if (count($sources) >= 1) {
                $qb->andWhere(sprintf('%s.source IN (:sources)', $alias))
                    ->setParameter('sources', $sources);
            }
        }

        $excluded = array_values(array_filter(array_map('trim', explode(',', (string) ($filters['exclude_source'] ?? '')))));
        if ([] !== $excluded) {
            $qb->andWhere(sprintf('%s.source NOT IN (:excludedSources)', $alias))
                ->setParameter('excludedSources', $excluded);
        }

        $vectorState = $filters['vector_state'] ?? null;
        if (null !== $vectorState && '' !== $vectorState) {
            $states = array_filter(array_map('trim', explode(',', $vectorState)));
            if (count($states) >= 1) {
                $qb->andWhere(sprintf('%s.vectorState IN (:vectorStates)', $alias))
                    ->setParameter('vectorStates', $states);
            }
        }

        $incoming = $filters['incoming'] ?? null;
        if (null !== $incoming) {
            $qb->andWhere(sprintf('%s.incoming = :incoming', $alias))
                ->setParameter('incoming', $incoming);
        }

        $originKind = $filters['origin_kind'] ?? null;
        if (null !== $originKind && '' !== $originKind) {
            $kinds = array_filter(array_map('trim', explode(',', $originKind)));
            if (count($kinds) >= 1) {
                $qb->andWhere(sprintf('%s.originKind IN (:originKinds)', $alias))
                    ->setParameter('originKinds', $kinds);
            }
        }

        $dateFrom = $filters['date_from'] ?? null;
        if (null !== $dateFrom) {
            $qb->andWhere(sprintf('%s.createdAt >= :dateFrom', $alias))
                ->setParameter('dateFrom', $dateFrom);
        }

        $dateTo = $filters['date_to'] ?? null;
        if (null !== $dateTo) {
            $qb->andWhere(sprintf('%s.createdAt <= :dateTo', $alias))
                ->setParameter('dateTo', $dateTo);
        }
    }

    /**
     * Ephemeral files past their deadline. A row with an expiry is removed at
     * that moment; every other ephemeral file uses the cutoff.
     *
     * @return File[]
     */
    public function findExpiredEphemeral(int $cutoffTimestamp, int $limit = 500): array
    {
        return $this->createQueryBuilder('f')
            ->where('f.ephemeral = true')
            ->andWhere('(f.expiresAt IS NOT NULL AND f.expiresAt <= :now) OR (f.expiresAt IS NULL AND f.createdAt < :cutoff)')
            ->setParameter('now', time())
            ->setParameter('cutoff', $cutoffTimestamp)
            ->orderBy('f.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Files stuck in extracting/vectorizing after the /process request died.
     * Ages from last status change so a re-process of an old upload is not
     * treated as already expired.
     *
     * @param list<string> $statuses
     *
     * @return File[]
     */
    public function findStaleProcessing(int $cutoffUnix, array $statuses, int $limit = 200): array
    {
        return $this->createQueryBuilder('f')
            ->where('f.status IN (:statuses)')
            ->andWhere('COALESCE(f.updatedAt, f.createdAt) < :cutoff')
            ->setParameter('statuses', $statuses, \Doctrine\DBAL\ArrayParameterType::STRING)
            ->setParameter('cutoff', $cutoffUnix)
            ->orderBy('f.createdAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function delete(File $file): void
    {
        $this->getEntityManager()->remove($file);
        $this->getEntityManager()->flush();
    }

    public function flush(): void
    {
        $this->getEntityManager()->flush();
    }

    public function updateGroupKey(File $file, string $groupKey): void
    {
        $file->setGroupKey($groupKey);
        $this->getEntityManager()->flush();
    }

    /**
     * Backfill missing groupKey values from vector store data.
     *
     * @param File[]             $files          files to check
     * @param array<int, string> $vectorGroupMap file ID => group key
     */
    public function backfillGroupKeys(array $files, array $vectorGroupMap): void
    {
        $changed = false;
        foreach ($files as $file) {
            $resolvedKey = $vectorGroupMap[$file->getId()] ?? null;
            if ($resolvedKey && null === $file->getGroupKey()) {
                $file->setGroupKey($resolvedKey);
                $changed = true;
            }
        }

        if ($changed) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Owner of each non-ephemeral file inside these knowledge folders, newest first.
     *
     * @param list<array{0: int, 1: string}> $folders (ownerId, groupKey) pairs
     *
     * @return array<int, int> owner id by file id
     */
    public function findOwnerIdsInFolders(array $folders, int $limit): array
    {
        if ([] === $folders) {
            return [];
        }

        $qb = $this->createQueryBuilder('f')
            ->select('f.id, f.userId')
            ->where('f.ephemeral = false')
            ->orderBy('f.updatedAt', 'DESC')
            ->setMaxResults($limit);
        $match = $qb->expr()->orX();
        foreach ($folders as $i => [$ownerId, $groupKey]) {
            $match->add("(f.userId = :owner{$i} AND f.groupKey = :group{$i})");
            $qb->setParameter("owner{$i}", $ownerId)->setParameter("group{$i}", $groupKey);
        }
        $qb->andWhere($match);

        return array_map('intval', array_column($qb->getQuery()->getArrayResult(), 'userId', 'id'));
    }

    /**
     * Non-ephemeral files of one owner for the Smart Search index, with only
     * the first `$textChars` characters of the extracted text, so a full
     * re-index never hydrates whole documents.
     *
     * @return list<array{id: int, originalName: ?string, fileName: string, text: string, updatedAt: int}>
     */
    public function findSearchRowsForUser(int $userId, int $textChars): array
    {
        $rows = $this->createQueryBuilder('f')
            ->select('f.id', 'f.originalName', 'f.fileName', 'SUBSTRING(f.fileText, 1, :chars) AS text', 'f.updatedAt')
            ->where('f.userId = :userId')
            ->andWhere('f.ephemeral = false')
            ->setParameter('userId', $userId)
            ->setParameter('chars', $textChars)
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'originalName' => null === $row['originalName'] ? null : (string) $row['originalName'],
            'fileName' => (string) $row['fileName'],
            'text' => (string) $row['text'],
            'updatedAt' => (int) $row['updatedAt'],
        ], $rows));
    }

    /**
     * Copies of these remote ids. A user id limits the query to that owner.
     * Live rows come before deleted ones, an exact instance before an unscoped row, newest id last.
     *
     * @param list<string> $sourceIds
     *
     * @return list<File>
     */
    public function findCopiesOfRemotes(string $source, array $sourceIds, string $instanceId, ?int $userId = null): array
    {
        if ([] === $sourceIds) {
            return [];
        }
        $qb = $this->createQueryBuilder('f')
            ->where('f.source = :source')
            ->andWhere('f.sourceId IN (:ids)')
            ->andWhere('f.sourceInstance = :instance OR f.sourceInstance IS NULL')
            ->setParameter('source', $source)
            ->setParameter('ids', $sourceIds)
            ->setParameter('instance', $instanceId)
            ->addSelect('CASE WHEN f.sourceDeletedAt IS NULL THEN 0 ELSE 1 END AS HIDDEN liveFirst')
            ->addSelect('CASE WHEN f.sourceInstance = :instance THEN 0 ELSE 1 END AS HIDDEN exactFirst')
            ->orderBy('liveFirst', 'ASC')
            ->addOrderBy('exactFirst', 'ASC')
            ->addOrderBy('f.id', 'DESC');
        if (null !== $userId) {
            $qb->andWhere('f.userId = :userId')->setParameter('userId', $userId);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<File>
     */
    public function findSourceDeletedBefore(int $cutoff): array
    {
        return $this->createQueryBuilder('f')
            ->where('f.sourceDeletedAt IS NOT NULL')
            ->andWhere('f.sourceDeletedAt <= :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->getResult();
    }
}
