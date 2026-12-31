<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\File;
use App\Entity\ProjectFile;
use App\Model\FileTypes;
use App\Model\FolderFile;
use App\Model\FolderFileOrigin;
use App\Model\FolderFileState;
use App\Model\ProjectFileViewer;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The files of one knowledge folder, read without their texts. Loading them
 * as entities would hold the text of every file at once, and a folder has
 * no limit. Every query names the accounts the files lie in.
 */
final readonly class FolderFileQuery
{
    /** How many files one part of a list holds. */
    public const PART = 1000;

    /** A reason is a sentence; some failed files still carry the whole text they had before. */
    private const REASON_CHARS = 500;

    /** Reaches the date and the subject of a mail behind a long line of recipients. */
    private const MAIL_HEAD_CHARS = 100_000;

    private const TYPES = [
        'accounts' => ArrayParameterType::INTEGER,
        'project' => ParameterType::INTEGER,
        'viewer' => ParameterType::INTEGER,
        'withoutRow' => ParameterType::INTEGER,
    ];

    public function __construct(private Connection $connection)
    {
    }

    /**
     * One part of the folder, the newest file first.
     *
     * @param int|null $before the last ID of the part before; null for the first part
     *
     * @return list<FolderFile>
     */
    public function part(int $userId, string $groupKey, ?int $before = null, ?ProjectFileViewer $viewer = null): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT BID, BFILENAME, BFILETYPE, BSTATUS, BVECTORSTATE, BFAILURE, BSOURCE, BSOURCEID, BORIGINKIND,
                    BFILESIZE, BCREATEDAT, BUPDATEDAT, BTHUMBPATH IS NOT NULL AS BHASTHUMB
               FROM BFILES
              WHERE BUSERID IN (:accounts) AND BGROUPKEY = :folder AND BID < :before'.self::seenBy($viewer).'
              ORDER BY BID DESC
              LIMIT '.self::PART,
            [...self::params($userId, $groupKey, $viewer), 'before' => $before ?? \PHP_INT_MAX],
            [...self::TYPES, 'before' => ParameterType::INTEGER],
        )->fetchAllAssociative();
        $texts = $this->texts($rows);

        return array_map(static fn (array $row): FolderFile => new FolderFile(
            (int) $row['BID'],
            (string) $row['BFILENAME'],
            (string) $row['BFILETYPE'],
            new FolderFileState((string) $row['BSTATUS'], (string) $row['BVECTORSTATE'], self::text($row['BFAILURE'])),
            new FolderFileOrigin((string) $row['BSOURCE'], self::text($row['BSOURCEID']), self::text($row['BORIGINKIND'])),
            (int) $row['BFILESIZE'],
            (int) $row['BCREATEDAT'],
            (int) $row['BUPDATEDAT'],
            (bool) $row['BHASTHUMB'],
            $texts[(int) $row['BID']] ?? '',
        ), $rows);
    }

    /**
     * @return array<int, string> the name of every file by its ID, the newest first
     */
    public function names(int $userId, string $groupKey, ?ProjectFileViewer $viewer = null): array
    {
        return array_map(strval(...), $this->connection->executeQuery(
            'SELECT BID, BFILENAME FROM BFILES WHERE BUSERID IN (:accounts) AND BGROUPKEY = :folder'.self::seenBy($viewer).' ORDER BY BCREATEDAT DESC, BID DESC',
            self::params($userId, $groupKey, $viewer),
            self::TYPES,
        )->fetchAllKeyValue());
    }

    /**
     * @return list<int> the ID of every file, the oldest first
     */
    public function ids(int $userId, string $groupKey): array
    {
        $statement = $this->connection->prepare('SELECT BID FROM BFILES WHERE BUSERID = :user AND BGROUPKEY = :folder ORDER BY BID');
        $statement->bindValue('user', $userId, ParameterType::INTEGER);
        $statement->bindValue('folder', $groupKey);

        return array_map(intval(...), $statement->executeQuery()->fetchFirstColumn());
    }

    /**
     * What a list shows of the texts: the reason of a failed file, and of a
     * mail its first block (the headers) and its last one when that names
     * the parts left out. The blocks are `MailText`'s, an empty line between
     * them. A query of its own by ID: the database reads the text of every
     * row a query that names the column looks at.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, string>
     */
    private function texts(array $rows): array
    {
        $failed = [];
        $mails = [];
        foreach ($rows as $row) {
            if (File::couldNotBeRead((string) $row['BSTATUS'], (string) $row['BVECTORSTATE'])) {
                $failed[] = (int) $row['BID'];
            } elseif (FileTypes::isMail((string) $row['BFILETYPE'])) {
                $mails[] = (int) $row['BID'];
            }
        }
        if ([] === $failed && [] === $mails) {
            return [];
        }

        return array_map(strval(...), $this->connection->executeQuery(
            'SELECT BID, LEFT(BFILETEXT, :reason) FROM BFILES WHERE BID IN (:failed)
             UNION ALL
             SELECT BID, CONCAT_WS(:gap,
                        LEFT(SUBSTRING_INDEX(BFILETEXT, :gap, 1), :head),
                        IF(SUBSTRING_INDEX(BFILETEXT, :gap, -1) LIKE :leftOut, SUBSTRING_INDEX(BFILETEXT, :gap, -1), NULL))
               FROM BFILES WHERE BID IN (:mails)',
            [
                'reason' => self::REASON_CHARS,
                'failed' => [] === $failed ? [0] : $failed,
                'gap' => "\n\n",
                'head' => self::MAIL_HEAD_CHARS,
                'leftOut' => "Left out:\n%",
                'mails' => [] === $mails ? [0] : $mails,
            ],
            [
                'reason' => ParameterType::INTEGER,
                'failed' => ArrayParameterType::INTEGER,
                'head' => ParameterType::INTEGER,
                'mails' => ArrayParameterType::INTEGER,
            ],
        )->fetchAllKeyValue());
    }

    /** Leaves out what the person may not see; a file without a project row is among it, but for the owner of the project and their own files. */
    private static function seenBy(?ProjectFileViewer $viewer): string
    {
        return null === $viewer ? '' : ' AND COALESCE((SELECT pf.BVISIBILITY = :shown OR pf.BADDEDBY = :viewer FROM BPROJECTFILES pf
                    WHERE pf.BFILEID = BFILES.BID AND pf.BPROJECTID = :project), BUSERID = :withoutRow)';
    }

    /**
     * @return array<string, int|string|list<int>>
     */
    private static function params(int $userId, string $groupKey, ?ProjectFileViewer $viewer): array
    {
        return [
            'accounts' => $viewer->accounts ?? [$userId],
            'folder' => $groupKey,
            ...(null === $viewer ? [] : [
                'project' => $viewer->projectId,
                'shown' => ProjectFile::VISIBILITY_PROJECT,
                'viewer' => $viewer->userId,
                'withoutRow' => $viewer->seesWithoutRow(),
            ]),
        ];
    }

    private static function text(mixed $value): ?string
    {
        return null === $value ? null : (string) $value;
    }
}
