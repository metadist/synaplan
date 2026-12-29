<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine;

use App\Doctrine\ReadCommitted;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidArgumentException;
use Doctrine\DBAL\TransactionIsolationLevel;
use PHPUnit\Framework\TestCase;

/**
 * The isolation level holds for the work and never longer: the connection
 * is shared by every request of the process.
 */
final class ReadCommittedTest extends TestCase
{
    /** @var list<string> */
    private array $events = [];
    private TransactionIsolationLevel $level = TransactionIsolationLevel::REPEATABLE_READ;
    private bool $serverIsGone = false;

    public function testTheLevelHoldsForTheWorkOnly(): void
    {
        $result = ReadCommitted::during($this->connection(), $this->work(...));

        self::assertSame('done', $result);
        self::assertSame(['READ_COMMITTED', 'work', 'REPEATABLE_READ'], $this->events);
    }

    public function testTheLevelIsPutBackWhenTheWorkFails(): void
    {
        try {
            ReadCommitted::during($this->connection(), $this->failingWork(...));
            self::fail('The failure must reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('no', $e->getMessage());
        }
        self::assertSame(['READ_COMMITTED', 'REPEATABLE_READ'], $this->events);
    }

    public function testWorkInsideOtherWorkLeavesTheLevelToTheOuterOne(): void
    {
        $connection = $this->connection();

        ReadCommitted::during($connection, fn (): string => ReadCommitted::during($connection, $this->work(...)));

        self::assertSame(['READ_COMMITTED', 'work', 'REPEATABLE_READ'], $this->events);
    }

    public function testFinishedWorkCountsWhenTheServerIsGoneAfterwards(): void
    {
        $result = ReadCommitted::during($this->connection(), function (): string {
            $this->serverIsGone = true;

            return $this->work();
        });

        self::assertSame('done', $result);
        self::assertSame(['READ_COMMITTED', 'work', 'close'], $this->events);
    }

    public function testTheNextWorkSetsTheLevelAgainWhenTheServerWasGoneAtTheStart(): void
    {
        $connection = $this->connection();
        $this->serverIsGone = true;
        try {
            ReadCommitted::during($connection, $this->work(...));
            self::fail('Without the level the work must not run.');
        } catch (InvalidArgumentException) {
        }
        self::assertSame(['close'], $this->events);

        $this->serverIsGone = false;
        ReadCommitted::during($connection, $this->work(...));

        self::assertSame(['close', 'READ_COMMITTED', 'work', 'REPEATABLE_READ'], $this->events);
    }

    private function work(): string
    {
        $this->events[] = 'work';

        return 'done';
    }

    private function failingWork(): string
    {
        throw new \RuntimeException('no');
    }

    private function connection(): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getTransactionIsolation')->willReturnCallback(fn (): TransactionIsolationLevel => $this->level);
        $connection->method('setTransactionIsolation')->willReturnCallback(function (TransactionIsolationLevel $level): void {
            // As DBAL does: the level is noted first and sent second.
            $this->level = $level;
            if ($this->serverIsGone) {
                throw new InvalidArgumentException('server has gone away');
            }
            $this->events[] = $level->name;
        });
        $connection->method('close')->willReturnCallback(function (): void {
            $this->events[] = 'close';
        });

        return $connection;
    }
}
