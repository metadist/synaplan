<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Entity\BillingReload;
use App\Entity\CreditPeriod;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Repository\CreditPeriodRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Statement;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * On a database cluster two nodes can take the same write at once. The one
 * that loses is not always told "duplicate key": it can be told "deadlock".
 * For the ledger both mean the same: this call did not write, and nothing
 * is credited, closed, or charged twice.
 */
final class LedgerWritesOnAClusterTest extends TestCase
{
    public function testAMonthClosedByAnotherNodeIsALostWriteNotAnError(): void
    {
        $periods = new CreditPeriodRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, CreditPeriod::class));

        self::assertFalse($periods->close(7, 1_796_083_200, 1_798_761_599, '3.00', '7.500000', '4.500000', 1_799_000_000));
    }

    public function testAMonthThatAlreadyHasItsRowIsALostWrite(): void
    {
        $periods = new CreditPeriodRepository($this->registryWhoseWriteFailsWith(UniqueConstraintViolationException::class, CreditPeriod::class));

        self::assertFalse($periods->close(7, 1_796_083_200, 1_798_761_599, '3.00', '7.500000', '4.500000', 1_799_000_000));
    }

    public function testInsideATransactionALostWriteIsPassedOn(): void
    {
        $periods = new CreditPeriodRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, CreditPeriod::class, inTransaction: true));

        $this->expectException(DeadlockException::class);

        $periods->close(7, 1_796_083_200, 1_798_761_599, '3.00', '7.500000', '4.500000', 1_799_000_000);
    }

    public function testAReloadThatLosesTheOpenSlotOnAnotherNodeIsNotStarted(): void
    {
        $reloads = new BillingReloadRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, BillingReload::class));

        self::assertNull($reloads->open(7, '10.00', ReloadTrigger::Auto, 1_799_000_000));
    }

    public function testAPaymentThatCannotBeWrittenIsAnErrorSoThatItIsTriedAgain(): void
    {
        $reloads = new BillingReloadRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, BillingReload::class));

        $this->expectException(DeadlockException::class);

        $reloads->markPaid(1, 'in_test_cluster', 1_799_000_000);
    }

    /**
     * A registry whose connection refuses every write with the given error.
     *
     * @param class-string<\Throwable> $error
     * @param class-string             $entity
     */
    private function registryWhoseWriteFailsWith(string $error, string $entity, bool $inTransaction = false): ManagerRegistry
    {
        $statement = $this->createStub(Statement::class);
        $statement->method('executeStatement')->willThrowException($this->createStub($error));

        $connection = $this->createStub(Connection::class);
        $connection->method('prepare')->willReturn($statement);
        $connection->method('isTransactionActive')->willReturn($inTransaction);

        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata($entity));
        $manager->method('getConnection')->willReturn($connection);

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return $registry;
    }
}
