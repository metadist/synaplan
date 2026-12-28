<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\File;
use App\Repository\FileRepository;
use App\Repository\FolderFileQuery;
use App\Service\Document\Persist\DocumentRevisionService;
use App\Service\File\FileGroupDeletionService;
use App\Service\File\FileStorageService;
use App\Service\Iam\KnowledgeFolderShareCleanup;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

final class FileGroupDeletionServiceTest extends TestCase
{
    public function testSweepsVectorChunksWhenNoFilesRemain(): void
    {
        $folder = $this->createMock(FolderFileQuery::class);
        $folder->expects(self::once())
            ->method('ids')
            ->with(1, 'LIST_TEST')
            ->willReturn([]);
        $files = $this->createMock(FileRepository::class);
        $files->expects(self::never())->method('delete');

        $vectors = $this->createMock(VectorStorageFacade::class);
        $vectors->expects(self::never())->method('deleteByFile');
        $vectors->expects(self::never())->method('deleteByFiles');
        $vectors->expects(self::once())
            ->method('deleteByGroupKey')
            ->with(1, 'LIST_TEST')
            ->willReturn(150);

        $cleanup = $this->createMock(KnowledgeFolderShareCleanup::class);
        $cleanup->expects(self::once())->method('forgetIfEmpty')->with(1, 'LIST_TEST');

        $result = $this->service($folder, $files, $vectors, $cleanup)->deleteGroup(1, 'LIST_TEST');

        self::assertSame(['deletedFiles' => 0, 'deletedChunks' => 150], $result);
    }

    public function testDeletesStoredFilesThenSweepsTheGroup(): void
    {
        $file = $this->file(42, '01/000/note.txt');

        $files = $this->createMock(FileRepository::class);
        $files->expects(self::once())->method('findBy')
            ->with(['id' => [42], 'userId' => 1, 'groupKey' => 'LIST_TEST'])
            ->willReturn([$file]);
        $files->expects(self::once())->method('delete')->with($file);

        $storage = $this->createMock(FileStorageService::class);
        $storage->expects(self::once())->method('deleteFile')->with('01/000/note.txt');

        $revisions = $this->createMock(DocumentRevisionService::class);
        $revisions->expects(self::once())->method('deleteForFile')->with($file);

        $vectors = $this->createMock(VectorStorageFacade::class);
        $vectors->expects(self::once())->method('deleteByFiles')->with(1, [42]);
        $vectors->expects(self::once())->method('deleteByGroupKey')->with(1, 'LIST_TEST')->willReturn(4);

        $cleanup = $this->createMock(KnowledgeFolderShareCleanup::class);
        $cleanup->expects(self::once())->method('forgetIfEmpty')->with(1, 'LIST_TEST');

        $result = $this->service($this->folder([42]), $files, $vectors, $cleanup, $storage, $revisions)
            ->deleteGroup(1, 'LIST_TEST');

        self::assertSame(1, $result['deletedFiles']);
        self::assertSame(4, $result['deletedChunks']);
    }

    public function testALargeFolderIsDeletedAFewFilesAtATime(): void
    {
        $ids = range(1, 60);
        $batches = [];
        $files = $this->createMock(FileRepository::class);
        $files->method('findBy')->willReturnCallback(fn (array $where): array => array_map(fn (int $id): File => $this->file($id, $id.'.txt'), $where['id']));
        $files->expects(self::exactly(3))->method('delete')->willReturnCallback(static function (File ...$batch) use (&$batches): void {
            $batches[] = array_map(static fn (File $file): ?int => $file->getId(), $batch);
        });
        $vectors = $this->createMock(VectorStorageFacade::class);
        $vectors->expects(self::exactly(3))->method('deleteByFiles');
        $storage = $this->createMock(FileStorageService::class);
        $storage->expects(self::exactly(60))->method('deleteFile');

        $result = $this->service($this->folder($ids), $files, $vectors, $this->createStub(KnowledgeFolderShareCleanup::class), $storage)
            ->deleteGroup(1, 'LIST_TEST');

        self::assertSame(60, $result['deletedFiles']);
        self::assertSame($ids, array_merge(...$batches));
        self::assertLessThanOrEqual(25, max(array_map(count(...), $batches)));
    }

    public function testTheRowsStayUntilTheStoredBytesAreGone(): void
    {
        $order = [];
        $files = $this->createStub(FileRepository::class);
        $files->method('findBy')->willReturn([$this->file(1, 'a.txt'), $this->file(2, 'b.txt')]);
        $files->method('delete')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'rows';
        });
        $storage = $this->createStub(FileStorageService::class);
        $storage->method('deleteFile')->willReturnCallback(static function (string $path) use (&$order): bool {
            $order[] = $path;

            return true;
        });

        $this->service($this->folder([1, 2]), $files, $this->createStub(VectorStorageFacade::class), $this->createStub(KnowledgeFolderShareCleanup::class), $storage)
            ->deleteGroup(1, 'LIST_TEST');

        self::assertSame(['a.txt', 'b.txt', 'rows'], $order);
    }

    /** @param list<int> $ids */
    private function folder(array $ids): FolderFileQuery
    {
        $folder = $this->createStub(FolderFileQuery::class);
        $folder->method('ids')->willReturn($ids);

        return $folder;
    }

    private function service(
        FolderFileQuery $folder,
        FileRepository $files,
        VectorStorageFacade $vectors,
        KnowledgeFolderShareCleanup $cleanup,
        ?FileStorageService $storage = null,
        ?DocumentRevisionService $revisions = null,
    ): FileGroupDeletionService {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());

        return new FileGroupDeletionService(
            $files,
            $folder,
            $storage ?? $this->createStub(FileStorageService::class),
            $revisions ?? $this->createStub(DocumentRevisionService::class),
            $vectors,
            $cleanup,
            $em,
        );
    }

    private function file(int $id, string $path): File
    {
        $file = (new File())
            ->setUserId(1)
            ->setGroupKey('LIST_TEST')
            ->setFilePath($path);

        $idProperty = new \ReflectionProperty(File::class, 'id');
        $idProperty->setValue($file, $id);

        return $file;
    }
}
