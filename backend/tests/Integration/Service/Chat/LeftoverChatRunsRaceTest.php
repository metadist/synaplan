<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat;

use App\Entity\Run;
use App\Repository\ChatRepository;
use App\Repository\DeletedChatApprovals;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Chat\Loop\ChatRunTraces;
use App\Service\Chat\Loop\LeftoverChatRuns;
use App\Service\Run\RunIds;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;

/**
 * Runs at work write their steps in the moment the runs of deleted chats go.
 * A second connection plays them. Both commit for real, so this test cleans
 * up after itself.
 */
#[SkipDatabaseRollback]
final class LeftoverChatRunsRaceTest extends KernelTestCase
{
    private const USER_ID = 987_654_377;

    private Connection $connection;
    private Connection $worker;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $this->worker = DriverManager::getConnection($this->connection->getParams());
        $this->worker->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        $this->worker->close();
        parent::tearDown();
    }

    public function testAStepOfARunAtWorkDoesNotStopTheDeletion(): void
    {
        $deletedChat = $this->chat();
        $chat = $this->chat();
        $leftover = $this->chatRun($deletedChat, time() - 2 * LeftoverChatRuns::MIN_AGE_SECONDS, steps: 30);
        $atWork = $this->chatRun($chat, time(), steps: 1);
        $this->connection->executeStatement('DELETE FROM BCHATS WHERE BID = ?', [$deletedChat]);
        $wrote = false;
        $level = null;
        $this->rightBefore('/^DELETE FROM BRUNSTEPS/', function () use ($atWork, &$wrote, &$level): void {
            $level = $this->connection->getTransactionIsolation();
            $wrote = 1 === $this->step($this->worker, $atWork, 2);
        });
        $container = static::getContainer();
        $leftovers = new LeftoverChatRuns($this->connection, $container->get(ChatRepository::class), $container->get(RunRepository::class), $container->get(RunStepRepository::class), $container->get(ChatRunTraces::class), $container->get(DeletedChatApprovals::class), 0);

        self::assertSame(['runs' => 1, 'steps' => 30, 'approvals' => 0], $leftovers->delete(10));

        self::assertTrue($wrote);
        self::assertSame(TransactionIsolationLevel::READ_COMMITTED, $level);
        self::assertSame([0, 2], [$this->stepsOf($leftover), $this->stepsOf($atWork)]);
        self::assertSame(TransactionIsolationLevel::REPEATABLE_READ, $this->connection->getTransactionIsolation(), 'The connection keeps its own level.');
    }

    /** Runs $work once, before the statement is sent. */
    private function rightBefore(string $statement, \Closure $work): void
    {
        $logger = static::getContainer()->get('monolog.logger.doctrine');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler(new class($work, $statement) extends AbstractHandler {
            private bool $done = false;

            public function __construct(
                private readonly \Closure $before,
                private readonly string $statement,
            ) {
                parent::__construct(Level::Debug);
            }

            public function handle(LogRecord $record): bool
            {
                $sql = $record->context['sql'] ?? null;
                if (!$this->done && \is_string($sql) && 1 === preg_match($this->statement, $sql)) {
                    $this->done = true;
                    ($this->before)();
                }

                return false;
            }
        });
    }

    private function chat(): int
    {
        $this->connection->insert('BCHATS', ['BUSERID' => self::USER_ID, 'BCREATEDAT' => '2026-01-01', 'BUPDATEDAT' => '2026-01-01']);

        return (int) $this->connection->lastInsertId();
    }

    private function chatRun(int $chatId, int $created, int $steps): string
    {
        $runId = RunIds::newId(static::getContainer()->get(ClockInterface::class));
        $row = new Run($runId, Run::KIND_CHAT, self::USER_ID, 'chat', '', $created);
        $row->setChatId($chatId);
        static::getContainer()->get(RunRepository::class)->save($row);
        for ($seq = 1; $seq <= $steps; ++$seq) {
            $this->step($this->connection, $runId, $seq);
        }

        return $runId;
    }

    private function step(Connection $connection, string $runId, int $seq): int
    {
        return (int) $connection->insert('BRUNSTEPS', ['BRUNID' => $runId, 'BSEQ' => $seq, 'BEVENT' => 'said', 'BDATA' => '{}', 'BAT' => 1]);
    }

    private function stepsOf(string $runId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BRUNSTEPS WHERE BRUNID = ?', [$runId]);
    }

    private function purge(): void
    {
        $runs = $this->connection->fetchFirstColumn('SELECT BUUID FROM BRUNS WHERE BUSERID = ?', [self::USER_ID]);
        $this->connection->executeStatement('DELETE FROM BRUNSTEPS WHERE BRUNID IN (?)', [$runs], [ArrayParameterType::STRING]);
        $this->connection->executeStatement('DELETE FROM BRUNS WHERE BUSERID = ?', [self::USER_ID]);
        $this->connection->executeStatement('DELETE FROM BCHATS WHERE BUSERID = ?', [self::USER_ID]);
    }
}
