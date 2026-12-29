<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261229140000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The organizer and the refused version of a project date, on a copy of the
 * table without the two columns. Changing a table ends a transaction, so
 * the test cleans up after itself instead of being rolled back.
 */
#[SkipDatabaseRollback]
final class Version20261229140000Test extends KernelTestCase
{
    private const COPY = 'ZZ_ITEMS_BEFORE_ORGANIZER';
    private const COLUMNS = ['BSOURCEORGANIZER', 'BSOURCEREFUSED'];

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DROP TABLE IF EXISTS '.self::COPY);
        $this->connection->executeStatement('CREATE TABLE '.self::COPY.' LIKE BPROJECTITEMS');
        foreach (self::COLUMNS as $column) {
            $this->connection->executeStatement('ALTER TABLE '.self::COPY.' DROP COLUMN IF EXISTS '.$column);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS '.self::COPY);

        parent::tearDown();
    }

    public function testNoStatementCopiesTheTable(): void
    {
        // The database refuses a statement it cannot run the way it is told.
        foreach ($this->statements('up') as $sql) {
            $this->connection->executeStatement($sql.', ALGORITHM=INSTANT');
        }

        self::assertSame(self::COLUMNS, $this->columns());
    }

    public function testADateKeepsWhatItHasAndBothColumnsAreEmpty(): void
    {
        $this->insertAsCodeFromBeforeTheColumns();
        $before = $this->connection->fetchAssociative('SELECT * FROM '.self::COPY);

        $this->migrate('up');

        self::assertIsArray($before);
        self::assertSame([...$before, 'BSOURCEORGANIZER' => null, 'BSOURCEREFUSED' => null], $this->connection->fetchAssociative('SELECT * FROM '.self::COPY));
    }

    public function testItRunsAgainAfterAnInterruptedStartAndTakesItselfBack(): void
    {
        $this->connection->executeStatement($this->statements('up')[0]);
        $this->migrate('up');
        $this->migrate('up');
        self::assertSame(self::COLUMNS, $this->columns());

        $this->migrate('down');
        $this->migrate('down');
        self::assertSame([], $this->columns());
    }

    public function testCodeFromBeforeTheColumnsStillStoresADate(): void
    {
        $this->migrate('up');

        // During a rollout a server with the old code writes beside one with the new.
        $this->insertAsCodeFromBeforeTheColumns();

        self::assertSame([['BTITLE' => 'Menu tasting', 'BSOURCEORGANIZER' => null, 'BSOURCEREFUSED' => null]], $this->connection->fetchAllAssociative('SELECT BTITLE, BSOURCEORGANIZER, BSOURCEREFUSED FROM '.self::COPY));
    }

    private function insertAsCodeFromBeforeTheColumns(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO '.self::COPY.' (BUUID, BPROJECTID, BKIND, BSTATE, BTITLE, BSOURCEKIND, BSOURCEUID, BSOURCEVERSION, BCREATEDBY, BCREATED, BUPDATED)
             VALUES (UUID(), 7, \'date\', \'open\', \'Menu tasting\', \'file\', REPEAT(\'a\', 64), \'000000002-20261220T000000\', 7, NOW(), NOW())',
        );
    }

    /** @return list<string> */
    private function columns(): array
    {
        return array_values(array_intersect(self::COLUMNS, $this->connection->fetchFirstColumn('SHOW COLUMNS FROM '.self::COPY)));
    }

    private function migrate(string $direction): void
    {
        foreach ($this->statements($direction) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /** @return list<string> the statements of the migration, on the copy */
    private function statements(string $direction): array
    {
        require_once \dirname(__DIR__, 2).'/migrations/Version20261229140000.php';
        $migration = new Version20261229140000($this->connection, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        return array_map(
            static fn ($query): string => str_replace('BPROJECTITEMS', self::COPY, $query->getStatement()),
            array_values($migration->getSql()),
        );
    }
}
