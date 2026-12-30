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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The Library names each folder after its owner: the file list rows and the
 * folder list both carry a label next to the key (UX polish plan, D13).
 */
final class FileListServiceFolderLabelsTest extends TestCase
{
    public function testEachRowCarriesItsFoldersLabel(): void
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('findByUserPaginated')->willReturn(['files' => [
            $this->file(1, 'TASKPROMPT:w_3f9a1c2b7d4e5f'),
            $this->file(2, 'Contracts'),
            $this->file(3, '0'),
            $this->file(4, null),
        ], 'total' => 4]);

        $rows = $this->service($files, $this->vectors([]))->buildListing(9, null, 0, 20, [])['files'];

        self::assertSame(
            [
                ['TASKPROMPT:w_3f9a1c2b7d4e5f', 'Support widget'],
                ['Contracts', 'Contracts'],
                ['0', '0'],
                [null, null],
            ],
            array_map(static fn (array $row): array => [$row['group_key'], $row['group_label']], $rows),
        );
    }

    public function testFoldersCarryTheirLabelsAndVectorOnlyFoldersJoinWithoutAFilter(): void
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('getGroupCountsByUser')->willReturn(['TASKPROMPT:w_3f9a1c2b7d4e5f' => 1, 'Contracts' => 2]);
        $vectors = $this->vectors([
            5 => ['chunks' => 3, 'groupKey' => 'WIDGET:wdg_ab12'],
            6 => ['chunks' => 1, 'groupKey' => 'DEFAULT'],
        ]);

        $groups = $this->service($files, $vectors)->buildGroups(9, []);

        self::assertSame([
            ['name' => 'Contracts', 'label' => 'Contracts', 'count' => 2],
            ['name' => 'TASKPROMPT:w_3f9a1c2b7d4e5f', 'label' => 'Support widget', 'count' => 1],
            ['name' => 'WIDGET:wdg_ab12', 'label' => 'Support widget', 'count' => 1],
        ], $groups);
    }

    public function testAFilteredFolderListLeavesVectorOnlyFoldersOut(): void
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('getGroupCountsByUser')->willReturn(['Contracts' => 1]);
        $vectors = $this->createMock(VectorStorageFacade::class);
        $vectors->expects(self::never())->method('getFilesWithChunks');

        $groups = $this->service($files, $vectors)->buildGroups(9, ['search' => 'offer']);

        self::assertSame([['name' => 'Contracts', 'label' => 'Contracts', 'count' => 1]], $groups);
    }

    private function file(int $id, ?string $groupKey): File
    {
        $file = new File();
        $file->setGroupKey($groupKey);
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, $id);

        return $file;
    }

    /**
     * @param array<int, array{chunks: int, groupKey: string|null}> $chunks
     */
    private function vectors(array $chunks): VectorStorageFacade
    {
        $vectors = $this->createStub(VectorStorageFacade::class);
        $vectors->method('getFilesWithChunks')->willReturn($chunks);

        return $vectors;
    }

    private function service(FileRepository $files, VectorStorageFacade $vectors): FileListService
    {
        $widgets = $this->createStub(WidgetRepository::class);
        $widgets->method('findNamesByTaskPromptTopics')->willReturn(['w_3f9a1c2b7d4e5f' => 'Support widget']);
        $widgets->method('findNamesByWidgetIds')->willReturn(['wdg_ab12' => 'Support widget']);

        return new FileListService(
            $files,
            $this->createStub(MessageRepository::class),
            $vectors,
            $this->createStub(LoggerInterface::class),
            new KnowledgeFolderLabels(
                $this->createStub(AgentRepository::class),
                $widgets,
                $this->createStub(PromptRepository::class),
            ),
            new FileListRowQuery($this->createStub(Connection::class)),
        );
    }
}
