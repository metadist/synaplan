<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Model\ModelIdRange;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261209180000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The BMODELS auto-increment floor: set once on a database below it, never
 * lowered, and in place on the test database CI migrates.
 */
final class Version20261209180000Test extends KernelTestCase
{
    public function testTheMigratedTestDatabaseGivesTheNextRuntimeRowAnIdAboveTheFloor(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);

        $counter = (int) $connection->fetchOne(
            "SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'BMODELS'"
        );

        self::assertGreaterThanOrEqual(ModelIdRange::RUNTIME_FLOOR, $counter);
        self::assertSame([], $this->plannedSql($connection), 'a second run changes nothing');
    }

    public function testTheFloorMatchesTheIdRange(): void
    {
        self::loadMigrationClass();
        $constant = new \ReflectionClassConstant(Version20261209180000::class, 'RUNTIME_FLOOR');

        self::assertSame(ModelIdRange::RUNTIME_FLOOR, $constant->getValue());
    }

    /**
     * @return iterable<string, array{?int, int, list<string>}>
     */
    public static function states(): iterable
    {
        $alter = ['ALTER TABLE BMODELS AUTO_INCREMENT = 1000000'];

        yield 'counter at the next catalog id' => [460, 459, $alter];
        yield 'empty table' => [1, 0, $alter];
        yield 'counter unknown' => [null, 459, $alter];
        yield 'counter at the floor' => [ModelIdRange::RUNTIME_FLOOR, 459, []];
        yield 'counter past the floor' => [ModelIdRange::RUNTIME_FLOOR + 42, ModelIdRange::RUNTIME_FLOOR + 41, []];
        yield 'a runtime row above the floor, counter reported low' => [460, ModelIdRange::RUNTIME_FLOOR + 3, []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('states')]
    public function testTheStatementRunsOnlyBelowTheFloor(?int $counter, int $highest, array $expected): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls($counter, $highest);

        self::assertSame($expected, $this->plannedSql($connection));
    }

    /**
     * @return list<string>
     */
    private function plannedSql(Connection $connection): array
    {
        self::loadMigrationClass();
        $migration = new Version20261209180000($connection, new NullLogger());
        $migration->up(new Schema());

        return array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());
    }

    private static function loadMigrationClass(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261209180000.php';
    }
}
