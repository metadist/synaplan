<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\File;
use App\Entity\Message;
use App\Service\File\UnreadSourceGuard;
use App\Service\Message\Handler\ChatHandler;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Runner\DocumentGenerationRunner;
use App\Service\Multitask\Execution\Runner\FileAnalysisRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Tests\Support\StoredFileFixtures;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "Fasse den Vertrag zusammen und lege die Zusammenfassung als Word-Dokument
 * in meine Dropbox", with the contract attached: the file analysis wrote the
 * summary, and the Word file held the contract word for word. The document
 * step got the upload again and never the summary.
 */
final class DocumentGenerationAfterFileAnalysisTest extends TestCase
{
    use StoredFileFixtures;

    private const REQUEST = 'Fasse den angehängten Vertrag kurz zusammen und lege die Zusammenfassung als Word-Dokument in meine Dropbox.';
    private const CONTRACT = "Wartungsvertrag Nr. WV-1\n2. Laufzeit: 24 Monate.\nStuttgart, den 15. Januar 2027";
    private const SUMMARY = "# Vertrag – Kurzfassung\n\n- Laufzeit: 24 Monate\n- Kündigung: drei Monate vor Ende";

    public function testTheDocumentIsWrittenFromTheSummaryNotFromTheUpload(): void
    {
        $seen = $this->document(['prompt' => 'Erstelle ein Word-Dokument mit der Zusammenfassung des Vertrags.'], [$this->contract()]);

        self::assertStringStartsWith('Erstelle ein Word-Dokument mit der Zusammenfassung des Vertrags.', $seen->getText());
        self::assertStringContainsString(self::SUMMARY, $seen->getText());
        self::assertCount(0, $seen->getFiles());
        self::assertStringNotContainsString('Stuttgart, den 15. Januar 2027', $seen->getAllFilesText().$seen->getText());
    }

    public function testASplicedSummaryIsNotHandedOverTwice(): void
    {
        $seen = $this->document(['prompt' => "Erstelle ein Word-Dokument aus:\n\$n1.text"], [$this->contract()]);

        self::assertSame(1, substr_count($seen->getText(), self::SUMMARY));
        self::assertCount(0, $seen->getFiles(), 'with the summary in the prompt, the contract beside it is still what the model copied');
    }

    /**
     * A scan's picture text is the contract again: the picture is offered to
     * embed, not attached with what was read from it.
     */
    public function testAnUploadedPictureIsOfferedToEmbedWithoutItsText(): void
    {
        $photo = $this->storedFile(381, 'anlage.png');
        $photo->setFileText('Stuttgart, den 15. Januar 2027');

        $seen = $this->document(['prompt' => '$n1.text'], [$this->contract(), $photo]);

        self::assertCount(0, $seen->getFiles());
        self::assertSame(['02/anlage.png'], $this->options['document_images'] ?? null);
    }

    public function testAnOfficeFileToCorrectIsStillEditedInPlace(): void
    {
        $letter = $this->storedFile(382, 'Anschreiben.docx');
        $letter->setFileText('Sehr geehrte Damen und Herren, anbei der Vetrag.');

        $seen = $this->document(['prompt' => 'Korrigiere die Tippfehler in der Word-Datei.'], [$letter], 'Ein Tippfehler: Vetrag.', 'Prüfe Anschreiben.docx auf Tippfehler und korrigiere sie in der Datei.');

        self::assertSame([$letter], $seen->getFiles()->toArray());
    }

    public function testAnOfficeFileToSummarizeIsNotAttachedAgain(): void
    {
        $contract = $this->storedFile(383, 'Wartungsvertrag.docx');
        $contract->setFileText(self::CONTRACT);

        $seen = $this->document(['prompt' => '$n1.text'], [$contract]);

        self::assertCount(0, $seen->getFiles());
    }

    public function testWithoutAnAnalysisStepTheUploadIsStillTheSource(): void
    {
        $seen = $this->document(['prompt' => 'Mach aus dem Vertrag ein Word-Dokument.'], [$this->contract()], null);

        self::assertCount(1, $seen->getFiles());
        self::assertStringContainsString('Stuttgart, den 15. Januar 2027', $seen->getAllFilesText());
    }

    /** @var array<string, mixed> the options the document handler got */
    private array $options = [];

    /**
     * @param array<string, mixed> $inputs
     * @param list<File>           $uploads
     * @param string|null          $summary the file analysis answer; null plans no analysis step
     */
    private function document(array $inputs, array $uploads, ?string $summary = self::SUMMARY, string $request = self::REQUEST): Message
    {
        $seen = null;
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturnCallback(function (Message $message, array $thread, array $classification, mixed $progress, array $options) use (&$seen): array {
            $seen = $message;
            $this->options = $options;

            return ['metadata' => ['generated_file' => ['path' => '02/Kurzfassung.docx', 'filename' => 'Kurzfassung.docx']]];
        });
        $context = new NodeContext($this->owner($request, $uploads), [], self::OWNER, ['language' => 'de']);
        $dependsOn = [];
        if (null !== $summary) {
            $context->setResult('n1', NodeResult::ok($summary, [], [FileAnalysisRunner::META_READ_UPLOADS => true]));
            $dependsOn = ['n1'];
        }
        $runner = new DocumentGenerationRunner($handler, new NullLogger(), $this->createStub(UnreadSourceGuard::class), $this->inputFileText($uploads, []));

        $result = $runner->run(new TaskNode('n2', Capability::DocumentGeneration, $dependsOn, $inputs), $context);

        self::assertTrue($result->isSuccessful());
        self::assertInstanceOf(Message::class, $seen);

        return $seen;
    }

    private function contract(): File
    {
        $file = $this->storedFile(380, 'Wartungsvertrag.pdf');
        $file->setFileText(self::CONTRACT);

        return $file;
    }
}
