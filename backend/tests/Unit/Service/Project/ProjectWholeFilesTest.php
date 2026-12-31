<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\File;
use App\Repository\FileRepository;
use App\Service\Project\ProjectWholeFiles;
use PHPUnit\Framework\TestCase;

/**
 * A chat in a project gets a short file whole, not in the pieces the search
 * found: a count over a table needs every row, once. A file that is too long
 * stays in pieces, and each piece says that it is one.
 */
final class ProjectWholeFilesTest extends TestCase
{
    private const FOLDER = 'project:41d9962d-4de0-4e8c-9914-073a77497786';
    private const OTHER_FOLDER = 'project:b1cc6fb1-473f-4b1c-aa87-3396fac08125';
    private const OWNER = 7;

    private const TABLE = "Name,Status\nAnna,yes\nBen,no\nClara,yes\nDavid,yes";

    public function testAShortFileFoundInPiecesComesBackWholeAndOnce(): void
    {
        $out = $this->whole([$this->file(12, self::TABLE)])->complete([self::OWNER], self::FOLDER, [
            $this->piece(12, 'c-2', "Ben,no\nClara,yes", 0.61, 2),
            $this->piece(12, 'c-1', "Name,Status\nAnna,yes\nBen,no", 0.42, 0),
        ]);

        self::assertCount(1, $out);
        self::assertSame(self::TABLE, $out[0]['chunk_text']);
        self::assertTrue($out[0][ProjectWholeFiles::WHOLE]);
        self::assertArrayNotHasKey(ProjectWholeFiles::PART, $out[0]);
        self::assertSame('c-1', $out[0]['chunk_id'], 'the source row opens at the start of the file');
        self::assertSame(0.61, $out[0]['score']);
        self::assertSame(12, $out[0]['file_id']);
        self::assertSame('guests.csv', $out[0]['file_name']);
    }

    public function testTheWholeFileStandsWhereItsFirstPieceStood(): void
    {
        $out = $this->whole([$this->file(12, self::TABLE)])->complete([self::OWNER], self::FOLDER, [
            $this->piece(30, 'a-1', 'A mail about the cake.', 0.7),
            $this->piece(12, 'c-2', "Ben,no\nClara,yes", 0.6, 2),
            $this->piece(31, 'b-1', 'The invitation text.', 0.5),
            $this->piece(12, 'c-1', "Name,Status\nAnna,yes", 0.4, 0),
        ]);

        self::assertSame([30, 12, 31], array_column($out, 'file_id'));
    }

    public function testOutsideAProjectNothingChanges(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->expects($this->never())->method('findByUserAndIds');
        $pieces = [$this->piece(12, 'c-1', 'Anna,yes', 0.5, 0, 'DEFAULT')];

        self::assertSame($pieces, (new ProjectWholeFiles($files))->complete([self::OWNER], 'DEFAULT', $pieces));
        self::assertSame($pieces, (new ProjectWholeFiles($files))->complete([self::OWNER], null, $pieces));
        self::assertSame($pieces, (new ProjectWholeFiles($files))->complete([self::OWNER], 'TASKPROMPT:general', $pieces));
    }

    public function testALongFileStaysInPiecesAndEachPieceSaysSo(): void
    {
        $long = str_repeat("Row,of,a,long,table\n", (int) (ProjectWholeFiles::FILE_MAX_CHARS / 20) + 1);
        $pieces = [
            $this->piece(12, 'c-1', 'Row,of,a,long,table', 0.6, 0),
            $this->piece(12, 'c-9', 'Row,of,a,long,table', 0.5, 400),
        ];

        $out = $this->whole([$this->file(12, $long)])->complete([self::OWNER], self::FOLDER, $pieces);

        self::assertCount(2, $out);
        self::assertSame(['Row,of,a,long,table', 'Row,of,a,long,table'], array_column($out, 'chunk_text'));
        self::assertSame([true, true], array_column($out, ProjectWholeFiles::PART));
        self::assertArrayNotHasKey(ProjectWholeFiles::WHOLE, $out[0]);
    }

