<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Service\File\FileFailure;
use App\Service\File\FileStorageService;
use App\Service\File\VectorizationService;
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
        $vectors = $this->createStub(VectorizationService::class);
        $vectors->method('vectorizeAndStore')->willReturn(['success' => false, 'error' => 'No embedding model']);

        $this->indexer($this->storageThatWorks(), $vectors)->index($file, new User(), $this->project(), 'Body', 'Title');

        $this->assertFailed($file, FileFailure::NOT_SAVED, 'No embedding model');
    }

    public function testATextThatIsIndexedHasNoReasonLeft(): void
    {
        $file = $this->link()->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::PAGE_LOGIN);
        $vectors = $this->createStub(VectorizationService::class);
        $vectors->method('vectorizeAndStore')->willReturn(['success' => true, 'chunks_created' => 1]);

        $this->indexer($this->storageThatWorks(), $vectors)->index($file, new User(), $this->project(), 'Body', 'Title');

        self::assertSame(File::VECTOR_STATE_VECTORIZED, $file->getVectorState());
        self::assertNull($file->getFailure());
    }

    public function testAFileKeepsTheReasonItsReaderHasGiven(): void
    {
        $file = $this->link()->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::NO_SPEECH);

        $this->indexer($this->storageThatWorks())->fail($file, 'Nothing was said');

        $this->assertFailed($file, FileFailure::NO_SPEECH, 'Nothing was said');
    }

    private function assertFailed(File $file, string $code, string $reason): void
    {
        self::assertSame(File::VECTOR_STATE_FAILED, $file->getVectorState());
        self::assertSame($code, $file->getFailure());
        self::assertSame($reason, $file->getFileText());
    }

    private function indexer(FileStorageService $storage, ?VectorizationService $vectors = null): ProjectSourceIndexer
    {
        return new ProjectSourceIndexer(
            $storage,
            $vectors ?? $this->createStub(VectorizationService::class),
            $this->createStub(VectorStorageFacade::class),
            $this->createStub(StorageQuotaService::class),
            $this->createStub(RateLimitService::class),
            $this->createStub(EntityManagerInterface::class),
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
