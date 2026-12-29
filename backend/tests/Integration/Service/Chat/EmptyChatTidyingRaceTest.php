<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat;

use App\Entity\Chat;
use App\Service\Chat\EmptyChatTidying;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An empty chat is tidied away on the laptop in the moment a message is sent
 * into it from the phone. A second connection plays the phone. Both commit
 * for real, so these tests clean up after themselves.
 */
#[SkipDatabaseRollback]
final class EmptyChatTidyingRaceTest extends KernelTestCase
{
    private const USER_ID = 987_654_342;
    private const LOCK = '/^SELECT BID FROM BCHATS .*FOR UPDATE/';
    private const CONTENT_CHECK = '/^SELECT EXISTS \(SELECT 1 FROM BMESSAGES/';

    private EntityManagerInterface $em;
    private Connection $connection;
    private Connection $phone;
    private EmptyChatTidying $tidying;
    private bool $sent = false;
    private bool $hadToWait = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->tidying = static::getContainer()->get(EmptyChatTidying::class);
        $this->phone = DriverManager::getConnection($this->connection->getParams());
        $this->phone->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->purge();
    }

    protected function tearDown(): void
    {
        foreach ([$this->phone, $this->connection] as $connection) {
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
        $this->phone->close();
        $this->purge();
        parent::tearDown();
    }

    public function testAMessageThatIsBeingStoredKeepsTheChat(): void
    {
        $chat = $this->chat();
        $this->phone->beginTransaction();
        $this->send($chat);

        $start = microtime(true);
        self::assertFalse($this->tidying->deleteIfEmpty(self::USER_ID, $chat));
        self::assertLessThan(1.0, microtime(true) - $start, 'it does not wait for the message');

        $this->phone->commit();
        self::assertSame([1, 1], $this->stored());
        self::assertTrue($this->em->isOpen());
    }

    public function testAMessageStoredRightBeforeTheChatIsLockedKeepsIt(): void
    {
        $chat = $this->chat();
        $this->whenAskedFor(self::LOCK, fn () => $this->send($chat));

        self::assertFalse($this->tidying->deleteIfEmpty(self::USER_ID, $chat));
        self::assertTrue($this->sent);
        self::assertFalse($this->hadToWait);
        self::assertSame([1, 1], $this->stored());
    }

    public function testAMessageThatComesAfterTheCheckWaitsAndIsNeverStoredAndThenDeleted(): void
    {
        $chat = $this->chat();
        $this->whenAskedFor(self::CONTENT_CHECK, fn () => $this->send($chat));

        self::assertTrue($this->tidying->deleteIfEmpty(self::USER_ID, $chat));
        self::assertTrue($this->hadToWait, 'the phone is told, nothing it stored is taken away');
        self::assertSame([0, 0], $this->stored());
    }

    /**
     * Runs once, right before the statement is sent. What has to wait for
     * the tidying gives up after a second here; in production it waits for
     * the commit and then finds no chat.
     *
     * @param \Closure(): void $send
     */
    private function whenAskedFor(string $statement, \Closure $send): void
    {
        $logger = static::getContainer()->get('monolog.logger.doctrine');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler(new class(function () use ($send): void {
            $this->sent = true;
            try {
                $send();
            } catch (LockWaitTimeoutException) {
                $this->hadToWait = true;
            }
        }, $statement) extends AbstractHandler {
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

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(self::USER_ID)->setTitle('New Chat')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function send(Chat $chat): void
    {
        $this->phone->insert('BMESSAGES', [
            'BUSERID' => self::USER_ID,
            'BCHATID' => (int) $chat->getId(),
            'BTRACKID' => time(),
            'BPROVIDX' => 'test',
            'BUNIXTIMES' => time(),
            'BDATETIME' => date('YmdHis'),
            'BFILE' => 0,
            'BFILEPATH' => '',
            'BFILETYPE' => '',
            'BTEXT' => 'sent from the phone',
            'BDIRECT' => 'IN',
            'BSTATUS' => 'complete',
            'BFILETEXT' => '',
        ]);
    }

    /**
     * @return array{int, int} the person's chats and messages; a message that lost its chat counts too
     */
    private function stored(): array
    {
        return [
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BCHATS WHERE BUSERID = ?', [self::USER_ID]),
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BUSERID = ?', [self::USER_ID]),
        ];
    }

    private function purge(): void
    {
        $this->connection->executeStatement('DELETE FROM BMESSAGES WHERE BUSERID = ?', [self::USER_ID]);
        $this->connection->executeStatement('DELETE FROM BCHATS WHERE BUSERID = ?', [self::USER_ID]);
    }
}
