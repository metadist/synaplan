<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Service\Chat\Stream\CancelledTurns;
use App\Service\Media\MediaCancellationStore;
use App\Service\RateLimitService;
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

    private function turns(Message $incoming): CancelledTurns
    {
        $chat = $this->createStub(Chat::class);
        $chat->method('getUserId')->willReturn(self::USER_ID);
        $chat->method('getId')->willReturn(self::CHAT_ID);

        $chats = $this->createStub(EntityRepository::class);
        $chats->method('find')->willReturn($chat);
        $messages = $this->createStub(EntityRepository::class);
        $messages->method('findOneBy')->willReturn($incoming);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => Chat::class === $class ? $chats : $messages,
        );
        $em->method('persist')->willReturnCallback(function (object $row): void {
            $this->persisted[] = $row;
        });

        return new CancelledTurns(
            $em,
            $this->createStub(RateLimitService::class),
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
