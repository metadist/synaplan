<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\File;
use App\Entity\Message;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Runner\ExtractTextRunner;
use App\Service\Multitask\Execution\Runner\FileAnalysisRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

final class ExtractTextRunnerTest extends TestCase
{
    public function testFilesReadFromAFolderReachTheNextStepWithTheirText(): void
    {
        $result = $this->extract([
            ['local_path' => '02/inv-0101.txt', 'name' => 'inv-0101.txt', 'file_id' => 1],
            ['local_path' => '02/inv-0102.txt', 'name' => 'inv-0102.txt', 'file_id' => 2],
        ], [1 => 'ACME, 2026-10-01, 12.00', 2 => 'Globex, 2026-10-02, 30.50']);

        self::assertTrue($result->isSuccessful());
        self::assertSame("inv-0101.txt:\nACME, 2026-10-01, 12.00\n\ninv-0102.txt:\nGlobex, 2026-10-02, 30.50", $result->text);
    }

    public function testAPlanThatWiredOnlyTheFirstFileStillReadsTheWholeFolder(): void
    {
        $result = $this->extract([
            ['local_path' => '02/inv-0101.txt', 'name' => 'inv-0101.txt', 'file_id' => 1],
            ['local_path' => '02/inv-0102.txt', 'name' => 'inv-0102.txt', 'file_id' => 2],
        ], [1 => 'ACME', 2 => 'Globex'], '$n1.file');

        self::assertSame("inv-0101.txt:\nACME\n\ninv-0102.txt:\nGlobex", $result->text);
    }

    public function testAFileWithoutTextIsNamedAndTheRestIsKept(): void
    {
        $result = $this->extract([
            ['local_path' => '02/inv-0101.txt', 'name' => 'inv-0101.txt', 'file_id' => 1],
            ['local_path' => '02/scan.png', 'name' => 'scan.png', 'file_id' => 2],
        ], [1 => 'ACME, 2026-10-01, 12.00']);

        self::assertTrue($result->isSuccessful());
        self::assertStringEndsWith('No text was found in scan.png.', (string) $result->text);
    }

    public function testNoTextAnywhereSaysWhichFilesInOneSentence(): void
    {
        $result = $this->extract([
            ['local_path' => '02/scan.png', 'name' => 'scan.png', 'file_id' => 2],
            ['local_path' => '02/photo.jpg', 'name' => 'photo.jpg', 'file_id' => 3],
        ], []);

        self::assertFalse($result->isSuccessful());
        self::assertSame('Synaplan found no text in scan.png, photo.jpg.', $result->error);
    }

    /**
     * A document step after this one must not get the contract attached again
     * (extraction, summary, document): the extraction read it.
     */
    public function testTheTurnsUploadReadHereCountsAsRead(): void
    {
        $result = $this->extractUploads(['02/contract.pdf' => 'Maintenance Agreement MA-2027-0815']);

        self::assertTrue($result->isSuccessful());
        self::assertTrue($result->metadata[FileAnalysisRunner::META_READ_UPLOADS] ?? false);
    }

    public function testAnUploadWithoutTextIsNotCountedAsRead(): void
    {
        $result = $this->extractUploads(['02/contract.pdf' => 'Maintenance Agreement MA-2027-0815', '02/scan.png' => '']);

        self::assertTrue($result->isSuccessful());
        self::assertArrayNotHasKey(FileAnalysisRunner::META_READ_UPLOADS, $result->metadata);
    }

    public function testFilesFromAFolderDoNotCountAsTheTurnsUploads(): void
    {
        $result = $this->extractUploads(['02/contract.pdf' => 'Maintenance Agreement MA-2027-0815'], folderOnly: true);

        self::assertSame('Invoice ACME', $result->text);
        self::assertArrayNotHasKey(FileAnalysisRunner::META_READ_UPLOADS, $result->metadata);
    }

    /** An older message keeps its one upload in its own fields; its stored text is what the step hands on. */
    public function testTheStoredTextOfASingleUploadCountsAsRead(): void
    {
        $message = $this->createStub(Message::class);
        $message->method('getFiles')->willReturn(new ArrayCollection());
        $message->method('getFile')->willReturn(1);
        $message->method('getFilePath')->willReturn('');
        $message->method('getFileText')->willReturn('Maintenance Agreement MA-2027-0815');
        $context = new NodeContext($message, [], 1, ['language' => 'en']);

        $result = (new ExtractTextRunner($this->createStub(InputFileText::class)))->run(new TaskNode('n1', Capability::ExtractText, [], []), $context);

        self::assertSame('Maintenance Agreement MA-2027-0815', $result->text);
        self::assertTrue($result->metadata[FileAnalysisRunner::META_READ_UPLOADS] ?? false);
    }

    public function testWithoutUploadsNothingIsCountedAsRead(): void
    {
        $result = $this->extract([['local_path' => '02/inv-0101.txt', 'name' => 'inv-0101.txt', 'file_id' => 1]], [1 => 'ACME']);

        self::assertArrayNotHasKey(FileAnalysisRunner::META_READ_UPLOADS, $result->metadata);
    }

    /**
     * The turn's uploads, read through `$message.files`, or a folder's file
     * beside them.
     *
     * @param array<string, string> $uploads text per upload path
     */
    private function extractUploads(array $uploads, bool $folderOnly = false): NodeResult
    {
        $files = [];
        foreach (array_keys($uploads) as $path) {
            $file = $this->createStub(File::class);
            $file->method('getFilePath')->willReturn($path);
            $file->method('getFileType')->willReturn('pdf');
            $files[] = $file;
        }
        $message = $this->createStub(Message::class);
        $message->method('getFileText')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection($files));
        $fileText = $this->createStub(InputFileText::class);
        $fileText->method('of')->willReturnCallback(
            static fn (array $descriptor): string => 7 === ($descriptor['file_id'] ?? null) ? 'Invoice ACME' : ($uploads[$descriptor['path'] ?? ''] ?? '')
        );
        $context = new NodeContext($message, [], 1, ['language' => 'en']);
        $runner = new ExtractTextRunner($fileText);
        if ($folderOnly) {
            $context->setResult('n1', NodeResult::ok('Read 1 file.', [['local_path' => '02/inv.txt', 'name' => 'inv.txt', 'file_id' => 7]], ['folder_fetch' => true]));

            return $runner->run(new TaskNode('n2', Capability::ExtractText, ['n1'], ['files' => '$n1.files']), $context);
        }

        return $runner->run(new TaskNode('n1', Capability::ExtractText, [], ['files' => '$message.files']), $context);
    }

    /**
     * @param list<array<string, mixed>> $files
     * @param array<int, string>         $texts text per file id
     */
    private function extract(array $files, array $texts, string $wired = '$n1.files'): NodeResult
    {
        $fileText = $this->createStub(InputFileText::class);
        $fileText->method('of')->willReturnCallback(static fn (array $descriptor): string => $texts[$descriptor['file_id'] ?? 0] ?? '');
        $message = $this->createStub(Message::class);
        $message->method('getFileText')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection());
        $context = new NodeContext($message, [], 1, ['language' => 'en']);
        $context->setResult('n1', NodeResult::ok('Read 2 files.', $files, ['folder_fetch' => true]));

        $key = '$n1.file' === $wired ? 'file' : 'files';

        return (new ExtractTextRunner($fileText))->run(new TaskNode('n2', Capability::ExtractText, ['n1'], [$key => $wired]), $context);
    }
}