    public function testTheBestFoundFilesAreWholeFirstUntilTheRoomIsUsed(): void
    {
        $big = str_repeat('x', ProjectWholeFiles::FILE_MAX_CHARS);
        $files = [];
        $pieces = [];
        $count = intdiv(ProjectWholeFiles::TOTAL_MAX_CHARS, ProjectWholeFiles::FILE_MAX_CHARS) + 1;
        for ($i = 1; $i <= $count; ++$i) {
            $files[] = $this->file($i, $big);
            // The last file scores best, the first one worst.
            $pieces[] = $this->piece($i, 'c-'.$i, 'x', $i / 100);
        }

        $out = $this->whole($files)->complete([self::OWNER], self::FOLDER, $pieces);

        self::assertCount($count, $out);
        self::assertTrue($out[0][ProjectWholeFiles::PART] ?? false, 'the weakest file finds no room');
        self::assertSame('x', $out[0]['chunk_text']);
        for ($i = 1; $i < $count; ++$i) {
            self::assertTrue($out[$i][ProjectWholeFiles::WHOLE] ?? false);
        }
    }

    public function testAFileOfAnotherFolderIsNeverReadWhole(): void
    {
        $elsewhere = $this->file(12, self::TABLE, self::OTHER_FOLDER);
        $piece = $this->piece(12, 'c-1', 'Anna,yes', 0.5);

        $out = $this->whole([$elsewhere])->complete([self::OWNER], self::FOLDER, [$piece]);

        self::assertSame('Anna,yes', $out[0]['chunk_text']);
        self::assertArrayNotHasKey(ProjectWholeFiles::WHOLE, $out[0]);
    }

    public function testAPieceOfAnotherPersonOrFolderIsLeftAlone(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->expects($this->never())->method('findByUserAndIds');
        $shared = ['owner_id' => 99, 'shared' => true] + $this->piece(12, 'c-1', 'Anna,yes', 0.5);
        $foreign = $this->piece(13, 'c-2', 'Ben,no', 0.5, 0, self::OTHER_FOLDER);

        self::assertSame([$shared, $foreign], (new ProjectWholeFiles($files))->complete([self::OWNER], self::FOLDER, [$shared, $foreign]));
    }

    public function testTheFilesAreAskedForAsThePersonOfTheChat(): void
    {
        $files = $this->createMock(FileRepository::class);
        $files->expects($this->once())->method('findByUserAndIds')->with([self::OWNER], [12])->willReturn([]);

        $out = (new ProjectWholeFiles($files))->complete([self::OWNER], self::FOLDER, [$this->piece(12, 'c-1', 'Anna,yes', 0.5)]);

        self::assertSame('Anna,yes', $out[0]['chunk_text']);
        self::assertArrayNotHasKey(ProjectWholeFiles::WHOLE, $out[0]);
        self::assertArrayNotHasKey(ProjectWholeFiles::PART, $out[0]);
    }

    public function testAFileWithoutStoredTextKeepsItsPieces(): void
    {
        $out = $this->whole([$this->file(12, "  \n")])->complete([self::OWNER], self::FOLDER, [$this->piece(12, 'c-1', 'A picture of a cake.', 0.5)]);

        self::assertSame('A picture of a cake.', $out[0]['chunk_text']);
        self::assertArrayNotHasKey(ProjectWholeFiles::WHOLE, $out[0]);
        self::assertArrayNotHasKey(ProjectWholeFiles::PART, $out[0]);
    }

    public function testWindowsLineEndsDoNotCountTwice(): void
    {
        $out = $this->whole([$this->file(12, "Name,Status\r\nAnna,yes\r\n")])->complete([self::OWNER], self::FOLDER, [$this->piece(12, 'c-1', 'Anna,yes', 0.5)]);

        self::assertSame("Name,Status\nAnna,yes", $out[0]['chunk_text']);
    }

    /** @param list<File> $found */
    private function whole(array $found): ProjectWholeFiles
    {
        $files = $this->createStub(FileRepository::class);
        $files->method('findByUserAndIds')->willReturn($found);

        return new ProjectWholeFiles($files);
    }

    private function file(int $id, string $text, string $folder = self::FOLDER): File
    {
        $file = (new File())->setUserId(self::OWNER)->setFileName('guests.csv')->setFileText($text)->setGroupKey($folder);
        (new \ReflectionProperty(File::class, 'id'))->setValue($file, $id);

        return $file;
    }

    /** @return array<string, mixed> */
    private function piece(int $fileId, string $chunkId, string $text, float $score, int $startLine = 0, string $folder = self::FOLDER): array
    {
        return [
            'chunk_id' => $chunkId,
            'file_id' => $fileId,
            'chunk_text' => $text,
            'start_line' => $startLine,
            'end_line' => $startLine + 1,
            'group_key' => $folder,
            'score' => $score,
            'file_name' => 'guests.csv',
            'owner_id' => self::OWNER,
            'owner_name' => null,
            'shared' => false,
        ];
    }
}
