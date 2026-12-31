<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\Document\Tool\DocumentFileAccess;
use App\Service\File\AddressedPictures;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\DocumentImageCatalog;
use App\Service\File\DocumentImageReferenceResolver;
use App\Service\File\PictureByAddress;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class DocumentImageReferenceResolverTest extends TestCase
{
    private string $uploadDir;

    protected function setUp(): void
    {
        $this->uploadDir = sys_get_temp_dir().'/document-images-'.bin2hex(random_bytes(8));
        mkdir($this->uploadDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->uploadDir.'/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->uploadDir);
    }

    public function testConvertsAttachedMarkerToPersistentUserOwnedReference(): void
    {
        file_put_contents($this->uploadDir.'/profile.png', 'image');
        $file = $this->imageFile(42, 7, 'profile.png');

        $message = (new Message())->setUserId(7)->addFile($file);
        $repository = $this->createMock(FileRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['id' => 42, 'userId' => 7])
            ->willReturn($file);

        $result = $this->resolver($repository)
            ->resolve('Before {{IMAGE:attached:1}} after', $message);

        $this->assertSame('Before {{IMAGE:file:42}} after', $result['content']);
        $this->assertSame(realpath($this->uploadDir.'/profile.png'), $result['images']['file:42']);
    }

    /**
     * Issue #1228 follow-up: the model asks for an image the message does not
     * carry. Keeping the marker made the whole document generation fail, so it
     * is dropped and the document is written without the image.
     */
    public function testDropsMarkerWhenTheMessageHasNoMatchingAttachment(): void
    {
        $message = (new Message())->setUserId(7);
        $repository = $this->createMock(FileRepository::class);
        $repository->expects($this->never())->method('findOneBy');

        $result = $this->resolver($repository)
            ->resolve("Application\n\n{{IMAGE:attached:1}}\n\nKind regards", $message);

        $this->assertSame("Application\n\nKind regards", $result['content']);
        $this->assertSame([], $result['images']);
    }

    /**
     * #1382: the model places an image generated earlier in the conversation.
     * It is not attached to the new message — only the catalog told the model
     * its id — and it must still be embedded.
     */
    public function testResolvesAnImageGeneratedEarlierInTheConversation(): void
    {
        file_put_contents($this->uploadDir.'/cat.jpg', 'image');
        $file = $this->imageFile(377, 7, 'cat.jpg');

        $message = (new Message())->setUserId(7);
        $repository = $this->createMock(FileRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['id' => 377, 'userId' => 7])
            ->willReturn($file);

        $result = $this->resolver($repository)
            ->resolve("Application\n\n{{IMAGE:file:377}}\n\nKind regards", $message);

        $this->assertSame("Application\n\n{{IMAGE:file:377}}\n\nKind regards", $result['content']);
        $this->assertSame(realpath($this->uploadDir.'/cat.jpg'), $result['images']['file:377']);
    }

    public function testDropsPersistentMarkerTheUserDoesNotOwn(): void
    {
        $message = (new Message())->setUserId(7);
        $repository = $this->createMock(FileRepository::class);
        $repository->method('findOneBy')->willReturn(null);

        $result = $this->resolver($repository)->resolve('Before {{IMAGE:file:42}} after', $message);

        $this->assertSame('Before  after', $result['content']);
        $this->assertSame([], $result['images']);
    }

    public function testDoesNotResolveAnotherUsersPersistentImage(): void
    {
        $repository = $this->createMock(FileRepository::class);
        $repository->expects($this->once())
            ->method('findOneBy')
            ->with(['id' => 42, 'userId' => 7])
            ->willReturn(null);

        $result = $this->resolver($repository)->resolvePersistent('{{IMAGE:file:42}}', 7);

        $this->assertSame([], $result);
    }

    public function testWhatThePersonTypedOutsideAMessageGoesAlong(): void
    {
        $message = (new Message())->setUserId(7);
        $pictures = AddressedPictures::none();
        $byAddress = $this->createMock(PictureByAddress::class);
        $byAddress->expects(self::once())->method('forTurnOf')->with($message, ['https://example.com/a.png'])->willReturn($pictures);

        self::assertSame($pictures, $this->resolver($this->createStub(FileRepository::class), $byAddress)->resolve('x', $message, ['https://example.com/a.png'])['pictures']);
    }

    private function resolver(FileRepository $repository, ?PictureByAddress $byAddress = null): DocumentImageReferenceResolver
    {
        $catalog = new ConversationFileCatalog($repository, $this->uploadDir);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(static fn (int $id): User => (new User())->setMail('person'.$id.'@example.com'));
        if (null === $byAddress) {
            $byAddress = $this->createStub(PictureByAddress::class);
            $byAddress->method('forTurnOf')->willReturn(AddressedPictures::none());
        }

        return new DocumentImageReferenceResolver(
            $repository,
            new DocumentImageCatalog($catalog),
            new DocumentFileAccess($repository, $users, $catalog, $this->createStub(MessageRepository::class), ChatOfOnePerson::shared()),
            $byAddress,
            new NullLogger(),
        );
    }

    private function imageFile(int $id, int $userId, string $path): File
    {
        $file = (new File())
            ->setUserId($userId)
            ->setFilePath($path)
            ->setFileType('png')
            ->setFileName(basename($path))
            ->setFileSize(5)
            ->setFileMime('image/png')
            ->setFileText('')
            ->setStatus('processed');

        $idProperty = new \ReflectionProperty(File::class, 'id');
        $idProperty->setValue($file, $id);

        return $file;
    }
}
