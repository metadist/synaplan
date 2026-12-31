<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Model\ProjectFileViewer;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;

/**
 * What the ZIP of a project is written from, read in parts: a project has
 * no limit, so nothing here loads all of it, and no list carries a text.
 *
 * Who may see what is decided here for the whole export (G36). Every query
 * names the project and the person: an item, a file or a chat another
 * member keeps private is not found.
 */
final readonly class ProjectExportQuery
{
    private const PART = 500;
    private const MESSAGES_PART = 50;
    /** How many characters of messages are read at once; a longer one is read alone. */
    private const MESSAGES_LENGTH = 1000000;

    /** A file without a project row reached the folder another way; nothing says who may see it, so only the owner sees it, and only one of their own. */
    private const FILES = ' FROM BFILES f LEFT JOIN BPROJECTFILES pf ON pf.BFILEID = f.BID AND pf.BPROJECTID = :project'
        .' WHERE f.BUSERID IN (:accounts) AND f.BGROUPKEY = :folder'
        // Deleted at its place in a cloud: gone everywhere else in Synaplan too.
        .' AND f.BSOURCEDELETEDAT IS NULL'
        .' AND ((pf.BFILEID IS NULL AND f.BUSERID = :withoutRow) OR pf.BVISIBILITY = :shared OR pf.BADDEDBY = :viewer)';

    /** Compared byte by byte: "Offers" and "offers" are two groups. */
    private const FILE_GROUP = "COALESCE(pf.BGROUP, '') COLLATE utf8mb4_bin";

    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * The groups of the files with how much each holds, by name; files
     * without a group are under the empty name.
     *
     * @return list<array{group: string, files: int, bytes: int}>
     */
    public function groups(string $folder, ProjectFileViewer $viewer): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT '.self::FILE_GROUP.' AS grp, COUNT(*) AS files, COALESCE(SUM(f.BFILESIZE), 0) AS bytes'.self::FILES.' GROUP BY grp ORDER BY grp',
            self::fileParams($folder, $viewer),
            ['accounts' => ArrayParameterType::INTEGER],
        )->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'group' => (string) $row['grp'],
            'files' => (int) $row['files'],
            'bytes' => (int) $row['bytes'],
        ], $rows);
    }

    /**
     * Every file, the oldest first, as its columns.
     *
     * @param string|null $group only the files of this group; '' for those without one
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function files(string $folder, ProjectFileViewer $viewer, ?string $group): \Generator
    {
        $last = 0;
        do {
            $rows = $this->connection->executeQuery(
                'SELECT f.BID, f.BFILENAME, f.BFILETYPE, f.BFILEPATH, f.BSOURCE, f.BSOURCEID, f.BSTATUS, f.BVECTORSTATE, f.BCREATEDAT,
                        pf.BGROUP, pf.BSUMMARY, pf.BORIGIN'.self::FILES
                .' AND f.BID > :last'.(null === $group ? '' : ' AND '.self::FILE_GROUP.' = :group')
                .' ORDER BY f.BID LIMIT '.self::PART,
                [...self::fileParams($folder, $viewer), 'last' => $last, ...(null === $group ? [] : ['group' => $group])],
                ['accounts' => ArrayParameterType::INTEGER],
            )->fetchAllAssociative();
            foreach ($rows as $row) {
                $last = (int) $row['BID'];
                yield $row;
            }
        } while (self::PART === \count($rows));
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, true> which of these files the person sees
     */
    public function seenFiles(string $folder, ProjectFileViewer $viewer, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $seen = $this->connection->executeQuery(
            'SELECT f.BID'.self::FILES.' AND f.BID IN (:ids)',
            [...self::fileParams($folder, $viewer), 'ids' => $ids],
            ['accounts' => ArrayParameterType::INTEGER, 'ids' => ArrayParameterType::INTEGER],
        )->fetchFirstColumn();

        return array_fill_keys(array_map(\intval(...), $seen), true);
    }

    /** The text of one file that {@see files()} named. */
    public function fileText(int $fileId): string
    {
        return (string) $this->connection->executeQuery('SELECT BFILETEXT FROM BFILES WHERE BID = ?', [$fileId], [ParameterType::INTEGER])->fetchOne();
    }

    /**
     * Every item in any state, the oldest first, in parts. An item is let
     * go once its part has been read.
     *
     * @return \Generator<int, list<ProjectItem>>
     */
    public function items(int $projectId, int $viewerId): \Generator
    {
        $last = 0;
        do {
            /** @var list<ProjectItem> $items */
            $items = $this->em->createQueryBuilder()
                ->select('i')
                ->from(ProjectItem::class, 'i')
                ->where('i.projectId = :project')
                ->andWhere('(i.visibility = :shared OR i.createdBy = :viewer)')
                ->andWhere('i.id > :last')
                ->setParameter('project', $projectId)
                ->setParameter('shared', ProjectItem::VISIBILITY_PROJECT)
                ->setParameter('viewer', $viewerId)
                ->setParameter('last', $last)
                ->orderBy('i.id', 'ASC')
                ->setMaxResults(self::PART)
                ->getQuery()
                ->getResult();
            if ([] === $items) {
                return;
            }
            $last = (int) $items[\count($items) - 1]->getId();
            yield $items;
            array_walk($items, $this->em->detach(...));
        } while (self::PART === \count($items));
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array{title: string, state: string}> those of these items the person sees
     */
    public function seenItems(int $projectId, int $viewerId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        /** @var list<array{id: int|string, title: string, state: string}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('i.id AS id', 'i.title AS title', 'i.state AS state')
            ->from(ProjectItem::class, 'i')
            ->where('i.projectId = :project')
            ->andWhere('(i.visibility = :shared OR i.createdBy = :viewer)')
            ->andWhere('i.id IN (:ids)')
            ->setParameter('project', $projectId)
            ->setParameter('shared', ProjectItem::VISIBILITY_PROJECT)
            ->setParameter('viewer', $viewerId)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => ['title' => $row['title'], 'state' => $row['state']], array_column($rows, null, 'id'));
    }

    /**
     * The person's own chats of the project and the ones shared with it,
     * the oldest first.
     *
     * @return list<array{id: int, title: string|null}>
     */
    public function chats(int $projectId, int $viewerId): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT BID, BTITLE FROM BCHATS WHERE BPROJECTID = :project AND (BUSERID = :viewer OR BPROJECTSHARED = 1) ORDER BY BID',
            ['project' => $projectId, 'viewer' => $viewerId],
        )->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['BID'],
            'title' => null === $row['BTITLE'] ? null : (string) $row['BTITLE'],
        ], $rows);
    }

    /**
     * The messages of one chat that {@see chats()} named, the oldest first.
     * The messages are read by a few at a time and let go after that.
     *
     * @return \Generator<int, Message>
     */
    public function messages(int $chatId): \Generator
    {
        $at = \PHP_INT_MIN;
        $last = 0;
        do {
            /** @var list<array{id: int|string, at: int|string, length: int|string}> $places */
            $places = $this->em->createQueryBuilder()
                ->select('m.id AS id', 'm.unixTimestamp AS at', 'LENGTH(m.text) + LENGTH(m.fileText) AS length')
                ->from(Message::class, 'm')
                ->where('m.chatId = :chat')
                ->andWhere('(m.unixTimestamp > :at OR (m.unixTimestamp = :at AND m.id > :last))')
                ->setParameter('chat', $chatId)
                ->setParameter('at', $at, ParameterType::INTEGER)
                ->setParameter('last', $last)
                ->orderBy('m.unixTimestamp', 'ASC')
                ->addOrderBy('m.id', 'ASC')
                ->setMaxResults(self::MESSAGES_PART)
                ->getQuery()
                ->getArrayResult();
            if ([] === $places) {
                return;
            }
            foreach (self::byLength($places) as $ids) {
                yield from $this->messagesOf($ids);
                // A message and its metadata hold each other, so letting go of them frees nothing by itself.
                gc_collect_cycles();
            }
            $end = $places[\count($places) - 1];
            $at = (int) $end['at'];
            $last = (int) $end['id'];
        } while (self::MESSAGES_PART === \count($places));
    }

    /**
     * @param list<array{id: int|string, at: int|string, length: int|string}> $places
     *
     * @return \Generator<int, non-empty-list<int>>
     */
    private static function byLength(array $places): \Generator
    {
        $ids = [];
        $length = 0;
        foreach ($places as $place) {
            if ([] !== $ids && $length + (int) $place['length'] > self::MESSAGES_LENGTH) {
                yield $ids;
                $ids = [];
                $length = 0;
            }
            $ids[] = (int) $place['id'];
            $length += (int) $place['length'];
        }
        if ([] !== $ids) {
            yield $ids;
        }
    }

    /**
     * @param non-empty-list<int> $ids
     *
     * @return \Generator<int, Message>
     */
    private function messagesOf(array $ids): \Generator
    {
        /** @var list<Message> $messages */
        $messages = $this->em->createQueryBuilder()
            ->select('m')
            ->from(Message::class, 'm')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('m.unixTimestamp', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();
        // Not joined: that would read what a message says once for each line of its metadata.
        /** @var list<MessageMeta> $lines */
        $lines = $this->em->createQueryBuilder()
            ->select('meta')
            ->from(MessageMeta::class, 'meta')
            ->where('meta.message IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('meta.id', 'ASC')
            ->getQuery()
            ->getResult();
        $metadata = [];
        foreach ($lines as $meta) {
            $metadata[(int) $meta->getMessage()?->getId()][] = $meta;
        }
        foreach ($messages as $message) {
            $own = $message->getMetadata();
            if ($own instanceof PersistentCollection && !$own->isInitialized()) {
                array_map($own->hydrateAdd(...), $metadata[(int) $message->getId()] ?? []);
                $own->setInitialized(true);
            }
            yield $message;
        }
        foreach ([...$lines, ...$messages] as $entity) {
            $this->em->detach($entity);
        }
    }

    /**
     * @return array<string, int|string|list<int>>
     */
    private static function fileParams(string $folder, ProjectFileViewer $viewer): array
    {
        return [
            'project' => $viewer->projectId,
            'accounts' => $viewer->accounts,
            'folder' => $folder,
            'viewer' => $viewer->userId,
            'withoutRow' => $viewer->seesWithoutRow(),
            'shared' => ProjectFile::VISIBILITY_PROJECT,
        ];
    }
}
