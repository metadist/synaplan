<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\File;

use App\Entity\File;
use App\Repository\AgentRepository;
use App\Repository\FileListRowQuery;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\PromptRepository;
use App\Repository\WidgetRepository;
use App\Service\File\FileListService;
use App\Service\File\KnowledgeFolderLabels;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A folder may be named "0". PHP treats that string as false, which used to
 * drop the group filter and list every file of the owner.
 */
final class FileListServiceGroupKeyTest extends TestCase
{
    public function testFolderNamedZeroStillScopesTheListing(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->expects(self::once())
            ->method('findByUserPaginated')
            ->with(9, '0', 0, 20, [4], [])
            ->willReturn(['files' => [], 'total' => 0]);

        $vectors = $this->createMock(VectorStorageFacade::class);
        $vectors->expects(self::once())
            ->method('getFileIdsByGroupKey')
            ->with(9, '0')
            ->willReturn([4]);
        $vectors->method('getFilesWithChunks')->willReturn([]);

        $result = $this->service($files, $vectors)->buildListing(9, '0', 0, 20, []);

        self::assertSame(['files' => [], 'total' => 0], $result);
    }

    public function testBlankGroupKeyDoesNotScopeTheListing(): void
    {
        $seen = [];
        $files = $this->createMock(FileRepository::class);
        $files->expects(self::exactly(2))
            ->method('findByUserPaginated')
            ->willReturnCallback(function (int $userId, ?string $groupKey) use (&$seen): array {
                self::assertSame(9, $userId);
                $seen[] = $groupKey;

                return ['files' => [], 'total' => 0];
            });

        $vectors = $this->createMock(VectorStorageFacade::class);
        $vectors->expects(self::never())->method('getFileIdsByGroupKey');
        $vectors->method('getFilesWithChunks')->willReturn([]);

        $service = $this->service($files, $vectors);
        $service->buildListing(9, null, 0, 20, []);
        $service->buildListing(9, '', 0, 20, []);

        self::assertSame([null, ''], $seen);
    }

    /**
     * The row carries why a failed file could not be read, after the
     * fix-on-read sync has run over it.
     */
    public function testAFailedRowSaysWhy(): void
    {
        $file = new File();
        $file->setStatus('error');
        $file->setVectorState(File::VECTOR_STATE_FAILED, 'mail_encrypted');
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 4);
        $files = $this->createStub(FileRepository::class);
        $files->method('findByUserPaginated')->willReturn(['files' => [$file], 'total' => 1]);
        $vectors = $this->createStub(VectorStorageFacade::class);
        $vectors->method('getFilesWithChunks')->willReturn([]);

        $row = $this->service($files, $vectors)->buildListing(9, null, 0, 20, [])['files'][0];

        self::assertSame('failed', $row['vector_state']);
        self::assertSame('mail_encrypted', $row['failure']);
    }

    /** Its source did not change, so the file itself is not stale. */
    #[TestWith(['uploaded', 3, 'stale'])]
    #[TestWith(['uploaded', 0, 'none'])]
    #[TestWith(['extracting', 3, 'stale'], 'a chat reads it at this moment')]
    #[TestWith(['extracting', 0, 'pending'])]
    #[TestWith(['vectorizing', 3, 'pending'])]
    public function testAFileChangedInTheEditorSaysThatTheSearchKnowsAnOlderText(string $status, int $chunks, string $expected): void
    {
        $file = (new File())->setStatus($status)->setVectorState(File::VECTOR_STATE_STALE)->setChunkCount(3);
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 4);
        $files = $this->createStub(FileRepository::class);
        $files->method('findByUserPaginated')->willReturn(['files' => [$file], 'total' => 1]);
        $vectors = $this->createStub(VectorStorageFacade::class);
        $vectors->method('getFilesWithChunks')->willReturn($chunks > 0 ? [4 => ['chunks' => $chunks, 'groupKey' => null]] : []);

        $row = $this->service($files, $vectors)->buildListing(9, null, 0, 20, [])['files'][0];

        self::assertSame($expected, $row['vector_state']);
    }

    /** A search store that does not answer says nothing about the files. */
    public function testAFileKeepsItsStateWhileTheSearchStoreIsDown(): void
    {
        $file = (new File())->setStatus('uploaded')->setVectorState(File::VECTOR_STATE_STALE)->setChunkCount(3);
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 4);
        $files = $this->createStub(FileRepository::class);
        $files->method('findByUserPaginated')->willReturn(['files' => [$file], 'total' => 1]);
        $vectors = $this->createStub(VectorStorageFacade::class);
        $vectors->method('getFilesWithChunks')->willThrowException(new \RuntimeException('no connection'));

        $row = $this->service($files, $vectors)->buildListing(9, null, 0, 20, [])['files'][0];

        self::assertSame([File::VECTOR_STATE_STALE, File::VECTOR_STATE_STALE, 3], [$row['vector_state'], $file->getVectorState(), $file->getChunkCount()]);
        self::assertSame([3, true], [$row['chunk_count'], $row['is_vectorized']]);
    }

    private function service(FileRepository $files, VectorStorageFacade $vectors): FileListService
    {
        return new FileListService(
            $files,
            $this->createStub(MessageRepository::class),
            $vectors,
            $this->createStub(LoggerInterface::class),
            new KnowledgeFolderLabels(
                $this->createStub(AgentRepository::class),
                $this->createStub(WidgetRepository::class),
                $this->createStub(PromptRepository::class),
            ),
            new FileListRowQuery($this->createStub(Connection::class)),
        );
    }
}
