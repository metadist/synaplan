<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\Chat;
use App\Entity\Message;
use App\Repository\MessageRepository;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Deleting a chat while a worker still writes into it. A second connection
 * plays the worker and writes right before the messages are deleted, after
 * their meta is gone: the moment that broke the delete in production. The
 * worker commits for real, so these tests commit too and clean up after.
 */
#[SkipDatabaseRollback]
final class MessageRepositoryChatDeleteTest extends KernelTestCase
{
    private const USER_ID = 987_654_340;
    private const MESSAGE_DELETE = 'DELETE FROM BMESSAGES ';

    private EntityManagerInterface $em;
    private Connection $connection;
    private MessageRepository $messages;
    private ?Connection $worker = null;
    private bool $workerWrote = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->messages = static::getContainer()->get(MessageRepository::class);
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->worker?->close();
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->purge();
        parent::tearDown();
    }

    public function testMetaWrittenToAMessageWhileItsChatIsDeletedDoesNotBreakTheDelete(): void
    {
        $chat = $this->persistChat();
        $message = $this->persistMessage($chat);
        $messageId = (int) $message->getId();
        $this->addMeta($this->connection, $messageId);

        $this->beforeTheMessageDelete(function (Connection $worker) use ($messageId): void {
            $this->addMeta($worker, $messageId);
        });

        self::assertSame(1, $this->messages->deleteByChatIds([(int) $chat->getId()]));
        self::assertTrue($this->workerWrote);
        self::assertSame(0, $this->countMessages((int) $chat->getId()));
        self::assertSame(0, $this->countMeta($messageId));
    }

    public function testAMessageWrittenIntoTheChatWhileItIsDeletedDoesNotBreakTheDelete(): void
    {
        $chat = $this->persistChat();
        $chatId = (int) $chat->getId();
        $this->persistMessage($chat);

        $this->beforeTheMessageDelete(function (Connection $worker) use ($chatId): void {
            $this->addMeta($worker, $this->addMessage($worker, $chatId));
        });

        self::assertSame(1, $this->messages->deleteByChatIds([$chatId]));
        self::assertTrue($this->workerWrote);
        self::assertSame(0, $this->countMessages($chatId));
    }

    /**
     * Runs the worker's write once, on its own connection, right before the
     * message delete is sent. A write that has to wait for the deleting
     * transaction gives up after a second here; in production it waits for
     * the commit. Either way the delete must go through. The new message
     * waits on the chat's index gap, which REPEATABLE READ (the server
     * default) locks.
     *
     * @param \Closure(Connection): void $write
     */
    private function beforeTheMessageDelete(\Closure $write): void
    {
        $this->worker = DriverManager::getConnection($this->connection->getParams());
        $this->worker->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $worker = $this->worker;

        $logger = static::getContainer()->get('monolog.logger.doctrine');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler(new class(function () use ($worker, $write): void {
            try {
                $write($worker);
            } catch (LockWaitTimeoutException) {
                // The deleting transaction holds the chat's messages.
            }
            $this->workerWrote = true;
        }, self::MESSAGE_DELETE) extends AbstractHandler {
            private bool $done = false;

            public function __construct(
                private readonly \Closure $beforeDelete,
                private readonly string $sqlPrefix,
            ) {
                parent::__construct(Level::Debug);
            }

            public function handle(LogRecord $record): bool
            {
                $sql = $record->context['sql'] ?? null;
                if (!$this->done && \is_string($sql) && str_starts_with($sql, $this->sqlPrefix)) {
                    $this->done = true;
                    ($this->beforeDelete)();
                }

                return false;
            }
        });
    }

    private function persistChat(): Chat
    {
        $chat = (new Chat())->setUserId(self::USER_ID)->setTitle('Chat being deleted')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function persistMessage(Chat $chat): Message
    {
        $message = (new Message())
            ->setUserId(self::USER_ID)
            ->setChat($chat)
            ->setChatId($chat->getId())
            ->setText('asked before the delete')
            ->setDirection('IN')
            ->setTrackingId(time())
            ->setProviderIndex('test')
            ->setDateTime(date('Y-m-d H:i:s'))
            ->setUnixTimestamp(time());
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function addMessage(Connection $connection, int $chatId): int
    {
        $connection->insert('BMESSAGES', [
            'BUSERID' => self::USER_ID,
            'BCHATID' => $chatId,
            'BTRACKID' => time(),
            'BPROVIDX' => 'test',
            'BUNIXTIMES' => time(),
            'BDATETIME' => date('YmdHis'),
            'BFILE' => 0,
            'BFILEPATH' => '',
            'BFILETYPE' => '',
            'BTEXT' => 'written by a late worker',
            'BDIRECT' => 'OUT',
            'BSTATUS' => 'complete',
            'BFILETEXT' => '',
        ]);

        return (int) $connection->lastInsertId();
    }

    private function addMeta(Connection $connection, int $messageId): void
    {
        $connection->insert('BMESSAGEMETA', [
            'BMESSAGEID' => $messageId,
            'BMETAKEY' => 'extracted_memories',
            'BMETAVALUE' => '{"status":"empty"}',
            'BCREATED' => time(),
        ]);
    }

    private function countMessages(int $chatId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM BMESSAGES WHERE BCHATID = :chatId',
            ['chatId' => $chatId],
            ['chatId' => ParameterType::INTEGER],
        );
    }

    private function countMeta(int $messageId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM BMESSAGEMETA WHERE BMESSAGEID = :messageId',
            ['messageId' => $messageId],
            ['messageId' => ParameterType::INTEGER],
        );
    }

    private function purge(): void
    {
        $this->connection->executeStatement(
            'DELETE meta FROM BMESSAGEMETA meta JOIN BMESSAGES m ON m.BID = meta.BMESSAGEID WHERE m.BUSERID = :userId',
            ['userId' => self::USER_ID],
        );
        $this->connection->executeStatement('DELETE FROM BMESSAGES WHERE BUSERID = :userId', ['userId' => self::USER_ID]);
        $this->connection->executeStatement('DELETE FROM BCHATS WHERE BUSERID = :userId', ['userId' => self::USER_ID]);
        $this->em->clear();
    }
}
