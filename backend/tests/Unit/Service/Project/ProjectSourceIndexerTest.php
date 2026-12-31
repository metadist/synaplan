<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\File\FileFailure;
use App\Service\File\FileStorageService;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexOutcome;
use App\Service\Project\ProjectSourceIndexer;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A row that failed keeps why, as a code the page says in the language of
 * the person ({@see FileFailure}), beside the words of whoever failed.
 */
final class ProjectSourceIndexerTest extends TestCase
{
    public function testATextThatCannotBeStoredSaysSo(): void
    {
        $file = $this->link();
        $storage = $this->createStub(FileStorageService::class);
        $storage->method('storeRawContent')->willReturn(['success' => false, 'path' => '', 'size' => 0, 'mime' => '', 'error' => 'Failed to write file']);

        $this->indexer($storage)->index($file, new User(), $this->project(), 'Body', 'Title');

        $this->assertFailed($file, FileFailure::NOT_SAVED, 'Failed to write file');
    }

    /** The second reason counts: the page could be read this time. */
    public function testATextThatCannotBeIndexedDropsTheReasonOfTheReadBefore(): void
    {
        $file = $this->link()->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::PAGE_LOGIN);

        $this->indexer($this->storageThatWorks(), $this->indexing(IndexOutcome::failed('project:u-1')))->index($file, new User(), $this->project(), 'Body', 'Title');

        self::assertSame(FileFailure::NOT_SAVED, $file->getFailure());
        self::assertSame('Body', $file->getFileText(), 'the text is there to be indexed again');
    }

    public function testATextThatIsIndexedHasNoReasonLeft(): void
    {
        $file = $this->link()->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::PAGE_LOGIN);

        $this->indexer($this->storageThatWorks(), $this->indexing(IndexOutcome::done(1, 'project:u-1', 'mariadb')))->index($file, new User(), $this->project(), 'Body', 'Title');

        self::assertSame(File::VECTOR_STATE_VECTORIZED, $file->getVectorState());
        self::assertNull($file->getFailure());
    }

    public function testAFileKeepsTheReasonItsReaderHasGiven(): void
    {
        $file = $this->link()->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::NO_SPEECH);

        $this->indexer($this->storageThatWorks())->fail($file, 'Nothing was said');

        $this->assertFailed($file, FileFailure::NO_SPEECH, 'Nothing was said');
    }

    public function testATextInTheIndexOfWhichAPartIsMissingIsNotReplacedByAReason(): void
    {
        $file = $this->link()->setFileText('The whole text');

        $this->indexer($this->storageThatWorks())->failRead($file, ['success' => false, 'error' => 'x', 'errorType' => 'vectorization_failed']);
        $this->indexer($this->storageThatWorks())->failRead($file, ['success' => false, 'error' => 'x', 'errorType' => 'already_reading']);

        self::assertSame('The whole text', $file->getFileText());
    }

    /** The indexer leaves the state on the file itself. */
    private function indexing(IndexOutcome $outcome): FileIndexer
    {
        $indexer = $this->createStub(FileIndexer::class);
        $indexer->method('index')->willReturnCallback(static function (File $file) use ($outcome): IndexOutcome {
            $outcome->success ? $file->markVectorized() : $file->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::NOT_SAVED);

            return $outcome;
        });

        return $indexer;
    }

    private function assertFailed(File $file, string $code, string $reason): void
    {
        self::assertSame(File::VECTOR_STATE_FAILED, $file->getVectorState());
        self::assertSame($code, $file->getFailure());
        self::assertSame($reason, $file->getFileText());
    }

    private function indexer(FileStorageService $storage, ?FileIndexer $indexer = null): ProjectSourceIndexer
    {
        return new ProjectSourceIndexer(
            $storage,
            $indexer ?? $this->createStub(FileIndexer::class),
            $this->createStub(VectorStorageFacade::class),
            $this->createStub(StorageQuotaService::class),
            $this->createStub(RateLimitService::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(UserRepository::class),
        );
    }

    private function storageThatWorks(): FileStorageService
    {
        $storage = $this->createStub(FileStorageService::class);
        $storage->method('storeRawContent')->willReturn(['success' => true, 'path' => '7/a.txt', 'size' => 4, 'mime' => 'text/plain', 'error' => null]);

        return $storage;
    }

    private function project(): Project
    {
        return new Project(7, 'Flat', 'u-1', 'project:u-1');
    }

    private function link(): File
    {
        return (new File())->setUserId(7)->setFileType('txt');
    }
}
