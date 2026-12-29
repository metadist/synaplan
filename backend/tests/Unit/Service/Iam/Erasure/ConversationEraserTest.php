<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam\Erasure;

use App\Entity\Chat;
use App\Entity\Message;
use App\Message\SearchIndexMessage;
use App\Repository\ChatRepository;
use App\Repository\ChatSummaryRepository;
use App\Repository\EmailVerificationAttemptRepository;
use App\Repository\MessageRepository;
use App\Repository\SharedChatRepository;
use App\Service\Iam\Erasure\ConversationEraser;
use App\Service\Iam\Erasure\UserErasure;
use App\Service\Message\ConversationSummaryService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Chats, messages and summary rows go inside the transaction; the summaries'
 * Redis copies are evicted only once the rows are committed away. The chats of
 * others the person wrote in keep their rows, but their summaries retell the
 * person's words and go too, and the search reads those chats again.
 */
final class ConversationEraserTest extends TestCase
{
    public function testRemovesTheConversationRowsAndEvictsTheCachedSummariesAfterTheCommit(): void
    {
        $chats = [$this->chat(5), $this->chat(6)];
        $message = new Message();
        $chatRepository = $this->createStub(ChatRepository::class);
        $chatRepository->method('findBy')->willReturn($chats);
        $chatRepository->method('find')->willReturn($this->chat(9)->setUserId(8));
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findBy')->willReturn([$message]);
        $attempts = $this->createStub(EmailVerificationAttemptRepository::class);
        $attempts->method('findBy')->willReturn([]);
        $chatSummaries = $this->createMock(ChatSummaryRepository::class);
        $chatSummaries->expects(self::once())->method('deleteByUser')->with(42);
        $chatSummaries->expects(self::once())->method('deleteByChatId')->with(9);
        $sharedChats = $this->createMock(SharedChatRepository::class);
        $sharedChats->expects(self::once())->method('forget')->with(42)->willReturn([9]);
        $summaries = $this->createStub(ConversationSummaryService::class);
        $evicted = [];
        $summaries->method('evictCached')->willReturnCallback(static function (array $chatIds) use (&$evicted): void {
            $evicted[] = $chatIds;
        });
        $removed = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('remove')->willReturnCallback(static function (object $row) use (&$removed): void {
            $removed[] = $row;
        });

        $indexed = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $job) use (&$indexed): Envelope {
            $indexed[] = $job;

            return new Envelope($job);
        });

        $erasure = new UserErasure(42, 'ada@example.test');
        (new ConversationEraser($em, $chatRepository, $messages, $chatSummaries, $summaries, $attempts, $sharedChats, $bus))->erase($erasure);

        self::assertSame([...$chats, $message], $removed);
        self::assertSame([[], []], [$evicted, $indexed], 'The cache and the search may only follow after the commit.');
        foreach ($erasure->pendingCleanups() as $cleanup) {
            $cleanup();
        }
        self::assertSame([[5, 6, 9]], $evicted);
        self::assertEquals([new SearchIndexMessage('chat', 8, '9')], $indexed, 'the search row lies in the account of the chat');
    }

    private function chat(int $id): Chat
    {
        $chat = new Chat();
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, $id);

        return $chat;
    }
}
