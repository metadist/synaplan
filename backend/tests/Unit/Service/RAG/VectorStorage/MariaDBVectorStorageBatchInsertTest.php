<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\RAG\VectorStorage;

use App\Repository\RagDocumentRepository;
use App\Service\RAG\VectorStorage\DTO\VectorChunk;
use App\Service\RAG\VectorStorage\MariaDBVectorStorage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Statement;
use PHPUnit\Framework\TestCase;

final class MariaDBVectorStorageBatchInsertTest extends TestCase
{
    public function testStoresAChunkBatchWithOneMultiRowInsert(): void
    {
        $bound = [];
        $statement = $this->createMock(Statement::class);
        $statement->expects(self::exactly(18))
            ->method('bindValue')
            ->willReturnCallback(static function (string $name, mixed $value) use (&$bound): void {
                $bound[$name] = $value;
            });
        $statement->expects(self::once())->method('executeStatement')->willReturn(2);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())
            ->method('prepare')
            ->with(self::callback(static fn (string $sql): bool => 2 === substr_count($sql, 'VEC_FromText')))
            ->willReturn($statement);
        $connection->expects(self::once())->method('commit');

        $storage = new MariaDBVectorStorage($this->createMock(RagDocumentRepository::class), $connection);

        self::assertSame(2, $storage->storeChunkBatch([
            new VectorChunk(7, 21, 'DEFAULT', 0, 0, 1, 4, 'first', [0.1, 0.2], 100),
            new VectorChunk(7, 21, 'DEFAULT', 0, 1, 5, 8, 'second', [0.3, 0.4], 101),
        ]));
        self::assertSame('[0.1,0.2]', $bound['vector_0']);
        self::assertSame('[0.3,0.4]', $bound['vector_1']);
        self::assertSame('second', $bound['text_1']);
        self::assertSame(101, $bound['created_1']);
    }
}
