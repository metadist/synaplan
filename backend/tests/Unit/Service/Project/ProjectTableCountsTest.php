<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\File;
use App\Repository\FileRepository;
use App\Service\Project\ProjectTableCounts;
use App\Service\Project\Table\TableCounter;
use App\Service\Project\Table\TableFileCounts;
use App\Service\Project\Table\TableTextReader;
use PHPUnit\Framework\TestCase;

/**
 * A model that reads 400 rows does not count them exactly, even when it
 * sees every row. So the server counts the tables of a project that the
 * search found, over the whole stored file, and hands the chat the numbers.
 */
final class ProjectTableCountsTest extends TestCase
{
    private const FOLDER = 'project:41d9962d-4de0-4e8c-9914-073a77497786';
    private const OWNER = 7;
    private const TABLE = "Name,Status,Food\nAnna,yes,Fish\nBen,yes,Vegan\nClara,no,Vegan\nDavid,yes,Vegan";

    public function testATableTheSearchFoundIsCountedOverTheWholeFile(): void
    {
        $block = $this->counts([$this->file(12, 'guests.csv', self::TABLE)])->block([self::OWNER], self::FOLDER, [$this->piece(12, 'Ben,yes,Vegan')]);

        self::assertStringStartsWith("\n\n".ProjectTableCounts::HEADING."\n", $block);
        self::assertStringContainsString("### guests.csv\n4 rows. Columns: Name, Status, Food\n", $block);
        self::assertStringContainsString('- Status: yes 3 · no 1', $block);
        self::assertStringContainsString('- Status and Food: yes + Vegan 2 · no + Vegan 1 · yes + Fish 1', $block);
        self::assertStringEndsWith(ProjectTableCounts::RULE."\n", $block);
    }

    public function testEverySheetOfASpreadsheetIsNamed(): void
    {
        $text = "## Guests\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Name | Status |\n| 2 | Anna | yes |\n| 3 | Ben | no |\n\n"
            ."## Budget\n\n|   | A | B |\n| --- | --- | --- |\n| 1 | Item | Cost |\n| 2 | Cake | 80 |\n| 3 | Room | 400 |";

        $block = $this->counts([$this->file(12, 'party.xlsx', $text)])->block([self::OWNER], self::FOLDER, [$this->piece(12, 'Cake')]);

        self::assertStringContainsString("### party.xlsx, sheet Guests\n2 rows.", $block);
        self::assertStringContainsString("### party.xlsx, sheet Budget\n2 rows.", $block);
        self::assertStringContainsString('- Cost: sum 480', $block);
    }

    public function testNoTableMeansNoBlock(): void
    {
        $counts = $this->counts([$this->file(12, 'mail.eml', "Dear Anna,\nthe party is on Friday, at eight.\nSee you, Ben")]);

        self::assertSame('', $counts->block([self::OWNER], self::FOLDER, [$this->piece(12, 'the party is on Friday')]));
        self::assertSame('', $counts->block([self::OWNER], self::FOLDER, []));
    }

    public function testOutsideAProjectNothingIsRead(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->expects($this->never())->method('findByUserAndIds');
        $counts = new ProjectTableCounts($files, new TableFileCounts(new TableTextReader(), new TableCounter()));

        self::assertSame('', $counts->block([self::OWNER], 'DEFAULT', [$this->piece(12, 'Ben,yes,Vegan', 0.5, 'DEFAULT')]));
        self::assertSame('', $counts->block([self::OWNER], null, [$this->piece(12, 'Ben,yes,Vegan')]));
    }

    public function testATableOfAnotherFolderOrPersonIsNeverCounted(): void
    {
        $elsewhere = $this->file(12, 'guests.csv', self::TABLE, 'project:b1cc6fb1-473f-4b1c-aa87-3396fac08125');
        $shared = ['owner_id' => 99, 'shared' => true] + $this->piece(13, 'Ben,yes,Vegan');

        self::assertSame('', $this->counts([$elsewhere])->block([self::OWNER], self::FOLDER, [$this->piece(12, 'Ben,yes,Vegan')]));

        $files = $this->createMock(FileRepository::class);
        $files->expects($this->never())->method('findByUserAndIds');
        self::assertSame('', (new ProjectTableCounts($files, new TableFileCounts(new TableTextReader(), new TableCounter())))->block([self::OWNER], self::FOLDER, [$shared]));
    }

    public function testOnlyTheBestFoundTablesAreCounted(): void
    {
        $files = [];
        $pieces = [];
        for ($i = 1; $i <= ProjectTableCounts::MAX_FILES + 1; ++$i) {
            $files[] = $this->file($i, 'list-'.$i.'.csv', self::TABLE);
            $pieces[] = $this->piece($i, 'Ben,yes,Vegan', $i / 100);
        }

        $block = $this->counts($files)->block([self::OWNER], self::FOLDER, $pieces);

        self::assertStringNotContainsString('### list-1.csv', $block, 'the weakest find is left out');
        self::assertSame(ProjectTableCounts::MAX_FILES, substr_count($block, '### list-'));
    }

    /** @param list<File> $found */
    private function counts(array $found): ProjectTableCounts
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('findByUserAndIds')->willReturn($found);

        return new ProjectTableCounts($files, new TableFileCounts(new TableTextReader(), new TableCounter()));
    }

    private function file(int $id, string $name, string $text, string $folder = self::FOLDER): File
    {
        $file = (new File())->setUserId(self::OWNER)->setFileName($name)->setFileText($text)->setGroupKey($folder);
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, $id);

        return $file;
    }

    /** @return array<string, mixed> */
    private function piece(int $fileId, string $text, float $score = 0.5, string $folder = self::FOLDER): array
    {
        return [
            'chunk_id' => 'c-'.$fileId,
            'file_id' => $fileId,
            'chunk_text' => $text,
            'start_line' => 0,
            'end_line' => 1,
            'group_key' => $folder,
            'score' => $score,
            'file_name' => 'guests.csv',
            'owner_id' => self::OWNER,
            'shared' => false,
        ];
    }
}
