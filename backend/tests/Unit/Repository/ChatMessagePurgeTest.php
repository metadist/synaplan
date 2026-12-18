<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Repository\ChatMessagePurge;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A batch that deadlocks (on a cluster: a write from another node) runs
 * again, unless a caller's transaction was rolled back with it.
 */
final class ChatMessagePurgeTest extends TestCase
{
    public function testADeadlockedBatchRunsAgain(): void
    {
        $connection = $this->connection(inCallersTransaction: false);
        $runs = 0;
        $connection->expects(self::exactly(2))->method('transactional')->willReturnCallback(
            function () use (&$runs): int {
                if (1 === ++$runs) {
                    throw $this->createStub(DeadlockException::class);
                }

                return 3;
            },
        );

        self::assertSame(3, $this->purge($connection)->deleteByChatIds([7]));
    }

    public function testItGivesUpAfterThreeDeadlocks(): void
    {
        $connection = $this->connection(inCallersTransaction: false);
        $connection->expects(self::exactly(3))->method('transactional')
            ->willThrowException($this->createStub(DeadlockException::class));

        $this->expectException(DeadlockException::class);
        $this->purge($connection)->deleteByChatIds([7]);
    }

    public function testADeadlockInsideTheCallersTransactionIsNotRetried(): void
    {
        $connection = $this->connection(inCallersTransaction: true);
        $connection->expects(self::once())->method('transactional')
            ->willThrowException($this->createStub(DeadlockException::class));

        $this->expectException(DeadlockException::class);
        $this->purge($connection)->deleteByChatIds([7]);
    }

    private function connection(bool $inCallersTransaction): Connection&MockObject
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn($inCallersTransaction);

        return $connection;
    }

    private function purge(Connection $connection): ChatMessagePurge
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        return new ChatMessagePurge($em);
    }
}
