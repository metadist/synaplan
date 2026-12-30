<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat;

use App\Entity\Chat;
use App\Repository\MessageDigestRepository;
use App\Service\Chat\ChatDeletionService;
use App\Tests\Trait\InterceptsSqlTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A chat is deleted while a worker still writes into it. A second connection
 * plays the worker. Both commit for real, so these tests clean up after
 * themselves. What has to wait for the deletion gives up after a second here;
 * in production it waits for the commit and then finds no chat.
 */
#[SkipDatabaseRollback]
final class ChatDeletionRaceTest extends KernelTestCase
{
    use InterceptsSqlTrait;

    private const USER_ID = 987_654_340;
    private const MESSAGE_DELETE = '/^DELETE FROM BMESSAGES /';
    private const CHAT_DELETE = '/^DELETE FROM BCHATS /';

    private EntityManagerInterface $em;
    private Connection $connection;
    private Connection $worker;
    /** null: the worker never got to write */
    private ?bool $workerHadToWait = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->worker = DriverManager::getConnection($this->connection->getParams());
        $this->worker->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->worker->close();
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->purge();
        parent::tearDown();
    }

    /** The memory extraction stamps its outcome on a message that is being deleted: the moment that broke the delete in production. */
    public function testMetaWrittenToAMessageMeanwhileWaits(): void
    {
        $chat = $this->chat();
        $messageId = $this->message($chat);
        $this->addMeta($this->connection, $messageId);
        $this->workerWritesBefore(self::MESSAGE_DELETE, fn () => $this->addMeta($this->worker, $messageId));

        $this->delete($chat);

        self::assertTrue($this->workerHadToWait);
        self::assertSame([0, 0, 0], $this->stored());
    }

    /** It would lose its chat with the chat's row and stay for good, where nobody can see or delete it. */
    public function testAMessageWrittenIntoTheChatMeanwhileNeverLosesItsChat(): void
    {
        $chat = $this->chat();
        $this->message($chat);
        $this->workerWritesBefore(self::CHAT_DELETE, fn () => $this->addMessage($this->worker, (int) $chat->getId()));

        $this->delete($chat);

        self::assertTrue($this->workerHadToWait);
        self::assertSame([0, 0, 0], $this->stored());
    }

    /**
     * The digest job asks whether the message exists before and after it
     * writes, and holds no lock. Until the commit both answers are yes.
     */
    public function testADigestWrittenBeforeTheCommitDoesNotBringTheChatBack(): void
    {
        $chat = $this->chat();
        $messageId = $this->message($chat);
        $this->workerWritesBefore(self::CHAT_DELETE, fn () => $this->addDigest((int) $chat->getId(), $messageId));

        $this->delete($chat);

        self::assertFalse($this->workerHadToWait);
        self::assertSame([], static::getContainer()->get(MessageDigestRepository::class)->findRecentTitles(self::USER_ID, 10));
        self::assertSame(0, static::getContainer()->get(MessageDigestRepository::class)->countActiveForUser(self::USER_ID));
    }

    public function testADeadlockRepeatsTheWholeDeletion(): void
    {
        $chat = $this->chat();
        $messageId = $this->message($chat);
        $this->addMeta($this->connection, $messageId);
        $deadlocks = 0;
        // The database has taken everything back by then, the messages deleted before too.
        $deadlock = new class('Deadlock found when trying to get lock; try restarting transaction', '40001', 1213) extends AbstractException {};
        $this->beforeSql(self::CHAT_DELETE, static function () use (&$deadlocks, $deadlock): bool {
            return ++$deadlocks <= 2 ? throw $deadlock : true;
        });

        $this->delete($chat);

        self::assertSame(3, $deadlocks);
        self::assertSame([0, 0, 0], $this->stored());
        self::assertNull($this->em->find(Chat::class, (int) $chat->getId()));
    }

    public function testADeletionThatFailsLeavesTheChatAsItWas(): void
    {
        $chat = $this->chat();
        $this->addMeta($this->connection, $this->message($chat));
        $this->refuseSqlOnce(self::CHAT_DELETE);

        try {
            $this->delete($chat);
            self::fail('The failure is reported.');
        } catch (\RuntimeException $e) {
            self::assertSame('refused', $e->getMessage());
        }

        self::assertSame([1, 1, 1], $this->stored());
        self::assertTrue($this->em->isOpen(), 'and the request can go on');
        self::assertSame('REPEATABLE-READ', $this->connection->fetchOne('SELECT @@SESSION.transaction_isolation'), 'the connection serves other requests afterwards');
    }

    private function delete(Chat $chat): void
    {
        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat(self::USER_ID, $chat);
    }

    /**
     * @param \Closure(): mixed $write
     */
    private function workerWritesBefore(string $statement, \Closure $write): void
    {
        $this->beforeSql($statement, function () use ($write): bool {
            try {
                $write();
                $this->workerHadToWait = false;
            } catch (LockWaitTimeoutException) {
                $this->workerHadToWait = true;
            }

            return true;
        });
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(self::USER_ID)->setTitle('Chat being deleted')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();

        return $chat;
    }

    private function message(Chat $chat): int
    {
        return $this->addMessage($this->connection, (int) $chat->getId());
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
            'BTEXT' => 'what was said',
            'BDIRECT' => 'IN',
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

    private function addDigest(int $chatId, int $messageId): void
    {
        self::assertSame(1, (int) $this->worker->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BID = ?', [$messageId]), 'The job still sees the message.');
        $this->worker->insert('BMESSAGEDIGESTS', [
            'BID' => self::USER_ID,
            'BUSERID' => self::USER_ID,
            'BCHATID' => $chatId,
            'BMESSAGEID' => $messageId,
            'BTITLE' => 'what was said',
            'BSOURCEDATE' => time(),
            'BACTIVE' => 1,
            'BCREATED' => time(),
        ]);
    }

    /**
     * @return array{int, int, int} chats, messages (one that lost its chat counts too) and meta rows
     */
    private function stored(): array
    {
        return [
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BCHATS WHERE BUSERID = ?', [self::USER_ID]),
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BMESSAGES WHERE BUSERID = ?', [self::USER_ID]),
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM BMESSAGEMETA q JOIN BMESSAGES m ON m.BID = q.BMESSAGEID WHERE m.BUSERID = ?', [self::USER_ID]),
        ];
    }

    private function purge(): void
    {
        foreach ([
            'DELETE q FROM BMESSAGEMETA q JOIN BMESSAGES m ON m.BID = q.BMESSAGEID WHERE m.BUSERID = ?',
            'DELETE FROM BMESSAGES WHERE BUSERID = ?',
            'DELETE FROM BMESSAGEDIGESTS WHERE BUSERID = ?',
            'DELETE FROM BCHATS WHERE BUSERID = ?',
        ] as $sql) {
            $this->connection->executeStatement($sql, [self::USER_ID]);
        }
        $this->em->clear();
    }
}
