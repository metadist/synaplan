<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\File;
use App\Entity\Message;
use App\Service\File\FileGenerationEnvelope;
use App\Service\File\UnreadSourceGuard;
use App\Service\Message\Handler\ChatHandler;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Runner\DocumentGenerationRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\FileAsData;
use App\Tests\Support\StoredFileFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DocumentGenerationRunnerTest extends TestCase
{
    use StoredFileFixtures;

    public function testATableFromAFolderReadIsWrittenFromTheFilesText(): void
    {
        $files = [
            $this->storedFile(370, 'inv-0101.txt'),
            $this->storedFile(371, 'inv-0102.txt'),
            $this->storedFile(372, 'inv-0115.txt'),
        ];
        $fileText = $this->inputFileText($files, [
            'inv-0101.txt' => 'Vendor: Nordwind GmbH, Date: 2026-10-02, Total: 1,240.00 EUR',
            'inv-0102.txt' => 'Vendor: Ostsee Logistik, Date: 2026-10-09, Total: 386.50 EUR',
            'inv-0115.txt' => 'Vendor: Nordwind GmbH, Date: 2026-10-17, Total: 2,015.75 EUR',
        ]);
        $seen = null;
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturnCallback(static function (Message $message) use (&$seen): array {
            $seen = $message;

            return ['metadata' => ['generated_file' => ['path' => '02/invoices.csv', 'filename' => 'invoices.csv']]];
        });
        $context = new NodeContext($this->owner(), [], self::OWNER, ['language' => 'en']);
        $context->setResult('n1', NodeResult::ok('Read 3 files.', array_map(
            static fn (File $file): array => ['local_path' => $file->getFilePath(), 'name' => $file->getFileName(), 'file_id' => (int) $file->getId()],
            $files,
        ), ['folder_fetch' => true]));
        $runner = new DocumentGenerationRunner($handler, new NullLogger(), $this->createStub(UnreadSourceGuard::class), $fileText);

        $result = $runner->run(new TaskNode('n2', Capability::DocumentGeneration, ['n1'], [
            'prompt' => 'One table: vendor, invoice date, total, sorted by date.',
            'files' => '$n1.files',
        ]), $context);

        self::assertTrue($result->isSuccessful());
        self::assertInstanceOf(Message::class, $seen);
        self::assertCount(3, $seen->getFiles());
        self::assertStringContainsString('Ostsee Logistik, Date: 2026-10-09, Total: 386.50 EUR', $seen->getAllFilesText());
        self::assertStringContainsString('Date: 2026-10-17, Total: 2,015.75 EUR', $seen->getAllFilesText());
        self::assertStringNotContainsString(DocumentGenerationRunner::NO_QUESTION, $seen->getText(), 'with files attached the model still chooses');
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function formats(): iterable
    {
        // Seen live: "als Datei" named no format, the model asked, and the step failed.
        yield 'no format named' => ['Lege diese Zusammenfassung als Datei in meine Nextcloud.', 'Zusammenfassung: Projekt 42 liegt im Plan.', true];
        yield 'a PDF wish stays the person\'s' => ['Erstelle die Zusammenfassung als PDF und leg sie in meine Nextcloud.', 'Zusammenfassung: Projekt 42 liegt im Plan.', true];
        yield 'a txt wish stays the person\'s' => ['Speichere die Notizen als txt-Datei in meiner Nextcloud.', 'Notizen vom Montag.', true];
        yield 'named by the person' => ['Leg das als Excel in meine Nextcloud.', 'Kosten je Monat.', false];
        yield 'named in the plan' => ['Leg das in meine Nextcloud.', 'Eine PowerPoint mit drei Folien.', false];
    }

    #[DataProvider('formats')]
    public function testAStepWithoutANamedFormatDoesNotAskForOne(string $request, string $prompt, bool $told): void
    {
        $seen = null;
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturnCallback(static function (Message $message) use (&$seen): array {
            $seen = $message->getText();

            return ['metadata' => ['generated_file' => ['path' => '02/summary.docx', 'filename' => 'summary.docx']]];
        });
        $runner = new DocumentGenerationRunner($handler, new NullLogger(), $this->createStub(UnreadSourceGuard::class), $this->inputFileText([], []));

        $runner->run(new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => $prompt]), new NodeContext($this->owner($request), [], self::OWNER, ['language' => 'de']));

        self::assertIsString($seen);
        self::assertSame($told, str_contains($seen, DocumentGenerationRunner::NO_QUESTION));
        if ($told) {
            self::assertNull(FileGenerationEnvelope::requestedFormat($seen), 'the sentence must not pick a format of its own');
        }
    }

    public function testADocumentKnowsWhatItsTurnIs(): void
    {
        $captured = [];
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturnCallback(static function (Message $message, array $thread, array $classification, $progress, array $options) use (&$captured): array {
            $captured[] = [$options['incognito'] ?? null, $options[FileAsData::OPTION] ?? null];

            return ['metadata' => ['generated_file' => ['path' => '02/notes.docx', 'filename' => 'notes.docx']]];
        });
        $runner = new DocumentGenerationRunner($handler, new NullLogger(), $this->createStub(UnreadSourceGuard::class), $this->inputFileText([], []));
        $node = new TaskNode('n1', Capability::DocumentGeneration, [], ['prompt' => 'A one-page note about the trip.']);

        $runner->run($node, new NodeContext($this->owner(), [], self::OWNER, ['language' => 'en'], ['incognito' => true]));
        $runner->run($node, new NodeContext($this->owner(), [], self::OWNER, ['language' => 'en'], ['saved_task' => true]));

        self::assertSame([[true, false], [false, true]], $captured, 'An incognito document stays as ephemeral as the session, and the files of an unattended task are data.');
    }

    public function testAFileWithoutTextIsNamedOnTheDocumentStep(): void
    {
        $files = [$this->storedFile(370, 'inv-0101.txt'), $this->storedFile(371, 'scan.png')];
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturn(['metadata' => ['generated_file' => ['path' => '02/invoices.csv', 'filename' => 'invoices.csv']]]);

        $result = $this->generate($handler, $files, ['inv-0101.txt' => 'Vendor: Nordwind GmbH, Total: 1,240.00 EUR']);

        self::assertTrue($result->isSuccessful());
        self::assertSame('Document created: invoices.csv. No text was found in scan.png, so it is not in the document.', $result->text);
    }

    public function testNoReadableFileMeansNoDocument(): void
    {
        $handler = $this->createMock(ChatHandler::class);
        $handler->expects(self::never())->method('handle');

        $result = $this->generate($handler, [$this->storedFile(371, 'scan.png'), $this->storedFile(372, 'photo.jpg')], []);

        self::assertFalse($result->isSuccessful());
        self::assertSame('Synaplan found no text in scan.png, photo.jpg. No document was made.', $result->error);
    }

    /**
     * @param list<File>            $files
     * @param array<string, string> $texts
     */
    private function generate(ChatHandler $handler, array $files, array $texts): NodeResult
    {
        $context = new NodeContext($this->owner(), [], self::OWNER, ['language' => 'en']);
        $context->setResult('n1', NodeResult::ok('Read files.', array_map(
            static fn (File $file): array => ['local_path' => $file->getFilePath(), 'name' => $file->getFileName(), 'file_id' => (int) $file->getId()],
            $files,
        ), ['folder_fetch' => true]));
        $runner = new DocumentGenerationRunner($handler, new NullLogger(), $this->createStub(UnreadSourceGuard::class), $this->inputFileText($files, $texts));

        return $runner->run(new TaskNode('n2', Capability::DocumentGeneration, ['n1'], ['prompt' => 'One table of the invoices.']), $context);
    }
}
