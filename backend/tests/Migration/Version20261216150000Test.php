<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Repository\ConfigRepository;
use App\Service\Chat\Loop\ChatLoopAudience;
use App\Service\Chat\Loop\ChatLoopConfig;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261216150000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the migration that turns the chat loop on against the test database,
 * inside a rolled-back transaction.
 */
final class Version20261216150000Test extends KernelTestCase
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

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function storedBefore(): iterable
    {
        yield 'seeded off' => ['0'];
        yield 'the admins stage' => ['admins'];
        yield 'the admins stage, typed loosely' => [' Admins '];
        yield 'already on' => ['1'];
        yield 'no row' => [null];
    }

    #[DataProvider('storedBefore')]
    public function testTheLoopIsOnWhateverTheRowHeld(?string $before): void
    {
        $this->store($before);

        $this->migrate('up');

        self::assertSame(['1'], $this->values());
    }

    #[DataProvider('storedBefore')]
    public function testRunningItTwiceLeavesOneRow(?string $before): void
    {
        $this->store($before);

        $this->migrate('up');
        $this->migrate('up');

        self::assertSame(['1'], $this->values());
    }

    public function testDownTurnsItOffAgain(): void
    {
        $this->migrate('up');
        $this->migrate('down');

        self::assertSame(['0'], $this->values());
    }

    public function testItLeavesAPersonsOwnRowAlone(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (1, 'LOOP', 'ENABLED', '0')",
        );

        $this->migrate('up');

        self::assertSame('0', $this->connection->fetchOne(
            "SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 1 AND BGROUP = 'LOOP' AND BSETTING = 'ENABLED'",
        ));
    }

    public function testEveryoneIsOnTheLoopAndTheEnvironmentStillWins(): void
    {
        $this->store('0');
        $this->migrate('up');
        $config = self::getContainer()->get(ConfigRepository::class);

        self::assertSame(ChatLoopAudience::Everyone, (new ChatLoopConfig($config))->audience());
        self::assertSame(ChatLoopAudience::Off, (new ChatLoopConfig($config, '0'))->audience());
        self::assertSame(ChatLoopAudience::Admins, (new ChatLoopConfig($config, 'admins'))->audience());
    }

    private function store(?string $value): void
    {
        $this->connection->executeStatement(
            "DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'LOOP' AND BSETTING = 'ENABLED'",
        );
        if (null === $value) {
            return;
        }
        $this->connection->executeStatement(
            "INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, 'LOOP', 'ENABLED', :val)",
            ['val' => $value],
        );
    }

    /** @return list<string> */
    private function values(): array
    {
        /** @var list<string> $values */
        $values = $this->connection->fetchFirstColumn(
            "SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = 'LOOP' AND BSETTING = 'ENABLED'",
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
        require_once dirname(__DIR__, 2).'/migrations/Version20261216150000.php';

        return new Version20261216150000($this->connection, new NullLogger());
    }
}
