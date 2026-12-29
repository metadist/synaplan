<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Research\Run;

use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Service\Research\Run\ResearchChatGate;
use App\Service\Research\Run\ResearchRejected;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * No research starts in a chat several people write in, for its owner
 * neither. The gate says nothing about a chat of somebody else, so nobody
 * learns from it that the chat is there.
 */
final class ResearchChatGateTest extends TestCase
{
    private const OWNER = 7;
    private const CHAT = 5;

    public function testTheOwnerStartsNoneWhereOthersWrite(): void
    {
        foreach ([self::CHAT, (string) self::CHAT] as $named) {
            try {
                $this->gate(shared: true)->check($this->user(self::OWNER), $named);
                self::fail('A research started in a chat several people write in.');
            } catch (ResearchRejected $refused) {
                self::assertSame([400, 'chat_id'], [$refused->status, $refused->field]);
                self::assertStringContainsString('Several people write in this chat', $refused->getMessage());
            }
        }
    }

    #[DataProvider('everythingElse')]
    public function testEverythingElseIsForTheStartToDecide(bool $shared, int $userId, mixed $named): void
    {
        $this->expectNotToPerformAssertions();

        $this->gate($shared)->check($this->user($userId), $named);
    }

    /** @return iterable<string, array{bool, int, mixed}> */
    public static function everythingElse(): iterable
    {
        yield 'a chat of one person' => [false, self::OWNER, self::CHAT];
        yield 'somebody else names the shared chat' => [true, 9, self::CHAT];
        yield 'no chat' => [true, self::OWNER, null];
        yield 'a chat that is gone' => [true, self::OWNER, 404];
        yield 'something that is no chat id' => [true, self::OWNER, ['5']];
    }

    private function gate(bool $shared): ResearchChatGate
    {
        $chat = (new Chat())->setUserId(self::OWNER);
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, self::CHAT);
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturnCallback(static fn (int $id): ?Chat => self::CHAT === $id ? $chat : null);

        return new ResearchChatGate($chats, $shared ? ChatOfOnePerson::joinedByOthers() : ChatOfOnePerson::shared());
    }

    private function user(int $id): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }
}
