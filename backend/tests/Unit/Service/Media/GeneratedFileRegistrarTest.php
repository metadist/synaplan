<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Entity\File;
use App\Repository\FileRepository;
use App\Service\Media\GeneratedFileRegistrar;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

final class GeneratedFileRegistrarTest extends TestCase
{
    private string $uploadDir;
    private FileRepository&MockObject $files;

    protected function setUp(): void
    {
        $this->uploadDir = sys_get_temp_dir().'/registrar_test_'.bin2hex(random_bytes(4));
        mkdir($this->uploadDir, 0777, true);
        $this->files = $this->createMock(FileRepository::class);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->uploadDir.'/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->uploadDir);
    }

    private function registrar(): GeneratedFileRegistrar
    {
        return new GeneratedFileRegistrar($this->files, new NullLogger(), $this->uploadDir);
    }

    public function testAMadeNameIsLookedUpAndStoredWhileTheUsersNameLockIsHeld(): void
    {
        $locks = new LockFactory(new InMemoryStore());
        $key = GeneratedFileRegistrar::NAME_LOCK_PREFIX.'1';
        $heldBySomeoneElse = static fn (): bool => !$locks->createLock($key)->acquire();

        $heldAt = [];
        $this->files->method('findOneBy')->willReturnCallback(static function (array $criteria) use (&$heldAt, $heldBySomeoneElse): ?File {
            if (isset($criteria['fileName'])) {
                $heldAt[] = 'lookup:'.($heldBySomeoneElse() ? 'held' : 'free');
            }

            return null;
        });
        $this->files->method('save')->willReturnCallback(static function () use (&$heldAt, $heldBySomeoneElse): void {
            $heldAt[] = 'save:'.($heldBySomeoneElse() ? 'held' : 'free');
        });

        $registrar = new GeneratedFileRegistrar($this->files, new NullLogger(), $this->uploadDir, locks: $locks);
        $file = $registrar->register(1, 'media_1_openai_1797343145.png', 'image');

        self::assertInstanceOf(File::class, $file);
        self::assertSame(['lookup:held', 'save:held'], $heldAt, 'a second generation cannot find the same name free in between');
        self::assertFalse($heldBySomeoneElse(), 'the next generation of this user can name its file');
    }

    public function testANameTheFileWasGivenNeedsNoLock(): void
    {
        $store = $this->createMock(PersistingStoreInterface::class);
        $store->expects(self::never())->method('save');
        file_put_contents($this->uploadDir.'/voice_123.mp3', 'mp3-bytes');

        $registrar = new GeneratedFileRegistrar($this->files, new NullLogger(), $this->uploadDir, locks: new LockFactory($store));

        self::assertSame('voice_123.mp3', $registrar->register(42, 'voice_123.mp3', 'audio')?->getFileName());
    }

    public function testALockStoreThatCannotBeReachedDoesNotCostTheFile(): void
    {
        $store = $this->createMock(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new \RuntimeException('lock store down'));
        $store->method('delete')->willThrowException(new \RuntimeException('lock store down'));
        $this->files->expects(self::once())->method('save')->with(self::isInstanceOf(File::class));

        $registrar = new GeneratedFileRegistrar($this->files, new NullLogger(), $this->uploadDir, locks: new LockFactory($store));
        $file = $registrar->register(1, 'media_1_openai_1797343145.png', 'image');

        self::assertInstanceOf(File::class, $file);
        self::assertStringStartsWith('image_', $file->getFileName());
    }

    public function testRegistersFileOnDiskWithMetadata(): void
    {
        file_put_contents($this->uploadDir.'/voice_123.mp3', 'mp3-bytes');

        $this->files->expects(self::once())->method('save')->with(self::isInstanceOf(File::class));

        $file = $this->registrar()->register(42, 'voice_123.mp3', 'audio');

        self::assertInstanceOf(File::class, $file);
        self::assertSame(42, $file->getUserId());
        self::assertSame('voice_123.mp3', $file->getFilePath());
        self::assertSame('voice_123.mp3', $file->getFileName());
        self::assertSame('audio', $file->getFileType());
        self::assertSame(strlen('mp3-bytes'), $file->getFileSize());
        self::assertSame('audio/mpeg', $file->getFileMime());
        self::assertSame('generated', $file->getStatus());
    }

