<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\ChatRepository;
use App\Service\Project\ProjectMemoryWall;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\TestCase;

/**
 * Gate G24: the one question the wall answers.
 */
final class ProjectMemoryWallTest extends TestCase
{
    private const PLAIN_CHAT = 11;
    private const PROJECT_CHAT = 12;
    private const PROJECT_ID = 5;

    public function testGateG24AMessageOfAProjectChatIsHeld(): void
    {
        self::assertTrue($this->wall()->holds($this->message(self::PROJECT_CHAT)));
        self::assertTrue($this->wall()->holdsChatId(self::PROJECT_CHAT));
    }

    public function testGateG24APlainChatAndAMessageWithoutChatAreNotHeld(): void
    {
        $wall = $this->wall();

        self::assertFalse($wall->holds($this->message(self::PLAIN_CHAT)));
        self::assertFalse($wall->holds($this->message(null)));
        self::assertFalse($wall->holdsChatId(null));
        self::assertFalse($wall->holdsChatId(0));
        self::assertFalse($wall->holdsChatId(999), 'an unknown chat is not a project chat');
        self::assertFalse($wall->holdsChat(null));
    }

    public function testGateG24AMarkedMessageStaysHeldAfterItsChatLeftTheProject(): void
    {
        $message = $this->message(self::PLAIN_CHAT);
        $message->setMeta(MessageMeta::KEY_PROJECT, (string) self::PROJECT_ID);

        self::assertTrue($this->wall()->holds($message));
    }

    public function testGateG24MarkWritesTheProjectIdOnceAndOnlyInAProjectChat(): void
    {
        $wall = $this->wall();
        $inProject = $this->message(self::PROJECT_CHAT);
        $plain = $this->message(self::PLAIN_CHAT);
        $loose = $this->message(null);

        $wall->mark($inProject);
        $wall->mark($inProject);
        $wall->mark($plain);
        $wall->mark($loose);

        self::assertSame((string) self::PROJECT_ID, $inProject->getMeta(MessageMeta::KEY_PROJECT));
        self::assertCount(1, $inProject->getMetadata());
        self::assertNull($plain->getMeta(MessageMeta::KEY_PROJECT));
        self::assertNull($loose->getMeta(MessageMeta::KEY_PROJECT));
    }

    public function testGateG24ACopyCarriesTheMarkOfItsOriginalOrOfTheSourceChat(): void
    {
        $marked = $this->message(self::PLAIN_CHAT);
        $marked->setMeta(MessageMeta::KEY_PROJECT, (string) self::PROJECT_ID);
        $fromMarked = $this->message(self::PLAIN_CHAT);
        $fromProjectChat = $this->message(self::PLAIN_CHAT);
        $fromPlain = $this->message(self::PLAIN_CHAT);

        ProjectMemoryWall::carry($marked, $fromMarked);
        ProjectMemoryWall::carry($this->message(self::PROJECT_CHAT), $fromProjectChat, self::PROJECT_ID);
        ProjectMemoryWall::carry($this->message(self::PLAIN_CHAT), $fromPlain);

        self::assertSame((string) self::PROJECT_ID, $fromMarked->getMeta(MessageMeta::KEY_PROJECT));
        self::assertSame((string) self::PROJECT_ID, $fromProjectChat->getMeta(MessageMeta::KEY_PROJECT));
        self::assertNull($fromPlain->getMeta(MessageMeta::KEY_PROJECT));
    }

    private function wall(): ProjectMemoryWall
    {
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturnCallback(static fn (mixed $id): ?Chat => match ($id) {
            self::PLAIN_CHAT => (new Chat())->setUserId(1),
            self::PROJECT_CHAT => (new Chat())->setUserId(1)->setProjectId(self::PROJECT_ID),
            default => null,
        });

        return new ProjectMemoryWall($chats, ChatOfOnePerson::shared());
    }

    private function message(?int $chatId): Message
    {
        $message = new Message();
        if (null !== $chatId) {
            $message->setChatId($chatId);
        }

        return $message;
    }
}
