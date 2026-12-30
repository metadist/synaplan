<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * What messages that are about to be deleted hold of files: rows in the
 * library of the people who wrote, and stored files that only a message names.
 *
 * A file reaches a message in two ways: it was uploaded for it (`BMESSAGEID`)
 * or attached to it (`BMESSAGE_FILE_ATTACHMENTS`; generated documents have only
 * this one). The attachments go with their message by foreign key.
 */
final readonly class DeletedMessageFiles
{
    /** The length of BFILES.BFILEPATH. What is longer was never stored under that name. */
    private const LONGEST_PATH = 255;

    /** A path as BFILES holds it, also where a row holds the address the file is served at, with or without the host. */
    private const BELOW_THE_UPLOADS = "TRIM(LEADING '/' FROM SUBSTRING_INDEX(BFILEPATH, 'api/v1/files/uploads/', -1))";

    private const TYPES = ['people' => ArrayParameterType::INTEGER, 'messages' => ArrayParameterType::INTEGER];

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Files that belong to the conversation alone (incognito sessions).
     *
     * @param list<int> $people
     * @param list<int> $messageIds
     *
     * @return list<int>
     */
    public function sessionOnly(array $people, array $messageIds): array
    {
        if ([] === $messageIds) {
            return [];
        }

        return array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT f.BID FROM BFILES f WHERE f.BUSERID IN (:people) AND f.BEPHEMERAL = 1 AND (f.BMESSAGEID IN (:messages)'
            .' OR f.BID IN (SELECT a.BFILEID FROM BMESSAGE_FILE_ATTACHMENTS a WHERE a.BMESSAGEID IN (:messages)))',
            ['people' => $people, 'messages' => $messageIds],
            self::TYPES,
        ));
    }

    /**
     * No file points at a message that is gone; each stays with its person.
     *
     * @param list<int> $people
     * @param list<int> $messageIds
     */
    public function detach(array $people, array $messageIds): void
    {
        if ([] === $messageIds) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE BFILES SET BMESSAGEID = NULL WHERE BUSERID IN (:people) AND BMESSAGEID IN (:messages)',
            ['people' => $people, 'messages' => $messageIds],
            self::TYPES,
        );
    }

    /**
     * Paths below the uploads that the messages name themselves (older
     * uploads, media of some channels) and no file in the library of these
     * people has. Before one is deleted, {@see self::namedByNobody()} has to
     * be asked.
     *
     * The web chat names a generated file by the address it is served at.
     * That is no path of a stored file, so it is left out, like a picture that
     * is written into the column itself.
     *
     * @param list<int> $people
     * @param list<int> $messageIds
     * @param list<int> $exceptFiles files that go too, so they keep no path
     *
     * @return list<string>
     */
    public function pathsOutsideTheLibrary(array $people, array $messageIds, array $exceptFiles): array
    {
        if ([] === $messageIds) {
            return [];
        }
        $paths = array_filter($this->connection->fetchFirstColumn(
            "SELECT DISTINCT BFILEPATH FROM BMESSAGES WHERE BID IN (:messages) AND BFILEPATH <> '' AND CHAR_LENGTH(BFILEPATH) <= :longest",
            ['messages' => $messageIds, 'longest' => self::LONGEST_PATH],
            self::TYPES,
        ), static fn (mixed $path): bool => \is_string($path) && 1 !== preg_match('#^(?:[a-z][a-z0-9+.-]*:|/*api/)|\.\.#i', $path));

        return $this->without(
            array_map(static fn (string $path): string => ltrim($path, '/'), array_values($paths)),
            'BFILES WHERE BUSERID IN (:people) AND BID NOT IN (:except)',
            ['people' => $people, 'except' => [0, ...$exceptFiles]],
        );
    }

    /**
     * Which of these paths no file of anybody and no message names any more,
     * in whatever form. Asked after the deletion is committed: what it deleted
     * names nothing then, and what was written meanwhile counts. No index
     * helps here, so the tables are read once for all the paths together.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public function namedByNobody(array $paths): array
    {
        return $this->without($this->without($paths, 'BFILES WHERE TRUE'), "BMESSAGES WHERE BFILEPATH <> ''");
    }

    /**
     * @param list<string>             $paths
     * @param array<string, list<int>> $parameters
     *
     * @return list<string> the paths that none of these rows names
     */
    private function without(array $paths, string $rows, array $parameters = []): array
    {
        if ([] === $paths) {
            return [];
        }
        $named = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT '.self::BELOW_THE_UPLOADS.' FROM '.$rows.' AND '.self::BELOW_THE_UPLOADS.' IN (:paths)',
            ['paths' => $paths] + $parameters,
            ['paths' => ArrayParameterType::STRING] + array_map(static fn (): ArrayParameterType => ArrayParameterType::INTEGER, $parameters),
        );

        return array_values(array_unique(array_diff($paths, $named)));
    }
}
