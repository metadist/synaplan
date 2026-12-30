<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\File;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\User;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\Project\File\ProjectFileReader;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\ProjectSourceIndexer;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * When the rate limit or the budget stops a unit, that file stays unread;
 * a picture that gives no text is failed with the reason (`04` PJ50, test 4).
 * A file a project chat dropped or made is indexed under the project's
 * folder before it is sorted (`04` PJ51).
 */
final class ProjectFileReaderTest extends TestCase
{
    public function testTheRateLimitLeavesThePictureUnread(): void
    {
        [$picture, $row] = $this->waiting();
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('describeVectorizeAndSort')->willReturn(['success' => false, 'error' => 'Rate limit exceeded', 'errorType' => 'rate_limited']);

        self::assertFalse($this->reader($uploads)->read($this->project(), $picture, $row, new User()));
        self::assertTrue(ProjectSourcePresenter::isUnread($picture, $row));
    }

    public function testTheBudgetStopsThePictureBeforeAnyCall(): void
    {
        [$picture, $row] = $this->waiting();
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::never())->method('describeVectorizeAndSort');

        self::assertFalse($this->reader($uploads, budget: false)->read($this->project(), $picture, $row, new User()));
        self::assertTrue(ProjectSourcePresenter::isUnread($picture, $row));
    }

    public function testAPictureThatGivesNoTextFailsWithTheReason(): void
    {
        [$picture, $row] = $this->waiting();
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('describeVectorizeAndSort')->willReturn(['success' => false, 'error' => 'No text in this picture', 'errorType' => 'empty_content']);
        $indexer = $this->createMock(ProjectSourceIndexer::class);
        $indexer->expects(self::once())->method('failRead')->with($picture, ['success' => false, 'error' => 'No text in this picture', 'errorType' => 'empty_content']);

        self::assertFalse($this->reader($uploads, indexer: $indexer)->read($this->project(), $picture, $row, new User()));
    }

    public function testAReadPictureIsDone(): void
    {
        [$picture, $row] = $this->waiting();
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('describeVectorizeAndSort')->willReturnCallback(static function (File $file): array {
            $file->markVectorized();

            return ['success' => true];
        });

        $reader = $this->reader($uploads);

        self::assertTrue($reader->read($this->project(), $picture, $row, new User()));
        self::assertNotNull($row->getReadQueuedAt(), 'still "Reading…" until the sorter placed it');
        $reader->release($row);
        self::assertNull($row->getReadQueuedAt());
    }

    public function testALargeFileIsNotReadYetWhileAWorkerIndexesTheRest(): void
    {
        [$picture, $row] = $this->waiting();
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('describeVectorizeAndSort')->willReturn(['success' => true, 'pending' => true]);
        $indexer = $this->createMock(ProjectSourceIndexer::class);
        $indexer->expects(self::never())->method('failRead');

        self::assertFalse($this->reader($uploads, indexer: $indexer)->read($this->project(), $picture, $row, new User()));
    }

    public function testAMadeDocumentIsIndexedFromItsOwnTextAndKeepsItsFile(): void
    {
        $document = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('docx')->setSource('generated')->setOriginKind('document')->setFileText('# Handout');
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::never())->method('reVectorize');
        $uploads->expects(self::never())->method('describeVectorizeAndSort');
        $indexer = $this->createMock(ProjectSourceIndexer::class);
        $indexer->expects(self::once())->method('indexStored')->with($document)->willReturn(true);
        $indexer->expects(self::never())->method('fail');

        self::assertTrue($this->reader($uploads, indexer: $indexer)->index($this->project(), $document, self::fromChat(ProjectFile::ORIGIN_MADE), new User()));
    }

    public function testAMadePictureWithoutTextIsReadOnThePersonsBudget(): void
    {
        $picture = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('image')->setSource('generated')->setOriginKind('image')->setStatus('generated');
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::once())->method('describeVectorizeAndSort')->willReturnCallback(static function (File $file): array {
            $file->markVectorized();

            return ['success' => true];
        });

        self::assertTrue($this->reader($uploads)->index($this->project(), $picture, self::fromChat(ProjectFile::ORIGIN_MADE), new User()));

        $stopped = $this->createMock(FileUploadService::class);
        $stopped->expects(self::never())->method('describeVectorizeAndSort');
        $unread = (new File())->setUserId(7)->setFileType('image')->setSource('generated')->setOriginKind('image');
        self::assertFalse($this->reader($stopped, budget: false)->index($this->project(), $unread, self::fromChat(ProjectFile::ORIGIN_MADE), new User()));
    }

    public function testAnAttachmentWithoutTextIsExtractedUnderTheProjectsFolder(): void
    {
        $attachment = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('pdf')->setSource('chat_attachment');
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::once())->method('reVectorize')->with($attachment, self::anything(), 'project:u-1')->willReturnCallback(static function (File $file): array {
            $file->markVectorized();

            return ['success' => true];
        });

        self::assertTrue($this->reader($uploads)->index($this->project(), $attachment, self::fromChat(ProjectFile::ORIGIN_CHAT), new User()));
    }

    public function testAnUploadThatFailedIsNotIndexedBehindThePersonsBack(): void
    {
        $uploads = $this->createMock(FileUploadService::class);
        $uploads->expects(self::never())->method('reVectorize');
        $indexer = $this->createMock(ProjectSourceIndexer::class);
        $indexer->expects(self::never())->method('indexStored');
        $reader = $this->reader($uploads, indexer: $indexer);

        $upload = (new File())->setUserId(7)->setFileType('pdf')->setFileText('Some text');
        self::assertFalse($reader->index($this->project(), $upload, new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7), new User()));

        $failed = (new File())->setUserId(7)->setFileType('pdf')->setFileText('The reason it failed');
        $failed->setVectorState(File::VECTOR_STATE_FAILED);
        self::assertFalse($reader->index($this->project(), $failed, self::fromChat(ProjectFile::ORIGIN_CHAT), new User()));
    }

    private static function fromChat(string $origin): ProjectFile
    {
        return new ProjectFile(0, 0, $origin, 7);
    }

    /**
     * @return array{0: File, 1: ProjectFile}
     */
    private function waiting(): array
    {
        $picture = (new File())->setUserId(7)->setGroupKey('project:u-1')->setFileType('png')->setFilePath('2026/12/a.png')->setStatus('uploaded');

        return [$picture, (new ProjectFile(0, 0, ProjectFile::ORIGIN_UPLOAD, 7))->setReadQueuedAt(time())];
    }

    private function project(): Project
    {
        return new Project(7, 'Flat', 'u-1', 'project:u-1');
    }

    private function reader(FileUploadService $uploads, bool $budget = true, ?ProjectSourceIndexer $indexer = null): ProjectFileReader
    {
        $rates = $this->createStub(RateLimitService::class);
        $rates->method('checkCostBudget')->willReturn(['allowed' => $budget]);
        $storage = $this->createStub(FileStorageService::class);
        $storage->method('getAbsolutePath')->willReturn('/nonexistent/a.png');

        return new ProjectFileReader($uploads, $indexer ?? $this->createStub(ProjectSourceIndexer::class), $rates, $storage, $this->createStub(EntityManagerInterface::class));
    }
}
