<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\RAG;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\FileRepository;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Project\ProjectTableCounts;
use App\Service\Project\ProjectWholeFiles;
use App\Service\Project\Table\TableCounter;
use App\Service\Project\Table\TableFileCounts;
use App\Service\Project\Table\TableTextReader;
use App\Service\RAG\ChatKnowledgeContextLoader;
use App\Service\RAG\VectorSearchService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The guest list of the walk: the search hands a project chat two of the
 * three pieces of a table, and the answer counted the rows it saw. The chat
 * gets the table whole, with every row once.
 */
final class ChatKnowledgeProjectWholeFileTest extends TestCase
{
    private const FOLDER = 'project:41d9962d-4de0-4e8c-9914-073a77497786';
    private const TABLE = "Name,Status\nAnna,yes\nBen,no\nClara,yes\nDavid,yes\nEva,yes";

    public function testAProjectChatGetsTheTableWholeWhenTheSearchFoundOnlyPieces(): void
    {
        $knowledge = $this->load(self::FOLDER);

        self::assertStringContainsString("guests.csv (the whole file)\n".self::TABLE."\n", $knowledge['context']);
        self::assertSame(1, substr_count($knowledge['context'], 'Clara,yes'), 'the overlap of two pieces is not counted twice');
        self::assertStringContainsString('Eva,yes', $knowledge['context'], 'the row no piece carried is there');
        self::assertCount(1, $knowledge['sources']);
        self::assertSame(12, $knowledge['sources'][0]['fileId']);
        self::assertSame('c-1', $knowledge['sources'][0]['chunkId']);
    }

    public function testAProjectChatGetsTheServersCountOfTheTable(): void
    {
        $knowledge = $this->load(self::FOLDER);

        self::assertStringContainsString(ProjectTableCounts::HEADING, $knowledge['context']);
        self::assertStringContainsString("### guests.csv\n5 rows. Columns: Name, Status\n- Status: yes 4 · no 1\n", $knowledge['context']);
    }

    public function testALibraryFolderOutsideAProjectKeepsItsPieces(): void
    {
        $knowledge = $this->load('DEFAULT');

        self::assertStringNotContainsString(ProjectTableCounts::HEADING, $knowledge['context']);

        self::assertStringNotContainsString('the whole file', $knowledge['context']);
        self::assertStringNotContainsString('Eva,yes', $knowledge['context']);
        self::assertCount(2, $knowledge['sources']);
    }

    /** @return array{context: string, sources: list<array<string, mixed>>} */
    private function load(string $folder): array
    {
        $search = $this->createStub(VectorSearchService::class);
        $search->method('semanticSearch')->willReturn([
            $this->piece('c-1', "Name,Status\nAnna,yes\nBen,no\nClara,yes", 0, $folder),
            $this->piece('c-2', "Clara,yes\nDavid,yes", 3, $folder),
        ]);
        $file = (new File())->setUserId(7)->setFileName('guests.csv')->setFileText(self::TABLE)->setGroupKey($folder);
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, 12);
        $files = $this->createStub(FileRepository::class);
        $files->method('findByUserAndIds')->willReturn([$file]);

        $message = (new Message())->setUserId(7)->setText('How many guests said yes?');

        return (new ChatKnowledgeContextLoader($search, new KnowledgeContextFormatter(), new NullLogger(), null, new ProjectWholeFiles($files), new ProjectTableCounts($files, new TableFileCounts(new TableTextReader(), new TableCounter()))))
            ->loadForStream($message, 'general', $folder, 20, 0.2, null, true, false, static fn (): ?array => null, new PerfTimer(), null);
    }

    /** @return array<string, mixed> */
    private function piece(string $chunkId, string $text, int $startLine, string $folder): array
    {
        return [
            'chunk_id' => $chunkId,
            'file_id' => 12,
            'chunk_text' => $text,
            'start_line' => $startLine,
            'end_line' => $startLine + 3,
            'group_key' => $folder,
            'score' => 0.5,
            'file_name' => 'guests.csv',
            'owner_id' => 7,
            'owner_name' => null,
            'shared' => false,
        ];
    }
}
