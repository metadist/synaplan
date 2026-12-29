<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261228140000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * BMESSAGES is the largest table, and every node of an installation writes
 * to it while the first one migrates. The migration runs here on a copy of
 * the table without the new column. Changing a table ends a transaction, so
 * the test cleans up after itself instead of being rolled back.
 */
#[SkipDatabaseRollback]
final class Version20261228140000Test extends KernelTestCase
{
    private const COPY = 'ZZ_MESSAGES_BEFORE_AUTHOR';

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DROP TABLE IF EXISTS '.self::COPY);
        $this->connection->executeStatement('CREATE TABLE '.self::COPY.' LIKE BMESSAGES');
        $this->connection->executeStatement('ALTER TABLE '.self::COPY.' DROP INDEX IF EXISTS idx_message_author');
        $this->connection->executeStatement('ALTER TABLE '.self::COPY.' DROP COLUMN IF EXISTS BAUTHORID');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS '.self::COPY);

        parent::tearDown();
    }

    public function testNeitherStatementCopiesTheTableOrStopsWriters(): void
    {
        [$column, $index] = $this->statements('up');

        // The database refuses a statement it cannot run the way it is told.
        $this->connection->executeStatement($column.', ALGORITHM=INSTANT');
        $this->connection->executeStatement($index.' ALGORITHM=INPLACE LOCK=NONE');

        self::assertSame(['BAUTHORID'], $this->indexedColumns());
    }

    public function testAStoredMessageKeepsItsContentAndHasNoAuthor(): void
    {
        $this->insertAsCodeFromBeforeTheColumn();
        $before = $this->connection->fetchAssociative('SELECT * FROM '.self::COPY);

        $this->migrate('up');

        self::assertIsArray($before);
        self::assertSame([...$before, 'BAUTHORID' => null], $this->connection->fetchAssociative('SELECT * FROM '.self::COPY));
    }

    public function testItRunsAgainAfterAnInterruptedStartAndTakesItselfBack(): void
    {
        $this->migrate('up');
        $this->migrate('up');
        self::assertSame(['BAUTHORID'], $this->indexedColumns());

        $this->migrate('down');
        $this->migrate('down');
        self::assertSame([], $this->indexedColumns());
        self::assertNotContains('BAUTHORID', $this->connection->fetchFirstColumn('SHOW COLUMNS FROM '.self::COPY));
    }

    public function testARunThatStoppedHalfwayIsFinished(): void
    {
        [$column] = $this->statements('up');
        $this->connection->executeStatement($column);
        self::assertSame([], $this->indexedColumns(), 'the column is there, its index is not');

        $this->migrate('up');
        self::assertSame(['BAUTHORID'], $this->indexedColumns());

        [$index] = $this->statements('down');
        $this->connection->executeStatement($index);
        self::assertContains('BAUTHORID', $this->connection->fetchFirstColumn('SHOW COLUMNS FROM '.self::COPY), 'the index is gone, the column is not');

        $this->migrate('down');
        self::assertNotContains('BAUTHORID', $this->connection->fetchFirstColumn('SHOW COLUMNS FROM '.self::COPY));
    }

    public function testCodeFromBeforeTheColumnStillStoresAMessage(): void
    {
        $this->migrate('up');

        // During a rollout a server with the old code writes beside one with the new.
        $this->insertAsCodeFromBeforeTheColumn();

        self::assertSame([['BUSERID' => 7, 'BAUTHORID' => null]], $this->connection->fetchAllAssociative('SELECT BUSERID, BAUTHORID FROM '.self::COPY));
    }

    private function insertAsCodeFromBeforeTheColumn(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO '.self::COPY.' (BUSERID, BTRACKID, BPROVIDX, BUNIXTIMES, BDATETIME, BFILE, BFILEPATH, BFILETYPE, BTEXT, BDIRECT, BSTATUS, BFILETEXT)
             VALUES (7, 1, \'WEB\', 1, \'20261228140000\', 0, \'\', \'\', \'Who measures the niche?\', \'IN\', \'complete\', \'\')',
        );
    }

    /**
     * @return list<string>
     */
    private function indexedColumns(): array
    {
        return array_column($this->connection->fetchAllAssociative('SHOW INDEX FROM '.self::COPY." WHERE Key_name = 'idx_message_author'"), 'Column_name');
    }

    private function migrate(string $direction): void
    {
        foreach ($this->statements($direction) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /**
     * @return list<string> the statements of the migration, on the copy
     */
    private function statements(string $direction): array
    {
        require_once \dirname(__DIR__, 2).'/migrations/Version20261228140000.php';
        $migration = new Version20261228140000($this->connection, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        return array_map(
            static fn ($query): string => str_replace('BMESSAGES', self::COPY, $query->getStatement()),
            array_values($migration->getSql()),
        );
    }
}
