<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\WritableChats;
use App\Service\Iam\AccessGate;
use App\Service\Iam\Permission;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Whether work goes on in a chat after somebody came in or was taken out.
 * What was begun alone may have read what is not for the others.
 */
final class ChatWritersTest extends TestCase
{
    private const OWNER = 7;
    private const MEMBER = 9;

    public function testWorkInAChatOfOnePersonGoesOn(): void
    {
        $writers = $this->writers(shared: false, level: null);

        self::assertTrue($writers->mayGoOn($this->chat(), self::OWNER, false));
        self::assertTrue($writers->mayGoOn(null, self::OWNER, false), 'a run without a chat');
        self::assertTrue($writers->mayGoOnWith($this->question(self::OWNER, begunShared: false)));
    }

    #[TestWith([self::OWNER])]
    #[TestWith([self::MEMBER])]
    public function testWorkBegunAloneEndsWhenOthersCameIn(int $person): void
    {
        $writers = $this->writers(shared: true, level: Permission::Edit);

        self::assertFalse($writers->mayGoOn($this->chat(), $person, false));
        self::assertFalse($writers->mayGoOnWith($this->question($person, begunShared: false)));
    }

    #[TestWith([self::OWNER, null, true])]
    #[TestWith([self::MEMBER, Permission::Edit, true])]
    #[TestWith([self::MEMBER, Permission::Use, false])]
    #[TestWith([self::MEMBER, null, false])]
    public function testWorkBegunTogetherGoesOnWhileItsPersonMayWrite(int $person, ?Permission $level, bool $expected): void
    {
        $writers = $this->writers(shared: true, level: $level);

        self::assertSame($expected, $writers->mayGoOn($this->chat(), $person, true));
        self::assertSame($expected, $writers->mayGoOnWith($this->question($person, begunShared: true)));
    }

    #[TestWith([self::OWNER, false])]
    #[TestWith([self::MEMBER, true])]
    public function testWorkOfWhoLeftEndsWhenTheirChatPassesToSomebodyElse(int $person, bool $expected): void
    {
        $writers = $this->writers(shared: false, level: null, newOwner: self::MEMBER);

        self::assertSame($expected, $writers->mayGoOn($this->chat(), $person, true));
    }

    public function testWorkOfADeletedAccountEnds(): void
    {
        self::assertFalse($this->writers(shared: true, level: Permission::Edit)->mayGoOn($this->chat(), 404, true));
    }

    #[TestWith([self::OWNER, 5, null, true])]
    #[TestWith([self::MEMBER, 5, Permission::Read, true])]
    #[TestWith([self::MEMBER, 5, null, false])]
    #[TestWith([404, 5, Permission::Edit, false])]
    #[TestWith([self::MEMBER, null, null, true])]
    #[TestWith([self::MEMBER, 6, null, true])]
    public function testAPersonReadsTheAnswersToThemAsLongAsTheyReadTheChat(int $person, ?int $chat, ?Permission $level, bool $expected): void
    {
        self::assertSame($expected, $this->writers(shared: true, level: $level)->stillReads($person, $chat));
    }

    private function writers(bool $shared, ?Permission $level, int $newOwner = self::OWNER): ChatWriters
    {
        $writable = $this->createStub(WritableChats::class);
        $writable->method('accepts')->willReturn(true);
        $gate = $this->createStub(AccessGate::class);
        $gate->method('highestGranted')->willReturn($level);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(function (int $id): ?User {
            $user = $this->createStub(User::class);
            $user->method('getId')->willReturn($id);

            return 404 === $id ? null : $user;
        });

        $chats = $this->createStub(ChatRepository::class);
        $chats->method('followOwner')->willReturnCallback(static function (Chat $chat) use ($newOwner): void {
            $chat->setUserId($newOwner);
        });
        $chats->method('find')->willReturnCallback(fn (int $id): ?Chat => 5 === $id ? $this->chat() : null);

        return new ChatWriters($writable, $gate, $users, $shared ? ChatOfOnePerson::joinedByOthers() : ChatOfOnePerson::shared(), $chats);
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(self::OWNER);
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, 5);

        return $chat;
    }

    private function question(int $person, bool $begunShared): Message
    {
        $question = (new Message())->setUserId(self::OWNER)->setAuthorId($person)->setChat($this->chat());
        if ($begunShared) {
            $question->setMeta(MessageMeta::KEY_SHARED, '1');
        }

        return $question;
    }
}
