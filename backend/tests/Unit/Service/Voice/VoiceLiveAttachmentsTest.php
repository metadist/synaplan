<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Service\Voice\VoiceLiveAttachments;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class VoiceLiveAttachmentsTest extends TestCase
{
    public function testOnlyFilesOfTheCallerAreAttached(): void
    {
        $own = (new File())->setUserId(4)->setSource('chat_attachment')->setEphemeral(true);
        $files = $this->createMock(FileRepository::class);
        // The repository is asked for this person's files only, so an id of
        // somebody else's file comes back as nothing.
        $files->expects($this->once())->method('findByUserAndIds')->with(4, [12, 99])->willReturn([$own]);
        $files->expects($this->once())->method('flush');

        $message = new Message();
        $attached = (new VoiceLiveAttachments($files, new NullLogger()))->attach($message, $this->user(), [12, 99], false);

        self::assertSame(1, $attached);
        self::assertSame([$own], $message->getFiles()->toArray());
        self::assertSame(1, $message->getFile());
        self::assertFalse($own->isEphemeral());
    }

    public function testAnIncognitoCallKeepsTheFileStagedAndWritesNothing(): void
    {
        $own = (new File())->setUserId(4)->setSource('chat_attachment')->setEphemeral(true);
        $files = $this->createMock(FileRepository::class);
        $files->method('findByUserAndIds')->willReturn([$own]);
        $files->expects($this->never())->method('flush');

        $message = new Message();
        (new VoiceLiveAttachments($files, new NullLogger()))->attach($message, $this->user(), [12], true);

        self::assertCount(1, $message->getFiles());
        self::assertTrue($own->isEphemeral());
    }

    public function testWithoutFilesTheLibraryIsNotAsked(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->expects($this->never())->method('findByUserAndIds');
        $files->expects($this->never())->method('flush');

        self::assertSame(0, (new VoiceLiveAttachments($files, new NullLogger()))->attach(new Message(), $this->user(), [], false));
    }

    public function testFilesThatAreNotTheCallersLeaveTheMessageUntouched(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->method('findByUserAndIds')->willReturn([]);
        $files->expects($this->never())->method('flush');

        $message = new Message();
        self::assertSame(0, (new VoiceLiveAttachments($files, new NullLogger()))->attach($message, $this->user(), [99], false));
        self::assertCount(0, $message->getFiles());
    }

    private function user(): User
    {
        $user = (new User())->setMail('ada@synaplan.internal');
        (new \ReflectionProperty($user, 'id'))->setValue($user, 4);

        return $user;
    }
}
