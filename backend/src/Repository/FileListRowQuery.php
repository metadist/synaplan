<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\File;
use App\Model\FileTextHead;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * What a list of files needs besides the rows of
 * {@see FileRepository::findByUserPaginated()}. Those come without their
 * texts, as a page of large files would not fit into the memory of a
 * request, and Doctrine stores no change to such a row. So how a text begins
 * is read here, and what the list corrects is written here.
 */
final readonly class FileListRowQuery
{
    private const CHARS = 200;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, FileTextHead> by file ID
     */
    public function heads(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $rows = $this->connection->executeQuery(
            'SELECT BID, LEFT(BFILETEXT, '.self::CHARS.') AS BHEAD, LENGTH(BFILETEXT) AS BBYTES FROM BFILES WHERE BID IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        )->fetchAllAssociative();

        $heads = [];
        foreach ($rows as $row) {
            $heads[(int) $row['BID']] = new FileTextHead((string) $row['BHEAD'], (int) $row['BBYTES']);
        }

        return $heads;
    }

    /** Unless the file has moved on since it was read. */
    public function storeVectorState(File $file): void
    {
        $statement = $this->connection->prepare('UPDATE BFILES SET BVECTORSTATE = :state, BFAILURE = :failure, BCHUNKCOUNT = :chunks WHERE BID = :id AND BSTATUS = :status');
        $statement->bindValue('state', $file->getVectorState());
        $statement->bindValue('failure', $file->getFailure());
        $statement->bindValue('chunks', $file->getChunkCount(), ParameterType::INTEGER);
        $statement->bindValue('id', $file->getId(), ParameterType::INTEGER);
        $statement->bindValue('status', $file->getStatus());
        $statement->executeStatement();
    }

    /** Whether the file is in no folder now, whatever the list read a moment ago. */
    public function isInNoFolder(int $fileId): bool
    {
        $statement = $this->connection->prepare('SELECT 1 FROM BFILES WHERE BID = :id AND BGROUPKEY IS NULL');
        $statement->bindValue('id', $fileId, ParameterType::INTEGER);

        return false !== $statement->executeQuery()->fetchOne();
    }

    /** The folder of a file from before folders had a column. */
    public function storeMissingGroupKey(int $fileId, string $groupKey): void
    {
        $statement = $this->connection->prepare('UPDATE BFILES SET BGROUPKEY = :folder WHERE BID = :id AND BGROUPKEY IS NULL');
        $statement->bindValue('folder', $groupKey);
        $statement->bindValue('id', $fileId, ParameterType::INTEGER);
        $statement->executeStatement();
    }
}
