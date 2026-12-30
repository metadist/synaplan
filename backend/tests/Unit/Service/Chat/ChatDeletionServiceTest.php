<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat;

use App\Entity\Chat;
use App\Repository\ChatMessagePurge;
use App\Repository\ChatRepository;
use App\Repository\DeletedMessageFiles;
use App\Repository\RunRepository;
use App\Service\Chat\ChatDeletionService;
use App\Service\Chat\Erasure\ChatDataEraserInterface;
use App\Service\Chat\Erasure\ChatEraser;
use App\Service\Chat\Erasure\ChatErasure;
use App\Service\Chat\Erasure\LoadedChatEntities;
use App\Service\Chat\Erasure\UnnamedStoredFiles;
use App\Service\File\FileStorageService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * One transaction for the whole chat: the erasers in order, the chat, the
 * commit, and only then the cleanups outside the database.
 */
final class ChatDeletionServiceTest extends TestCase
{
    private const USER_ID = 7;
    private const CHAT_ID = 164;

    /** @var list<string> */
    private array $events = [];
    private bool $inTransaction = false;
    /** Commits that end in a deadlock before one succeeds. */
    private int $deadlocks = 0;

    public function testErasersRunInOrderInsideTheTransactionAndCleanupsAfterTheCommit(): void
    {
        $this->service($this->eraser('files'), $this->eraser('messages'))->deleteOwnedChat(self::USER_ID, $this->chat());

        self::assertSame(['begin', 'files', 'messages', 'chat', 'commit', 'cleanup:files', 'cleanup:messages'], $this->events);
    }

    /** It reads whole tables. What it delays or takes along when the process ends must not be another cleanup. */
    public function testWhoStillNamesAStoredFileIsAskedLast(): void
    {
        $files = $this->createStub(ChatDataEraserInterface::class);
        $files->method('erase')->willReturnCallback(static fn (ChatErasure $erasure) => $erasure->checkStoredFiles(['voice.ogg']));

        $this->service($files, $this->eraser('messages'))->deleteOwnedChat(self::USER_ID, $this->chat());

        self::assertSame(['begin', 'messages', 'chat', 'commit', 'cleanup:messages', 'stored files', 'stored files'], $this->events, 'one question to the files, one to the messages');
    }

    public function testACleanupThatFailsIsLoggedAndTheOthersStillRun(): void
    {
        $failing = $this->createStub(ChatDataEraserInterface::class);
        $failing->method('erase')->willReturnCallback(static function (ChatErasure $erasure): void {
            $erasure->afterCommit(static fn () => throw new \RuntimeException('Redis is down'));
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Chat deletion cleanup failed after the commit',
            self::callback(static fn (array $context): bool => [self::CHAT_ID] === $context['chat_ids'] && 'Redis is down' === $context['exception']->getMessage()),
        );

        $this->serviceWith([$failing, $this->eraser('messages')], $logger)->deleteOwnedChat(self::USER_ID, $this->chat());

        self::assertSame(['begin', 'messages', 'chat', 'commit', 'cleanup:messages'], $this->events);
    }

    /** What an attempt queued that the database took back must not run. */
    public function testADeadlockRepeatsEverythingAndCleansUpOnce(): void
    {
        $this->deadlocks = 2;

        $this->service($this->eraser('messages'))->deleteOwnedChat(self::USER_ID, $this->chat());

        $attempt = ['begin', 'messages', 'chat'];
        self::assertSame([...$attempt, 'rollback', ...$attempt, 'rollback', ...$attempt, 'commit', 'cleanup:messages'], $this->events);
    }

    public function testTheThirdDeadlockIsReported(): void
    {
        $this->deadlocks = 3;

        try {
            $this->service($this->eraser('messages'))->deleteOwnedChat(self::USER_ID, $this->chat());
            self::fail('The chat is still there, so the caller must hear it.');
        } catch (DeadlockException) {
        }

        self::assertCount(3, array_keys($this->events, 'rollback', true));
        self::assertNotContains('cleanup:messages', $this->events);
    }

    public function testAChatOfSomebodyElseStays(): void
    {
        $this->service($this->eraser('messages'))->deleteOwnedChat(99, $this->chat());

        self::assertSame(['begin', 'commit'], $this->events);
    }

    public function testAChatThatIsNotEligibleAnyMoreStays(): void
    {
        $service = $this->service($this->eraser('messages'));

        self::assertFalse($service->deleteOwnedChatIf(self::USER_ID, $this->chat(), static fn (): bool => false));
        self::assertSame(['begin', 'commit'], $this->events);
    }

    public function testInsideAnotherTransactionTheDeletionIsRefused(): void
    {
        $service = $this->service($this->eraser('messages'));
        $this->inTransaction = true;

        $this->expectException(\LogicException::class);
        $service->deleteOwnedChat(self::USER_ID, $this->chat());
    }

    public function testChatsAreNotErasedWithoutATransaction(): void
    {
        $this->expectException(\LogicException::class);
        $this->chatEraser([])->erase(self::USER_ID, [self::CHAT_ID]);
    }

    private function eraser(string $name): ChatDataEraserInterface
    {
        $eraser = $this->createStub(ChatDataEraserInterface::class);
        $eraser->method('erase')->willReturnCallback(function (ChatErasure $erasure) use ($name): void {
            $this->events[] = $name;
            $erasure->afterCommit(function () use ($name): void {
                $this->events[] = 'cleanup:'.$name;
            });
        });

        return $eraser;
    }

    private function service(ChatDataEraserInterface ...$erasers): ChatDeletionService
    {
        return $this->serviceWith($erasers, new NullLogger());
    }

    /**
     * @param array<ChatDataEraserInterface> $erasers
     */
    private function serviceWith(array $erasers, LoggerInterface $logger): ChatDeletionService
    {
        return new ChatDeletionService($this->entityManager(), $this->chatEraser($erasers), new UnnamedStoredFiles($this->messageFiles(), $this->createStub(FileStorageService::class)), $logger);
    }

    private function messageFiles(): DeletedMessageFiles
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(function (): array {
            $this->events[] = 'stored files';

            return [];
        });

        return new DeletedMessageFiles($connection);
    }

    /**
     * @param array<ChatDataEraserInterface> $erasers
     */
    private function chatEraser(array $erasers): ChatEraser
    {
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('lockOwned')->willReturnCallback(static fn (int $ownerId, array $chatIds): array => self::USER_ID === $ownerId ? $chatIds : []);
        $chats->method('deleteByIds')->willReturnCallback(function (): void {
            $this->events[] = 'chat';
        });
        $em = $this->entityManager();

        return new ChatEraser($erasers, $chats, $this->createStub(ChatMessagePurge::class), $this->createStub(RunRepository::class), new LoadedChatEntities($em), $em);
    }

    private function entityManager(): EntityManagerInterface
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getTransactionIsolation')->willReturn(TransactionIsolationLevel::REPEATABLE_READ);
        $connection->method('isTransactionActive')->willReturnCallback(fn (): bool => $this->inTransaction);
        $connection->method('transactional')->willReturnCallback(function (\Closure $work): mixed {
            $this->events[] = 'begin';
            $this->inTransaction = true;
            $result = $work();
            $this->inTransaction = false;
            if ($this->deadlocks-- > 0) {
                $this->events[] = 'rollback';
                throw $this->createStub(DeadlockException::class);
            }
            $this->events[] = 'commit';

            return $result;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getUnitOfWork')->willReturn($this->createStub(UnitOfWork::class));

        return $em;
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(self::USER_ID);
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, self::CHAT_ID);

        return $chat;
    }
}
