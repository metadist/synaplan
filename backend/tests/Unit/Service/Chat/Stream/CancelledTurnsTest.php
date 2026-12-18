<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\Stream\CancelledTurns;
use App\Service\Media\MediaCancellationStore;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\RecordedUsage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Stop adds no words to a chat: the partial answer is stored as it stands,
 * and a turn that wrote nothing gets no reply.
 */
final class CancelledTurnsTest extends TestCase
{
    private const USER_ID = 7;
    private const CHAT_ID = 42;
    private const TRACK_ID = 1700000000;

    /** @var list<object> */
    private array $persisted = [];

    public function testATurnStoppedBeforeItWroteAnythingStoresNoReply(): void
    {
        $incoming = $this->incoming();

        $result = $this->turns($incoming)->saveReply($this->user(), [
            'trackId' => self::TRACK_ID,
            'chatId' => self::CHAT_ID,
            'content' => "  \n",
        ]);

        self::assertTrue($result['success']);
        self::assertNull($result['messageId']);
        self::assertSame([], $this->persisted, 'no reply row is written');
        self::assertSame('cancelled', $incoming->getStatus(), 'the prompt is closed, so the turn is not shown as still working');
    }

    public function testThePartialAnswerIsStoredAsItStands(): void
    {
        $result = $this->turns($this->incoming())->saveReply($this->user(), [
            'trackId' => self::TRACK_ID,
            'chatId' => self::CHAT_ID,
            'content' => 'Half an answer',
        ]);

        self::assertTrue($result['success']);
        self::assertCount(1, $this->persisted);
        $reply = $this->persisted[0];
        self::assertInstanceOf(Message::class, $reply);
        self::assertSame('Half an answer', $reply->getText());
        self::assertSame('OUT', $reply->getDirection());
    }

    /**
     * The stream that stopped bills the model call itself. The row written
     * here is only the message allowance, as for a finished turn: no model,
     * no tokens, so the stopped call is not billed twice.
     */
    public function testTheStoppedTurnRowIsOnlyTheAllowance(): void
    {
        LegacyUsageWriter::bind(null);
        $incoming = $this->incoming()->setMeta('ai_chat_model_id', '464');
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->once())->method('recordUsage')->with(
            $this->anything(),
            'MESSAGES',
            $this->callback(static function (array $metadata): bool {
                return null === $metadata['model_id']
                    && '' === $metadata['provider']
                    && [] === $metadata['usage']
                    && '' === $metadata['input_text']
                    && '' === $metadata['response_text']
                    && 'cancelled' === $metadata['status']
                    && self::CHAT_ID === $metadata['chat_id'];
            }),
        )->willReturn(new RecordedUsage('0.000000', '0.000000', 0, 0, 0));

        $this->turns($incoming, $limits)->saveReply($this->user(), [
            'trackId' => self::TRACK_ID,
            'chatId' => self::CHAT_ID,
            'content' => 'Half an answer',
        ]);
    }

    /**
     * Stop during the spoken reply: the turn already stored its answer, so
     * the save finds it and adds no copy and no second allowance row.
     */
    public function testAStopAfterTheAnswerWasStoredKeepsThatAnswer(): void
    {
        $stored = $this->incoming()->setDirection('OUT')->setStatus('complete')->setText('The whole answer');
        $stored->setMeta('ai_chat_provider', 'test');
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->never())->method('recordUsage');
        $incoming = $this->incoming();

        $result = $this->turns($incoming, $limits, $stored)->saveReply($this->user(), [
            'trackId' => self::TRACK_ID,
            'chatId' => self::CHAT_ID,
            'content' => 'The whole answer',
        ]);

        self::assertTrue($result['success']);
        self::assertSame($stored->getId(), $result['messageId']);
        self::assertSame('test', $result['provider']);
        self::assertSame([], $this->persisted, 'no second reply row is written');
        self::assertSame('processing', $incoming->getStatus(), 'the finished turn is not marked cancelled');
    }

    private function turns(Message $incoming, ?RateLimitService $limits = null, ?Message $storedReply = null): CancelledTurns
    {
        $chat = $this->createStub(Chat::class);
        $chat->method('getUserId')->willReturn(self::USER_ID);
        $chat->method('getId')->willReturn(self::CHAT_ID);

        $chats = $this->createStub(EntityRepository::class);
        $chats->method('find')->willReturn($chat);
        $messages = $this->createStub(EntityRepository::class);
        $messages->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?Message => 'OUT' === ($criteria['direction'] ?? null) ? $storedReply : $incoming,
        );

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => Chat::class === $class ? $chats : $messages,
        );
        $em->method('persist')->willReturnCallback(function (object $row): void {
            $this->persisted[] = $row;
        });

        return new CancelledTurns(
            $em,
            $limits ?? $this->createStub(RateLimitService::class),
            $this->createStub(MediaCancellationStore::class),
            new NullLogger(),
        );
    }

    private function incoming(): Message
    {
        return (new Message())
            ->setUserId(self::USER_ID)
            ->setTrackingId(self::TRACK_ID)
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(1700000000)
            ->setDateTime('20231114221320')
            ->setMessageType('WEB')
            ->setFile(0)
            ->setTopic('CHAT')
            ->setLanguage('en')
            ->setText('Hello')
            ->setDirection('IN')
            ->setStatus('processing');
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);

        return $user;
    }
}
