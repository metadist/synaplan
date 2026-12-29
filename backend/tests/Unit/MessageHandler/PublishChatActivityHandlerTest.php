<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\Chat;
use App\Message\PublishChatActivity;
use App\MessageHandler\PublishChatActivityHandler;
use App\Realtime\Notifier\ChatAudienceNotifier;
use App\Repository\ChatRepository;
use PHPUnit\Framework\TestCase;

final class PublishChatActivityHandlerTest extends TestCase
{
    public function testItSaysWhatHappenedAndWhoWrote(): void
    {
        self::assertSame(['IN', 12], $this->published(new PublishChatActivity(9, 'IN', 12)));
        self::assertSame(['OUT', null], $this->published(new PublishChatActivity(9)), 'an answer has no author');
    }

    /** A job that was queued before the update knows the chat and nothing else. */
    public function testAJobOfAnOlderVersionStillRuns(): void
    {
        $class = PublishChatActivity::class;
        $property = "\0{$class}\0chatId";
        $old = unserialize(sprintf('O:%d:"%s":1:{s:%d:"%s";i:9;}', \strlen($class), $class, \strlen($property), $property));
        self::assertInstanceOf(PublishChatActivity::class, $old);

        self::assertSame(['OUT', null], $this->published($old));
    }

    /** @return array{0: string, 1: int|null} */
    private function published(PublishChatActivity $job): array
    {
        $chat = $this->createStub(Chat::class);
        $chats = $this->createMock(ChatRepository::class);
        $chats->expects(self::once())->method('find')->with(9)->willReturn($chat);
        $said = ['', 0];
        $audience = $this->createMock(ChatAudienceNotifier::class);
        $audience->expects(self::once())->method('publish')->willReturnCallback(static function (Chat $told, string $direction, ?int $authorId = null) use (&$said, $chat): void {
            self::assertSame($chat, $told);
            $said = [$direction, $authorId];
        });

        (new PublishChatActivityHandler($chats, $audience))($job);

        return $said;
    }
}
