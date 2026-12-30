<?php

declare(strict_types=1);

namespace App\Repository;

use App\Model\FileIndexingRow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * What a running index looks up after every window. Loading the entity would
 * load the whole text of the file each time.
 */
final readonly class FileIndexingQuery
{
    public function __construct(private Connection $connection)
    {
    }

    public function find(int $fileId): ?FileIndexingRow
    {
        $statement = $this->connection->prepare('SELECT BUSERID, BFILEPATH, BSTATUS, BGROUPKEY FROM BFILES WHERE BID = :id');
        $statement->bindValue('id', $fileId, ParameterType::INTEGER);
        $row = $statement->executeQuery()->fetchAssociative();

        return false === $row ? null : new FileIndexingRow((int) $row['BUSERID'], (string) $row['BFILEPATH'], (string) $row['BSTATUS'], $row['BGROUPKEY']);
    }

    /** Says that the file is still being worked on. */
    public function touch(int $fileId): void
    {
        $statement = $this->connection->prepare("UPDATE BFILES SET BUPDATEDAT = :now WHERE BID = :id AND BSTATUS = 'vectorizing'");
        $statement->bindValue('now', time(), ParameterType::INTEGER);
        $statement->bindValue('id', $fileId, ParameterType::INTEGER);
        $statement->executeStatement();
    }
}
