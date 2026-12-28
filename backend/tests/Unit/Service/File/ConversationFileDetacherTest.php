<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Repository\ConversationFileLinkRepository;
use App\Repository\FileRepository;
use App\Repository\SharedChatRepository;
use App\Service\File\ConversationFileDetacher;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ConversationFileDetacherTest extends TestCase
{
    public function testDetachUnlinksTheChatAndKeepsTheFile(): void
    {
        $file = (new File())->setUserId(4)->setFilePath('4/2026/10/contract.pdf')->setMessageId(9);
        $message = (new Message())->setUserId(4)->setChatId(3)->setFilePath('/4/2026/10/contract.pdf')->setFile(1);
        $this->setId($message, 9);
        $message->addFile($file);

        $files = $this->createMock(FileRepository::class);
        $files->expects(self::once())->method('find')->with(15)->willReturn($file);

        $links = $this->createMock(ConversationFileLinkRepository::class);
        $links->expects(self::once())
            ->method('messagesInChatTouchingFile')
            ->with(4, 3, $file)
            ->willReturn([$message]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $em->expects(self::never())->method('remove');

        $detached = (new ConversationFileDetacher($files, $links, $em, $this->createStub(SharedChatRepository::class)))->detach($this->chat(), 4, 15);

        self::assertTrue($detached);
        self::assertFalse($message->getFiles()->contains($file));
        self::assertSame('', $message->getFilePath());
        self::assertSame(0, $message->getFile());
        self::assertNull($file->getMessageId());
        self::assertSame('4/2026/10/contract.pdf', $file->getFilePath());
    }

    public function testDetachDoesNothingWhenTheFileIsNotInTheChat(): void
    {
        $file = (new File())->setUserId(4)->setMessageId(9);

        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);

        $links = $this->createStub(ConversationFileLinkRepository::class);
        $links->method('messagesInChatTouchingFile')->willReturn([]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        $detached = (new ConversationFileDetacher($files, $links, $em, $this->createStub(SharedChatRepository::class)))->detach($this->chat(), 4, 15);

        self::assertFalse($detached);
        self::assertSame(9, $file->getMessageId());
    }

    /** Chat 3 is person 4's, and person 5 writes in it. */
    #[TestWith([4, 4, true], 'the owner their own')]
    #[TestWith([4, 5, true], 'the owner that of somebody who writes there')]
    #[TestWith([4, 6, false], 'the owner that of anybody else')]
    #[TestWith([5, 5, true], 'somebody who writes there their own')]
    #[TestWith([5, 4, false], 'somebody who writes there that of the owner')]
    public function testWhoTakesWhichFileOut(int $person, int $ownerOfTheFile, bool $out): void
    {
        $file = (new File())->setUserId($ownerOfTheFile)->setFilePath('contract.pdf');
        $message = (new Message())->setUserId(4)->setChatId(3)->addFile($file);
        $files = $this->createStub(FileRepository::class);
        $files->method('find')->willReturn($file);
        $links = $this->createStub(ConversationFileLinkRepository::class);
        $links->method('messagesInChatTouchingFile')->willReturn([$message]);
        $writers = $this->createStub(SharedChatRepository::class);
        $writers->method('otherWriters')->willReturn([5]);

        $detached = (new ConversationFileDetacher($files, $links, $this->createStub(EntityManagerInterface::class), $writers))->detach($this->chat(), $person, 15);

        self::assertSame([$out, !$out], [$detached, $message->getFiles()->contains($file)]);
    }

    private function chat(): Chat
    {
        $chat = (new Chat())->setUserId(4);
        (new \ReflectionProperty(Chat::class, 'id'))->setValue($chat, 3);

        return $chat;
    }

    private function setId(Message $message, int $id): void
    {
        $property = new \ReflectionProperty(Message::class, 'id');
        $property->setValue($message, $id);
    }
}