    public function testAMachineNameIsShownAsWhatTheFileIsSoTheLinkTokenNeverShows(): void
    {
        $speech = $this->registrar()->register(1, 'tts_0ea4859acb77e29c6c6a1fadd270ef2e.wav', 'audio');
        $image = $this->registrar()->register(1, 'media_1_openai_1797343145.png', 'image');
        $video = $this->registrar()->register(1, '1/000/00001/2026/12/media_1_google_1797342667.mp4', 'video');

        self::assertInstanceOf(File::class, $speech);
        self::assertMatchesRegularExpression('/^speech_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.wav$/', $speech->getFileName());
        self::assertSame('tts_0ea4859acb77e29c6c6a1fadd270ef2e.wav', $speech->getFilePath());
        self::assertInstanceOf(File::class, $image);
        self::assertStringStartsWith('image_', $image->getFileName());
        self::assertInstanceOf(File::class, $video);
        self::assertStringStartsWith('video_', $video->getFileName());
        self::assertSame('Offer.docx', GeneratedFileRegistrar::shownName('Offer.docx', 'document', 'docx'));
        self::assertSame('image_2026-12-16_10-11-12.png', GeneratedFileRegistrar::shownName('media_1_openai_1797343145_9f3a1c7e.png', 'image', 'png', mktime(10, 11, 12, 12, 16, 2026) ?: null), 'the random suffix of a stored name never shows');
        self::assertSame('image_2026-12-16_10-11-12.png', GeneratedFileRegistrar::shownName('media_1_openai_1797343145.png', 'image', 'png', mktime(10, 11, 12, 12, 16, 2026) ?: null), 'the name says when the file was made');
    }

    public function testTwoPicturesOfTheSameSecondGetNamesThatDiffer(): void
    {
        file_put_contents($this->uploadDir.'/media_1_openai_1797343145.png', 'png');
        touch($this->uploadDir.'/media_1_openai_1797343145.png', mktime(10, 11, 12, 12, 16, 2026) ?: 0);
        $this->files->method('findOneBy')->willReturnCallback(
            static fn (array $by): ?File => 'image_2026-12-16_10-11-12.png' === ($by['fileName'] ?? null) ? new File() : null,
        );

        $second = $this->registrar()->register(1, 'media_1_openai_1797343145.png', 'image');

        self::assertInstanceOf(File::class, $second);
        self::assertSame('image_2026-12-16_10-11-12_2.png', $second->getFileName());
    }

    public function testTheModelIsOnTheRowBeforeItIsStoredSoTheMarkSignsWithIt(): void
    {
        file_put_contents($this->uploadDir.'/pic.png', 'png');
        $this->files->expects(self::once())->method('save')->willReturnCallback(static function (File $file): void {
            self::assertSame('openai gpt-image-1', $file->getGeneratedModel(), 'the AI mark reads the model when the row is stored');
        });

        $file = $this->registrar()->register(1, 'pic.png', 'image', 5, 'openai', model: 'openai gpt-image-1');

        self::assertNotNull($file);
        self::assertSame('openai', $file->getProvider());
        self::assertNull($this->registrar()->register(1, null, 'image', model: 'x'));
    }

    public function testFallsBackToExtensionWhenTypeEmpty(): void
    {
        file_put_contents($this->uploadDir.'/pic.png', 'png');

        $file = $this->registrar()->register(1, 'pic.png', '');

        self::assertInstanceOf(File::class, $file);
        self::assertSame('png', $file->getFileType());
        self::assertSame('image/png', $file->getFileMime());
    }

    public function testMissingFileOnDiskStillRegistersWithZeroSize(): void
    {
        // Mirrors the StreamController behaviour: a handler may report a path
        // the registrar cannot stat — register anyway so history stays whole.
        $file = $this->registrar()->register(1, 'gone.mp4', 'video');

        self::assertInstanceOf(File::class, $file);
        self::assertSame(0, $file->getFileSize());
        self::assertSame('video/mp4', $file->getFileMime());
    }

    public function testNullOrEmptyPathReturnsNull(): void
    {
        $this->files->expects(self::never())->method('save');

        self::assertNull($this->registrar()->register(1, null, 'audio'));
        self::assertNull($this->registrar()->register(1, '', 'audio'));
    }

