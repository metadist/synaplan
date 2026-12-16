<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261216120000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the switch-on migration against the test database, inside a
 * rolled-back transaction.
 */
final class Version20261216120000Test extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testItTurnsBothSwitchesOnWhenTheyAreStoredOff(): void
    {
        $this->store('PROJECTS', 'ENABLED', '0');
        $this->store('FILES', 'MAIL_ENABLED', '0');

        $this->migrate('up');

        self::assertSame(['1'], $this->values('PROJECTS', 'ENABLED'));
        self::assertSame(['1'], $this->values('FILES', 'MAIL_ENABLED'));
    }

    public function testItAddsTheRowsWhereTheyAreMissing(): void
    {
        $this->remove('PROJECTS', 'ENABLED');
        $this->remove('FILES', 'MAIL_ENABLED');

        $this->migrate('up');

        self::assertSame(['1'], $this->values('PROJECTS', 'ENABLED'));
        self::assertSame(['1'], $this->values('FILES', 'MAIL_ENABLED'));
    }

    public function testRunningItTwiceChangesNothing(): void
    {
        $this->remove('PROJECTS', 'ENABLED');
        $this->store('FILES', 'MAIL_ENABLED', '0');

        $this->migrate('up');
        $this->migrate('up');

        self::assertSame(['1'], $this->values('PROJECTS', 'ENABLED'));
        self::assertSame(['1'], $this->values('FILES', 'MAIL_ENABLED'));
    }

    public function testDownTurnsBothOffAgain(): void
    {
        $this->migrate('up');
        $this->migrate('down');

        self::assertSame(['0'], $this->values('PROJECTS', 'ENABLED'));
        self::assertSame(['0'], $this->values('FILES', 'MAIL_ENABLED'));
    }

    public function testItKeepsProjectsForAdministratorsOnlyWhereThatWasChosen(): void
    {
        $this->store('PROJECTS', 'ENABLED', ' Admins ');

        $this->migrate('up');
        self::assertSame([' Admins '], $this->values('PROJECTS', 'ENABLED'));

        $this->migrate('down');
        self::assertSame([' Admins '], $this->values('PROJECTS', 'ENABLED'));
    }

    public function testItTurnsMailsOnWhateverTheRowSaid(): void
    {
        $this->store('FILES', 'MAIL_ENABLED', 'admins');

        $this->migrate('up');

        self::assertSame(['1'], $this->values('FILES', 'MAIL_ENABLED'));
    }

    public function testItLeavesAPersonsOwnRowAlone(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (1, 'FILES', 'MAIL_ENABLED', '0')",
        );

        $this->migrate('up');

        self::assertSame('0', $this->connection->fetchOne(
            "SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 1 AND BGROUP = 'FILES' AND BSETTING = 'MAIL_ENABLED'",
        ));
    }

    private function store(string $group, string $setting, string $value): void
    {
        $this->remove($group, $setting);
        $this->connection->executeStatement(
            'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, :grp, :setting, :val)',
            ['grp' => $group, 'setting' => $setting, 'val' => $value],
        );
    }

    private function remove(string $group, string $setting): void
    {
        $this->connection->executeStatement(
            'DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = :grp AND BSETTING = :setting',
            ['grp' => $group, 'setting' => $setting],
        );
    }

    /** @return list<string> */
    private function values(string $group, string $setting): array
    {
        /** @var list<string> $values */
        $values = $this->connection->fetchFirstColumn(
            'SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = :grp AND BSETTING = :setting',
            ['grp' => $group, 'setting' => $setting],
        );

        return $values;
    }

    private function migrate(string $direction): void
    {
        $migration = $this->loadMigration();
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function loadMigration(): AbstractMigration
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261216120000.php';

        return new Version20261216120000($this->connection, new NullLogger());
    }
}
