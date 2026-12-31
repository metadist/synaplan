<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Erasure;

use App\Entity\Message;
use App\Message\SearchIndexMessage;
use App\Repository\ChatMessagePurge;
use App\Repository\ChatRepository;
use App\Repository\ChatSummaryRepository;
use App\Repository\DeletedMessageFiles;
use App\Repository\EmailVerificationAttemptRepository;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Repository\SharedChatRepository;
use App\Service\Chat\Erasure\ChatDataEraserInterface;
use App\Service\Chat\Erasure\ChatEraser;
use App\Service\Chat\Erasure\ChatErasure;
use App\Service\Chat\Erasure\LoadedChatEntities;
use App\Service\Chat\Erasure\UnnamedStoredFiles;
use App\Service\File\FileStorageService;
use App\Service\Iam\Erasure\ConversationEraser;
use App\Service\Iam\Erasure\UserErasure;
use App\Service\Message\ConversationSummaryService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The chats go the way every deleted chat goes, and what they leave for after
 * the commit is handed to the account's erasure. The chats of
 * others the person wrote in keep their rows, but their summaries retell the
 * person's words and go too, and the search reads those chats again.
 */
final class ConversationEraserTest extends TestCase
{
    public function testTheChatsGoAndTheirCleanupsWaitForTheCommitOfTheAccount(): void
    {
        $chatIds = range(1, 150);
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('idsOf')->willReturn($chatIds);
        $chats->method('lockOwned')->willReturnArgument(1);
        $deleted = [];
        $chats->method('deleteByIds')->willReturnCallback(static function (array $ids) use (&$deleted): void {
            $deleted[] = $ids;
        });
        $cleaned = [];
        $eraser = $this->createStub(ChatDataEraserInterface::class);
        $eraser->method('erase')->willReturnCallback(static function (ChatErasure $chat) use (&$cleaned): void {
            $chat->afterCommit(static function () use ($chat, &$cleaned): void {
                $cleaned = [...$cleaned, ...$chat->chatIds];
            });
            $chat->checkStoredFiles(['voice-'.$chat->chatIds[0].'.ogg']);
        });
        $asked = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(static function (string $sql, array $parameters) use (&$asked): array {
            $asked[] = $parameters['names'];

            return [];
        });
        $sharedChats = $this->createStub(SharedChatRepository::class);
        $sharedChats->method('forget')->willReturn([]);

        $erasure = new UserErasure(42, 'ada@example.test');
        $this->conversationEraser(chats: $chats, erasers: [$eraser], sharedChats: $sharedChats, connection: $connection)->erase($erasure);

        self::assertSame(array_chunk($chatIds, 100), $deleted, 'An account can hold thousands of chats, so they go in batches.');
        // An eraser that runs later, as the one for the files does.
        $erasure->afterCommit(static function () use (&$asked): void {
            self::assertSame([], $asked, 'Nothing waits until whole tables are read.');
        });
        self::assertSame([[], []], [$cleaned, $asked]);
        $this->runCleanups($erasure);
        self::assertSame($chatIds, $cleaned);
        self::assertSame(array_fill(0, 2, ['voice-1.ogg', 'voice-101.ogg']), $asked, 'Whole tables are read for it, so the files and the messages are asked once for all batches.');
    }

    public function testWhatTheUserWroteElsewhereIsForgottenAndItsSummariesGo(): void
    {
        $message = new Message();
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findBy')->willReturn([$message]);
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('findOwnerIdsByChatId')->willReturn([9 => 8]);
        $chatSummaries = $this->createMock(ChatSummaryRepository::class);
        $chatSummaries->expects(self::once())->method('deleteByUser')->with(42);
        $chatSummaries->expects(self::once())->method('deleteByChatIds')->with([9]);
        $sharedChats = $this->createMock(SharedChatRepository::class);
        $sharedChats->expects(self::once())->method('forget')->with(42)->willReturn([9]);
        $evicted = [];
        $summaries = $this->createStub(ConversationSummaryService::class);
        $summaries->method('evictCached')->willReturnCallback(static function (array $chatIds) use (&$evicted): void {
            $evicted[] = $chatIds;
        });
        $indexed = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $job) use (&$indexed): Envelope {
            $indexed[] = $job;

            return new Envelope($job);
        });
        $removed = [];
        $em = $this->entityManager();
        $em->method('remove')->willReturnCallback(static function (object $row) use (&$removed): void {
            $removed[] = $row;
        });

        $erasure = new UserErasure(42, 'ada@example.test');
        $this->conversationEraser($em, $chats, [], $messages, $chatSummaries, $summaries, $sharedChats, $bus)->erase($erasure);

        self::assertSame([$message], $removed, 'a message without a chat, as earlier releases left some');
        self::assertSame([[], []], [$evicted, $indexed], 'The cache and the search may only follow after the commit.');
        $this->runCleanups($erasure);
        self::assertSame([[9]], $evicted);
        self::assertEquals([new SearchIndexMessage('chat', 8, '9')], $indexed, 'the search row lies in the account of the chat');
    }

    /**
     * @param list<ChatDataEraserInterface> $erasers
     */
    private function conversationEraser(
        ?EntityManagerInterface $em = null,
        ?ChatRepository $chats = null,
        array $erasers = [],
        ?MessageRepository $messages = null,
        ?ChatSummaryRepository $chatSummaries = null,
        ?ConversationSummaryService $summaries = null,
        ?SharedChatRepository $sharedChats = null,
        ?MessageBusInterface $bus = null,
        ?Connection $connection = null,
    ): ConversationEraser {
        $em ??= $this->entityManager();
        $chats ??= $this->createStub(ChatRepository::class);

        return new ConversationEraser(
            $em,
            new ChatEraser($erasers, $chats, $this->createStub(ChatMessagePurge::class), $this->createStub(RunRepository::class), new LoadedChatEntities($em), $em),
            new UnnamedStoredFiles(new DeletedMessageFiles($connection ?? $this->createStub(Connection::class)), $this->createStub(FileStorageService::class)),
            $chats,
            $messages ?? $this->createStub(MessageRepository::class),
            $chatSummaries ?? $this->createStub(ChatSummaryRepository::class),
            $summaries ?? $this->createStub(ConversationSummaryService::class),
            $this->createStub(EmailVerificationAttemptRepository::class),
            $sharedChats ?? $this->createStub(SharedChatRepository::class),
            $bus ?? $this->createStub(MessageBusInterface::class),
        );
    }

    /** With the transaction of the account open. */
    private function entityManager(): EntityManagerInterface&Stub
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getUnitOfWork')->willReturn($this->createStub(UnitOfWork::class));

        return $em;
    }

    private function runCleanups(UserErasure $erasure): void
    {
        foreach ($erasure->pendingCleanups() as $cleanup) {
            $cleanup();
        }
    }
}