    public function testPersistenceFailureReturnsNullInsteadOfThrowing(): void
    {
        $this->files->method('save')->willThrowException(new \RuntimeException('db down'));

        self::assertNull($this->registrar()->register(1, 'voice.mp3', 'audio'));
    }

    public function testStripsServeRoutePrefixToRelativePath(): void
    {
        $file = $this->registrar()->register(7, '/api/v1/files/uploads/41/004/00441/pic.png', 'image');

        self::assertInstanceOf(File::class, $file);
        self::assertSame('41/004/00441/pic.png', $file->getFilePath());
        self::assertSame('pic.png', $file->getFileName());
        self::assertSame('image', $file->getOriginKind());
    }

    public function testStripsAbsolutePublicUrlToRelativePath(): void
    {
        $file = $this->registrar()->register(7, 'https://web.example.com/api/v1/files/uploads/41/pic.jpg', 'image');

        self::assertInstanceOf(File::class, $file);
        self::assertSame('41/pic.jpg', $file->getFilePath());
    }

    public function testSkipsInlinedDataUriPath(): void
    {
        $this->files->expects(self::never())->method('save');

        $dataUri = 'data:image/png;base64,'.str_repeat('A', 5000);
        self::assertNull($this->registrar()->register(1, $dataUri, 'image'));
    }

    public function testSkipsOverlongPath(): void
    {
        $this->files->expects(self::never())->method('save');

        self::assertNull($this->registrar()->register(1, str_repeat('a/', 200).'x.png', 'image'));
    }

    public function testReturnsExistingRowWithoutCreatingDuplicate(): void
    {
        $existing = new File();
        $this->files->expects(self::any())->method('findOneBy')
            ->with(['userId' => 9, 'filePath' => '41/pic.png'])
            ->willReturn($existing);
        $this->files->expects(self::never())->method('save');

        $file = $this->registrar()->register(9, '/api/v1/files/uploads/41/pic.png', 'image');

        self::assertSame($existing, $file);
    }

    public function testStoresSourceTextOnRegister(): void
    {
        $this->files->expects(self::once())->method('save')->with(self::callback(
            static function (File $file): bool {
                return 'Hello poem' === $file->getFileText()
                    && 'audio' === $file->getFileType();
            }
        ));

        $file = $this->registrar()->register(
            42,
            'voice_123.mp3',
            'audio',
            fileText: 'Hello poem',
        );

        self::assertNotNull($file);
        self::assertSame('Hello poem', $file->getFileText());
    }

    public function testBackfillsSourceTextOnExistingRowWithEmptyFileText(): void
    {
        $existing = new File();
        // Default BFILETEXT is '' — leave it so the #1251 backfill path runs.
        $this->files->expects(self::once())->method('findOneBy')->willReturn($existing);
        $this->files->expects(self::once())->method('save')->with($existing);

        $file = $this->registrar()->register(
            9,
            '41/tts.mp3',
            'audio',
            fileText: 'spoken script',
        );

        self::assertSame($existing, $file);
        self::assertSame('spoken script', $existing->getFileText());
    }

    public function testBackfillsMessageIdOnExistingRowWithoutOne(): void
    {
        // A generator (e.g. ChatHandler documents) created the row itself
        // without a message link; a later registration from the reply
        // persistence knows the OUT message and must attach it so the
        // Generated gallery's "Open in chat" works.
        $existing = new File();
        $existing->setFileText('already extracted');
        $this->files->expects(self::once())->method('findOneBy')->willReturn($existing);
        $this->files->expects(self::once())->method('save')->with($existing);

        $file = $this->registrar()->register(9, '41/report.docx', 'document', 555);

        self::assertSame($existing, $file);
        self::assertSame(555, $existing->getMessageId());
    }

    public function testDoesNotOverwriteExistingMessageId(): void
    {
        $existing = new File();
        $existing->setFileText('already extracted');
        $existing->setMessageId(111);
        $this->files->expects(self::once())->method('findOneBy')->willReturn($existing);
        $this->files->expects(self::never())->method('save');

        $file = $this->registrar()->register(9, '41/report.docx', 'document', 555);

        self::assertSame($existing, $file);
        self::assertSame(111, $existing->getMessageId());
    }
}
