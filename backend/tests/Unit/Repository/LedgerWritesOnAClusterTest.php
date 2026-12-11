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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * On a database cluster two nodes can take the same write at once. The one
 * that loses is not always told "duplicate key": it can be told "deadlock".
 * For the ledger both mean the same: this call did not write, and nothing
 * is credited, closed, or charged twice. Inside a transaction a deadlock has
 * rolled the transaction back, so there the caller is told.
 */
final class LedgerWritesOnAClusterTest extends TestCase
{
    public function testAMonthClosedByAnotherNodeIsALostWriteNotAnError(): void
    {
        $periods = new CreditPeriodRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, CreditPeriod::class));

        self::assertFalse($periods->close(7, 1_796_083_200, 1_798_761_599, '7.500000', '4.500000'));
        self::assertFalse($periods->addClosed(7, 1_796_083_200, 1_798_761_599, '3.00', '7.500000', '4.500000', 1_799_000_000));
        self::assertFalse($periods->open(7, 1_796_083_200, 1_798_761_599, '3.00', 1_799_000_000));
    }

    public function testAMonthThatAlreadyHasItsRowIsALostWrite(): void
    {
        $periods = new CreditPeriodRepository($this->registryWhoseWriteFailsWith(UniqueConstraintViolationException::class, CreditPeriod::class));

        self::assertFalse($periods->open(7, 1_796_083_200, 1_798_761_599, '3.00', 1_799_000_000));
        self::assertFalse($periods->addClosed(7, 1_796_083_200, 1_798_761_599, '3.00', '7.500000', '4.500000', 1_799_000_000));
    }

    public function testABudgetThatCouldNotBeKeptOnAnotherNodeDoesNotStopTheRead(): void
    {
        $periods = new CreditPeriodRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, CreditPeriod::class));

        $periods->follow(7, 1_796_083_200, '50.00');

        $this->addToAssertionCount(1);
    }

    /**
     * @param \Closure(CreditPeriodRepository): mixed $write
     */
    #[DataProvider('monthWrites')]
    public function testInsideATransactionALostWriteIsPassedOn(\Closure $write): void
    {
        $periods = new CreditPeriodRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, CreditPeriod::class, inTransaction: true));

        $this->expectException(DeadlockException::class);

        $write($periods);
    }

    /**
     * @return iterable<string, array{\Closure(CreditPeriodRepository): mixed}>
     */
    public static function monthWrites(): iterable
    {
        yield 'opening a month' => [static fn (CreditPeriodRepository $periods): bool => $periods->open(7, 1_796_083_200, 1_798_761_599, '3.00', 1_799_000_000)];
        yield 'keeping its budget' => [static function (CreditPeriodRepository $periods): void {
            $periods->follow(7, 1_796_083_200, '50.00');
        }];
        yield 'closing it' => [static fn (CreditPeriodRepository $periods): bool => $periods->close(7, 1_796_083_200, 1_798_761_599, '7.500000', '4.500000')];
        yield 'closing a month without a row' => [static fn (CreditPeriodRepository $periods): bool => $periods->addClosed(7, 1_796_083_200, 1_798_761_599, '3.00', '7.500000', '4.500000', 1_799_000_000)];
    }

    public function testAReloadThatLosesTheOpenSlotOnAnotherNodeIsNotStarted(): void
    {
        $reloads = new BillingReloadRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, BillingReload::class));

        self::assertNull($reloads->open(7, '10.00', ReloadTrigger::Auto, 1_799_000_000));
    }

    public function testAReloadWhoseSlotIsTakenIsNotStartedInsideATransactionEither(): void
    {
        $reloads = new BillingReloadRepository($this->registryWhoseWriteFailsWith(UniqueConstraintViolationException::class, BillingReload::class, inTransaction: true));

        self::assertNull($reloads->open(7, '10.00', ReloadTrigger::Auto, 1_799_000_000), 'a duplicate key does not roll the transaction back');
    }

    public function testInsideATransactionAReloadThatLostItsWriteIsPassedOn(): void
    {
        $reloads = new BillingReloadRepository($this->registryWhoseWriteFailsWith(DeadlockException::class, BillingReload::class, inTransaction: true));

        $this->expectException(DeadlockException::class);

        $reloads->open(7, '10.00', ReloadTrigger::Auto, 1_799_000_000);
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
