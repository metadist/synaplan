<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\SharedChatRepository;
use App\Repository\ShareRepository;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\Shared\WriterNames;
use App\Service\Chat\Stream\CancelledTurns;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamChunkRelay;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Media\MediaCancellationStore;
use App\Service\Project\Sharing\ProjectSharedChats;
use App\Service\RateLimitService;
use App\Service\Realtime\SseWriter;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\RecordedUsage;
use App\Tests\Support\ChatOfOnePerson;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Stop adds no words to a chat: the partial answer is stored as it stands,
 * and a turn that wrote nothing gets no reply. Where several people write,
 * the server stores what it streamed and takes no text from the client.
 */
final class CancelledTurnsTest extends TestCase
{
    private const USER_ID = 7;
    private const MEMBER_ID = 8;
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

    #[TestWith(['Half an answer', 'Half an answer'])]
    #[TestWith(['<think>Hm.</think>Half an answer', '<think>Hm.</think>Half an answer'])]
    #[TestWith(['Half an answer <think>Hm.', 'Half an answer <think>Hm.</think>'])]
    public function testWhereSeveralPeopleWriteTheStreamedTextIsStoredOnceForItsAsker(string $streamed, string $kept): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->once())->method('recordUsage')->willReturn(new RecordedUsage('0.000000', '0.000000', 0, 0, 0));
        $incoming = $this->incoming()->setAuthorId(self::MEMBER_ID)->setChatId(self::CHAT_ID);

        $this->turns($incoming, $limits, shared: true)->end(...$this->stopped($incoming, $streamed));

        self::assertCount(1, $this->persisted);
        $reply = $this->persisted[0];
        self::assertInstanceOf(Message::class, $reply);
        self::assertSame([$kept, 'cancelled', self::USER_ID, self::MEMBER_ID], [$reply->getText(), $reply->getStatus(), $reply->getUserId(), $reply->replyTo()]);
        self::assertSame('test-model', $reply->getMeta('ai_chat_model'));
        self::assertSame('cancelled', $incoming->getStatus());
    }

    #[TestWith([''])]
    #[TestWith(["  \n"])]
    #[TestWith(['<think>Where do I begin'])]
    #[TestWith([null])]
    public function testATurnThatOnlyThoughtLeavesNoReplyThere(?string $streamed): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->once())->method('recordUsage')->willReturn(new RecordedUsage('0.000000', '0.000000', 0, 0, 0));
        $incoming = $this->incoming()->setAuthorId(self::MEMBER_ID)->setChatId(self::CHAT_ID);

        $this->turns($incoming, $limits, shared: true)->end(...$this->stopped($incoming, $streamed));

        self::assertSame([], $this->persisted);
        self::assertSame('cancelled', $incoming->getStatus());
    }

    public function testInAChatOfOnePersonTheClientStoresWhatItShowed(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->never())->method('recordUsage');
        $incoming = $this->incoming();

        $this->turns($incoming, $limits)->end(...$this->stopped($incoming, 'Half an answer', self::USER_ID));

        self::assertSame([], $this->persisted);
        self::assertSame('processing', $incoming->getStatus());
    }

    public function testAnAnswerThatIsAlreadyThereIsNotStoredAgain(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($this->never())->method('recordUsage');
        $incoming = $this->incoming()->setAuthorId(self::MEMBER_ID)->setChatId(self::CHAT_ID);
        $stored = $this->incoming()->setDirection('OUT')->setAuthorId(self::MEMBER_ID)->setChatId(self::CHAT_ID)->setText('The whole answer');

        $this->turns($incoming, $limits, $stored, shared: true)->end(...$this->stopped($incoming, 'The whole answer'));

        self::assertSame([], $this->persisted);
    }

    /** Two people may send in the same millisecond: the answer to the other one is not this person's. */
    public function testTheAnswerToSomebodyElseWithTheSameTrackIsNotTakenForThisOne(): void
    {
        $incoming = $this->incoming()->setAuthorId(self::MEMBER_ID)->setChatId(self::CHAT_ID);
        $owners = $this->incoming()->setDirection('OUT')->setChatId(self::CHAT_ID)->setText('An answer to the owner');

        $this->turns($incoming, storedReply: $owners, shared: true)->end(...$this->stopped($incoming, 'Half an answer'));

        self::assertCount(1, $this->persisted);
    }

    public function testAStopEndsTheTurnAlsoWhenNothingCanBeStored(): void
    {
        $incoming = $this->incoming()->setAuthorId(self::MEMBER_ID)->setChatId(self::CHAT_ID);

        $this->turns($incoming, shared: true, broken: true)->end(...$this->stopped($incoming, 'Half an answer'));

        self::assertSame([], $this->persisted);
    }

    /**
     * What the stream hands over when its person stopped it.
     *
     * @return array{StreamTurnRequest, StreamTurnState}
     */
    private function stopped(Message $incoming, ?string $streamed, int $person = self::MEMBER_ID): array
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($person);
        $turn = new StreamTurnRequest(new StreamCaller($user, 'en'), (string) self::CHAT_ID, self::TRACK_ID, new StreamUserInput('Hello'), new StreamTurnOptions());
        $state = new StreamTurnState($turn, new PerfTimer(), ['id' => 1, 'name' => 'test-model', 'provider' => 'test']);
        $state->chat = $this->chat();
        $state->incoming = $incoming;
        if (null !== $streamed) {
            $state->relay = new StreamChunkRelay(new SseWriter(captureMode: true), $this->createStub(MediaCancellationStore::class), 7, (string) self::TRACK_ID);
            $state->relay->responseText = $streamed;
        }

        return [$turn, $state];
    }

    private function chat(): Chat
    {
        $chat = $this->createStub(Chat::class);
        $chat->method('getUserId')->willReturn(self::USER_ID);
        $chat->method('getId')->willReturn(self::CHAT_ID);

        return $chat;
    }

    private function turns(Message $incoming, ?RateLimitService $limits = null, ?Message $storedReply = null, bool $shared = false, bool $broken = false): CancelledTurns
    {
        $chat = $this->chat();
        $chats = $this->createStub(EntityRepository::class);
        $chats->method('find')->willReturn($chat);
        $messages = $this->createStub(EntityRepository::class);
        $messages->method('findBy')->willReturnCallback(
            static fn (array $criteria): array => match (true) {
                'OUT' !== ($criteria['direction'] ?? null) => [$incoming],
                null === $storedReply => [],
                default => [$storedReply],
            },
        );

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => Chat::class === $class ? $chats : $messages,
        );
        $em->method('persist')->willReturnCallback(function (object $row) use ($broken): void {
            if ($broken) {
                throw new \RuntimeException('The database went away.');
            }
            $this->persisted[] = $row;
        });
        $writers = $this->createStub(SharedChatRepository::class);
        $writers->method('hasOtherWriter')->willReturn(true);

        return new CancelledTurns(
            $em,
            $limits ?? $this->createStub(RateLimitService::class),
            $this->createStub(MediaCancellationStore::class),
            new NullLogger(),
            ChatOfOnePerson::writers(),
            $shared ? new SharedChats($writers, $this->createStub(ShareRepository::class), $this->createStub(ChatRepository::class), $this->createStub(WriterNames::class), $this->createStub(ProjectSharedChats::class)) : ChatOfOnePerson::shared(),
            ChatOfOnePerson::turns(),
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
