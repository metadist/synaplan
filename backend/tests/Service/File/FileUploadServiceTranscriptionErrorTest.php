<?php

declare(strict_types=1);

namespace App\Tests\Service\File;

use App\Entity\File;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Service\File\CloudFileVersion;
use App\Service\File\FileFailure;
use App\Service\File\FileGroupSorter;
use App\Service\File\FileProcessor;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\Index\FileIndexer;
use App\Service\File\UploadOptions;
use App\Service\File\UploadRefusal;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use App\Service\Usage\StorageQuotaService;
use App\Tests\Support\StoredDocumentReadings;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Verifies that FileUploadService marks files whose extract produced no text
 * as status='error' rather than the previous misleading 'vectorized'
 * (async path). Blank PDFs and silent media share that contract.
 *
 * Covers PR #1095 QA review Finding 3.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class FileUploadServiceTranscriptionErrorTest extends TestCase
{
    use StoredDocumentReadings;

    private FileProcessor&MockObject $fileProcessor;
    private EntityManagerInterface&MockObject $em;
    private RateLimitService&MockObject $rateLimitService;
    private FileStorageService&MockObject $storageService;

    protected function setUp(): void
    {
        $this->fileProcessor = $this->createMock(FileProcessor::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->rateLimitService = $this->createMock(RateLimitService::class);
        $this->storageService = $this->createMock(FileStorageService::class);

        $this->rateLimitService
            ->method('checkLimit')
            ->willReturn(['allowed' => true, 'used' => 0, 'limit' => 100]);
    }

    private function makeService(?StorageQuotaService $quota = null, ?FileRepository $files = null): FileUploadService
    {
        return new FileUploadService(
            $this->storageService,
            $this->storedFileText($this->fileProcessor, $this->em),
            $this->createStub(FileIndexer::class),
            $this->createStub(VectorStorageFacade::class),
            $quota ?? $this->createStub(StorageQuotaService::class),
            $this->rateLimitService,
            $this->createStub(FileGroupSorter::class),
            $files ?? $this->createStub(FileRepository::class),
            $this->em,
            new NullLogger(),
        );
    }

    private function makeFileMock(string $type, string $extractedText = ''): File&MockObject
    {
        $file = $this->createMock(File::class);
        $file->method('getStatus')->willReturn('uploaded');
        $file->method('getFileType')->willReturn($type);
        $file->method('getFilePath')->willReturn('user/1/test.'.$type);
        $file->method('getFileText')->willReturn($extractedText);
        $file->method('getId')->willReturn(42);
        $file->method('getGroupKey')->willReturn(null);
        $file->method('getFileName')->willReturn('test.'.$type);

        return $file;
    }

    private function makeUser(): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(1);

        return $user;
    }

    public function testProcessFileReturnsErrorForEmptyMp4Transcript(): void
    {
        $this->fileProcessor
            ->method('extractText')
            ->willReturn(['', ['strategy' => 'audio_api_failed']]);

        $result = $this->makeService()->processFile($this->makeFileMock('mp4'), $this->makeUser());

        $this->assertFalse($result['success']);
        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('Transcription', $result['error']);
    }

    public function testProcessFileReturnsErrorForEmptyMp3Transcript(): void
    {
        $this->fileProcessor
            ->method('extractText')
            ->willReturn(['', ['strategy' => 'audio_api_failed']]);

        $result = $this->makeService()->processFile($this->makeFileMock('mp3', ''), $this->makeUser());

        $this->assertFalse($result['success']);
        $this->assertSame('error', $result['status']);
    }

    public function testProcessFileReturnsErrorForEmptyMovTranscript(): void
    {
        $this->fileProcessor
            ->method('extractText')
            ->willReturn(['', ['strategy' => 'audio_api_failed']]);

        $result = $this->makeService()->processFile($this->makeFileMock('mov', ''), $this->makeUser());

        $this->assertFalse($result['success']);
        $this->assertSame('error', $result['status']);
    }

    public function testProcessFileReExtractsWhenPreviousExtractWasEmpty(): void
    {
        $this->fileProcessor
            ->expects(self::once())
            ->method('extractText')
            ->willReturn(['', ['strategy' => 'rasterize_vision']]);

        $file = $this->createMock(File::class);
        $file->method('getStatus')->willReturn('extracted');
        $file->method('getFileType')->willReturn('pdf');
        $file->method('getFilePath')->willReturn('user/1/scan.pdf');
        $file->method('getFileText')->willReturn('');
        $file->method('getId')->willReturn(90);
        $file->method('getGroupKey')->willReturn(null);
        $file->method('getFileName')->willReturn('scan.pdf');

        $result = $this->makeService()->processFile($file, $this->makeUser());

        $this->assertFalse($result['success']);
        $this->assertSame('error', $result['status']);
    }

    public function testProcessFileErrorsForEmptyPdf(): void
    {
        $this->fileProcessor
            ->method('extractText')
            ->willReturn(['', ['strategy' => 'tika_failed']]);

        // A scanned or unreadable PDF that yielded no text (after Tika + vision)
        // must not pretend to be vectorized — that showed as "Ready for chat".
        $result = $this->makeService()->processFile($this->makeFileMock('pdf', ''), $this->makeUser());

        $this->assertFalse($result['success']);
        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('Unable to extract information', $result['error']);
    }

    /**
     * Synchronous upload (process_level=vectorize): an empty extract must NOT
     * become a batch error — the stored row and its id are returned in `files`
     * with status=error so the client (Desktop) can keep the local source and
     * show the failure on the file. The entity itself is left failed, never
     * vectorized.
     */
    public function testUploadBatchKeepsEmptyExtractInFilesWithErrorStatus(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'scan_');
        self::assertIsString($tmp);
        file_put_contents($tmp, '%PDF-1.4 scan');
        $uploaded = new UploadedFile($tmp, 'Gutschein.pdf', 'application/pdf', null, true);

        $this->storageService
            ->method('storeUploadedFile')
            ->willReturn([
                'success' => true,
                'path' => '01/000/00001/2026/09/Gutschein_1.pdf',
                'extension' => 'pdf',
                'size' => 13,
                'mime' => 'application/pdf',
            ]);

        $persisted = null;
        $this->em
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persisted): void {
                $persisted = $entity;
            });

        $this->fileProcessor
            ->expects(self::once())
            ->method('extractText')
            ->willReturn(['', ['strategy' => 'vision_failed']]);

        try {
            $batch = $this->makeService()->uploadBatch([$uploaded], $this->makeUser(), 'DESKTOP:p1', 'vectorize');
        } finally {
            @unlink($tmp);
        }

        $this->assertTrue($batch['success']);
        $this->assertSame([], $batch['errors']);
        $this->assertCount(1, $batch['files']);

        $row = $batch['files'][0];
        $this->assertArrayHasKey('id', $row);
        $this->assertSame('error', $row['status']);
        $this->assertSame(0, $row['extracted_text_length']);
        $this->assertStringContainsString('Unable to extract information', $row['error']);

        $this->assertInstanceOf(File::class, $persisted);
        $this->assertSame('error', $persisted->getStatus());
        $this->assertSame(File::VECTOR_STATE_FAILED, $persisted->getVectorState());
    }

    /**
     * A reading that breaks on the server leaves a stored row too. It is
     * answered in `files` with status=error, so no client says the file was
     * refused and sends it a second time. What broke is not in the sentence.
     */
    public function testUploadBatchKeepsAFileWhoseReadingBrokeInFilesWithErrorStatus(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'plan_');
        self::assertIsString($tmp);
        file_put_contents($tmp, '%PDF-1.4 plan');
        $uploaded = new UploadedFile($tmp, 'Plan.pdf', 'application/pdf', null, true);

        $this->storageService
            ->method('storeUploadedFile')
            ->willReturn([
                'success' => true,
                'path' => '01/000/00001/2026/12/Plan_1.pdf',
                'extension' => 'pdf',
                'size' => 13,
                'mime' => 'application/pdf',
            ]);
        $this->fileProcessor
            ->method('extractText')
            ->willThrowException(new \RuntimeException('tika down at /srv/uploads/01/000/00001'));

        try {
            $batch = $this->makeService()->uploadBatch([$uploaded], $this->makeUser(), 'DESKTOP:p1', 'vectorize');
        } finally {
            @unlink($tmp);
        }

        $this->assertTrue($batch['success']);
        $this->assertSame([], $batch['errors']);
        $this->assertCount(1, $batch['files']);
        $this->assertSame(['error', 'Unable to extract information from this file.'], [$batch['files'][0]['status'], $batch['files'][0]['error']]);
    }

    /**
     * The upload found the copy of its cloud file, and then somebody changed
     * that one in the office editor. It stays, so nothing is freed for the new one.
     */
    public function testAnUploadBesideAChangedCopyHasToFitOnItsOwn(): void
    {
        $copy = (new File())->setUserId(1)->setSource('nextcloud')->setSourceId('77')->setFileSize(900)->setFilePath('old.pdf');
        $files = $this->createStub(FileRepository::class);
        $files->method('findForOverwrite')->willReturn($copy);
        $this->em->method('refresh')->willReturnCallback(static fn () => CloudFileVersion::detach($copy));
        $this->em->expects(self::never())->method('persist');
        $this->storageService->method('storeUploadedFile')->willReturn(['success' => true, 'path' => 'new.pdf', 'extension' => 'pdf', 'size' => 1000, 'mime' => 'application/pdf']);
        $this->storageService->expects(self::once())->method('deleteFile')->with('new.pdf')->willReturn(true);
        $asked = [];
        $quota = $this->createStub(StorageQuotaService::class);
        $quota->method('checkStorageLimit')->willReturnCallback(static function (User $user, int $size, int $freed = 0) use (&$asked): void {
            unset($user);
            $asked[] = $freed;
            0 === $freed && throw new \RuntimeException('Storage limit exceeded.');
        });
        $tmp = (string) tempnam(sys_get_temp_dir(), 'copy_');

        try {
            $batch = $this->makeService($quota, $files)->uploadBatch([new UploadedFile($tmp, 'Plan.pdf', 'application/pdf', null, true)], $this->makeUser(), null, 'store', new UploadOptions('nextcloud', sourceId: '77', overwrite: true));
        } finally {
            @unlink($tmp);
        }

        self::assertSame([900, 0], $asked);
        self::assertSame([[], UploadRefusal::STORAGE_FULL], [$batch['files'], $batch['errors'][0]['code']]);
        self::assertSame('old.pdf', $copy->getFilePath());
    }

    /** Whoever reads the file after it was changed in the office editor waits for that. */
    public function testAFileThatIsReadToIndexItAgainSaysSo(): void
    {
        $file = (new File())->setUserId(1)->setFilePath('a.docx')->setFileName('a.docx')->setFileType('docx')->setStatus('uploaded')->setFileText('');
        $path = (string) tempnam(sys_get_temp_dir(), 'again_');
        $this->storageService->method('getAbsolutePath')->willReturn($path);
        $status = null;
        $this->fileProcessor->method('extractText')->willReturnCallback(static function () use ($file, &$status): array {
            $status = $file->getStatus();

            return ['', []];
        });

        try {
            $this->makeService()->reVectorize($file, $this->makeUser(), 'offers');
        } finally {
            unlink($path);
        }

        self::assertSame(['extracting', 'error'], [$status, $file->getStatus()]);
    }

    public function testProcessFileMarksErrorWhenExtractThrows(): void
    {
        $this->fileProcessor
            ->method('extractText')
            ->willThrowException(new \RuntimeException('tika down'));

        $file = $this->makeFileMock('pdf');
        $file->expects(self::once())->method('markReadFailed')->with(FileFailure::INTERRUPTED)->willReturnSelf();
        $this->em->expects(self::atLeastOnce())->method('flush');

        $result = $this->makeService()->processFile($file, $this->makeUser());

        $this->assertFalse($result['success']);
        $this->assertSame('error', $result['status']);
        $this->assertSame(FileFailure::INTERRUPTED, $result['code'] ?? null);
        $this->assertSame('Unable to extract information from this file.', $result['error']);
    }
}
