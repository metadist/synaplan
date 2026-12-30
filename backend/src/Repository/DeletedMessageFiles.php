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
     * Paths the messages name themselves (generated media, older uploads) and
     * no file in the library of these people has. Every file of theirs is
     * asked, not only those of the messages: a stored file somebody still sees
     * in their library must not go.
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
        $paths = $this->connection->fetchFirstColumn(
            "SELECT DISTINCT BFILEPATH FROM BMESSAGES WHERE BID IN (:messages) AND BFILEPATH <> ''",
            ['messages' => $messageIds],
            self::TYPES,
        );
        if ([] === $paths) {
            return [];
        }
        $kept = $this->connection->fetchFirstColumn(
            'SELECT BFILEPATH FROM BFILES WHERE BUSERID IN (:people) AND BFILEPATH IN (:paths) AND BID NOT IN (:except)',
            ['people' => $people, 'paths' => $paths, 'except' => [0, ...$exceptFiles]],
            self::TYPES + ['paths' => ArrayParameterType::STRING, 'except' => ArrayParameterType::INTEGER],
        );

        return array_values(array_diff(array_map(strval(...), $paths), $kept));
    }
}
