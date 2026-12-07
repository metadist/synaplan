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
        $indexer->expects(self::once())->method('fail')->with($picture, 'No text in this picture');

        self::assertFalse($this->reader($uploads, indexer: $indexer)->read($this->project(), $picture, $row, new User()));
    }

    public function testAReadPictureIsDone(): void
    {
        [$picture, $row] = $this->waiting();
        $uploads = $this->createStub(FileUploadService::class);
        $uploads->method('describeVectorizeAndSort')->willReturn(['success' => true]);

        $reader = $this->reader($uploads);

        self::assertTrue($reader->read($this->project(), $picture, $row, new User()));
        self::assertNotNull($row->getReadQueuedAt(), 'still "Reading…" until the sorter placed it');
        $reader->release($row);
        self::assertNull($row->getReadQueuedAt());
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
