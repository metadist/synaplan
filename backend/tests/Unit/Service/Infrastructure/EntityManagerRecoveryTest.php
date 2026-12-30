<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Infrastructure;

use App\Service\Infrastructure\EntityManagerRecovery;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntityManagerRecoveryTest extends TestCase
{
    /**
     * After a deadlock the database has no transaction any more, while the
     * connection still counts one: it would write into nothing.
     */
    #[DataProvider('states')]
    public function testOnlyWhatIsBrokenIsReplaced(bool $open, bool $inTransaction): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn($inTransaction);
        $connection->expects($inTransaction ? self::once() : self::never())->method('close');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('isOpen')->willReturn($open);
        $em->expects(self::once())->method('clear');
        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->expects($open ? self::never() : self::once())->method('resetManager');

        (new EntityManagerRecovery($em, $doctrine))->betweenRows();
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function states(): iterable
    {
        yield 'the row was written' => [true, false];
        yield 'a write failed' => [false, false];
        yield 'a deadlock' => [false, true];
    }
}
