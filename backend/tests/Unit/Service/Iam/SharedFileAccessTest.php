<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iam;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Service\Iam\AccessGate;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Permission;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Iam\ResourceKind\KnowledgeFolderKind;
use App\Service\Iam\SharedFileAccess;
use App\Service\Project\Sharing\ProjectFileAccess;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * File reads follow the live share: a copy's shared_file_ref alone opens nothing.
 */
final class SharedFileAccessTest extends TestCase
{
    private const UPLOAD = '09/000/00009/2026/11/media_9_google_1795863842_0a1b2c3d.mp4';

    private AccessGate&MockObject $gate;
    private IamConfig&MockObject $iamConfig;
    private MessageRepository&MockObject $messages;
    private MessageMetaRepository&MockObject $meta;
    private FileRepository&MockObject $files;
    private SharedFileAccess $access;

    protected function setUp(): void
    {
        $this->gate = $this->createMock(AccessGate::class);
        $this->iamConfig = $this->createMock(IamConfig::class);
        $this->messages = $this->createMock(MessageRepository::class);
        $this->meta = $this->createMock(MessageMetaRepository::class);
        $this->files = $this->createMock(FileRepository::class);
        $this->access = new SharedFileAccess(
            $this->gate,
            $this->iamConfig,
            $this->messages,
            $this->meta,
            $this->files,
            $this->createStub(ProjectFileAccess::class),
        );
    }

    public function testOwnerAlwaysReads(): void
    {
        $this->iamConfig->expects(self::never())->method('isSharingEnabled');

        self::assertTrue($this->access->canRead($this->user(9), $this->file(9)));
    }

    public function testSharingOffDeniesForeignFile(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(false);
        $this->gate->expects(self::never())->method('decide');

        self::assertFalse($this->access->canRead($this->user(3), $this->file(9)));
    }

    public function testRefWithoutLiveShareIsDenied(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(true);
        $this->messages->method('findChatIdsByFileId')->willReturn([5]);
        $this->gate->method('decide')->willReturn(false);
        $this->meta->expects(self::never())->method('userHasSharedFileRef');

        self::assertFalse($this->access->canRead($this->user(3), $this->file(9)));
    }

    public function testSharingOffDeniesFolderReadAndEdit(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(false);
        $this->gate->expects(self::never())->method('decide');

        $user = $this->user(3);
        self::assertFalse($this->access->canReadFolder($user, '9:Q3'));
        self::assertFalse($this->access->canEditFolder($user, '9:Q3'));
    }

    public function testFolderReadAndEditFollowTheShare(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(true);
        $user = $this->user(3);
        $this->gate->method('decide')->willReturnCallback(
            static fn (User $actor, string $kind, string $id, Permission $level): bool => $actor === $user
                && KnowledgeFolderKind::KEY === $kind
                && '9:Q3' === $id
                && Permission::Read === $level,
        );

        self::assertTrue($this->access->canReadFolder($user, '9:Q3'));
        self::assertFalse($this->access->canEditFolder($user, '9:Q3'));
    }

    public function testConversationShareReachesFileThroughMessageLink(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(true);
        $this->messages->method('findChatIdsByFileId')->willReturn([5]);
        $this->gate->expects(self::once())
            ->method('decide')
            ->with(self::anything(), ConversationKind::KEY, '5', Permission::Read)
            ->willReturn(true);

        self::assertTrue($this->access->canRead($this->user(3), $this->file(9)));
    }

    public function testSharingOffKeepsASharedUploadClosed(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(false);
        $this->gate->expects(self::never())->method('decide');
        $this->files->expects(self::never())->method('findOneBy');

        self::assertFalse($this->access->uploadIsSharedWith($this->user(3), $this->messageIn(5), self::UPLOAD));
    }

    public function testAnUploadIsSharedThroughTheChatOfItsMessage(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(true);
        $this->files->expects(self::never())->method('findOneBy');
        $this->gate->expects(self::once())
            ->method('decide')
            ->with(self::anything(), ConversationKind::KEY, '5', Permission::Read)
            ->willReturn(true);

        self::assertTrue($this->access->uploadIsSharedWith($this->user(3), $this->messageIn(5), self::UPLOAD));
    }

    public function testAnUploadIsSharedThroughAnyChatThatCarriesItsFile(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(true);
        $this->files->expects(self::once())
            ->method('findOneBy')
            ->with(['filePath' => self::UPLOAD])
            ->willReturn($this->file(9));
        $this->messages->method('findChatIdsByFileId')->willReturn([5, 8]);
        $this->gate->method('decide')->willReturnCallback(
            static fn (User $actor, string $kind, string $id, Permission $level): bool => ConversationKind::KEY === $kind
                && '8' === $id
                && Permission::Read === $level,
        );

        self::assertTrue($this->access->uploadIsSharedWith($this->user(3), $this->messageIn(5), self::UPLOAD));
    }

    public function testAnUploadIsSharedThroughTheFolderThatHoldsItsFile(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(true);
        $this->files->method('findOneBy')->willReturn($this->file(9)->setGroupKey('Q3'));
        $this->messages->method('findChatIdsByFileId')->willReturn([]);
        $this->gate->method('decide')->willReturnCallback(
            static fn (User $actor, string $kind, string $id, Permission $level): bool => KnowledgeFolderKind::KEY === $kind
                && KnowledgeFolderKind::resourceId(9, 'Q3') === $id
                && Permission::Read === $level,
        );

        self::assertTrue($this->access->uploadIsSharedWith($this->user(3), null, self::UPLOAD));
    }

    public function testAnUploadOutsideEveryShareStaysClosed(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(true);
        $this->files->method('findOneBy')->willReturn($this->file(9)->setGroupKey('Q3'));
        $this->messages->method('findChatIdsByFileId')->willReturn([5, 8]);
        $this->gate->method('decide')->willReturn(false);

        self::assertFalse($this->access->uploadIsSharedWith($this->user(3), $this->messageIn(5), self::UPLOAD));
    }

    public function testAnUploadWithoutAChatOrAStoredFileNeverAsksTheGate(): void
    {
        $this->iamConfig->method('isSharingEnabled')->willReturn(true);
        $this->files->method('findOneBy')->willReturn(null);
        $this->gate->expects(self::never())->method('decide');
        $user = $this->user(3);

        self::assertFalse($this->access->uploadIsSharedWith($user, $this->messageIn(null), self::UPLOAD));
        self::assertFalse($this->access->uploadIsSharedWith($user, null, self::UPLOAD));
    }

    private function messageIn(?int $chatId): Message
    {
        return (new Message())->setChatId($chatId);
    }

    private function user(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function file(int $ownerId): File
    {
        $file = (new File())->setUserId($ownerId)->setFileName('one.pdf');
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 42);

        return $file;
    }
}
