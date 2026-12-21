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
use App\Service\Multitask\Execution\Runner\ExtractTextRunner;
use App\Service\Multitask\Execution\Runner\FileAnalysisRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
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

    /**
     * The same request planned as analysis, answer, document, folder: the
     * document step names only the answer, and the contract came back beside
     * the summary.
     */
    public function testAnAnswerStepBetweenAnalysisAndDocumentKeepsTheUploadAway(): void
    {
        $seen = $this->afterStep('chat', ['n1'], self::SUMMARY, []);

        self::assertStringContainsString(self::SUMMARY, $seen->getText());
        self::assertCount(0, $seen->getFiles());
        self::assertStringNotContainsString('Stuttgart, den 15. Januar 2027', $seen->getAllFilesText().$seen->getText());
    }

    public function testAnAnalysisTheDocumentDoesNotBuildOnLeavesTheUpload(): void
    {
        $seen = $this->afterStep('chat', [], self::SUMMARY, []);

        self::assertCount(1, $seen->getFiles());
    }

    /**
     * The shape the planner picks most: text extraction, summary, document.
     * The extraction read the upload, so the document is built from the
     * summary alone.
     */
    public function testAnExtractionAndASummaryBeforeTheDocumentKeepTheUploadAway(): void
    {
        $seen = $this->afterStep('summarize', ['n1'], self::SUMMARY, [], 'extract_text');

        self::assertStringContainsString(self::SUMMARY, $seen->getText());
        self::assertCount(0, $seen->getFiles());
    }

    /**
     * A search between analysis and document hands on search results, not
     * the analysis: the upload is still the only source of the contract.
     */
    public function testAStepThatDoesNotPassTheAnalysisOnLeavesTheUpload(): void
    {
        $seen = $this->afterStep('web_search', ['n1'], 'Ergebnisse der Websuche zu Wartungsverträgen.', []);

        self::assertCount(1, $seen->getFiles());
        self::assertStringContainsString('Stuttgart, den 15. Januar 2027', $seen->getAllFilesText());
    }

    /**
     * n1 file analysis (or text extraction), n2 the given step, n3 document
     * that names only n2.
     *
     * @param list<string>                $middleDependsOn
     * @param list<array<string, string>> $middleFiles
     */
    private function afterStep(string $middle, array $middleDependsOn, string $middleText, array $middleFiles, string $first = 'file_analysis'): Message
    {
        $seen = null;
        $handler = $this->createStub(ChatHandler::class);
        $handler->method('handle')->willReturnCallback(function (Message $message) use (&$seen): array {
            $seen = $message;

            return ['metadata' => ['generated_file' => ['path' => '02/Kurzfassung.docx', 'filename' => 'Kurzfassung.docx']]];
        });
        $uploads = [$this->contract()];
        $context = new NodeContext($this->owner(self::REQUEST, $uploads), [], self::OWNER, ['language' => 'de']);
        $context->usePlan(TaskPlan::fromArray([
            'version' => 1, 'language' => 'de', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => $first, 'inputs' => ['files' => '$message.files']],
                ['id' => 'n2', 'capability' => $middle, 'depends_on' => $middleDependsOn, 'inputs' => ['prompt' => 'Fasse zusammen.', 'query' => 'Wartungsvertrag', 'text' => 'Vertrag']],
                ['id' => 'n3', 'capability' => 'document_generation', 'depends_on' => ['n2'], 'inputs' => ['prompt' => 'Erstelle ein Word-Dokument mit der Zusammenfassung.']],
            ],
        ]));
        // A file analysis is a model call; the extraction runs for real.
        $context->setResult('n1', 'extract_text' === $first
            ? (new ExtractTextRunner($this->inputFileText($uploads, [])))->run(new TaskNode('n1', Capability::ExtractText, [], ['files' => '$message.files']), $context)
            : NodeResult::ok(self::CONTRACT, [], [FileAnalysisRunner::META_READ_UPLOADS => true]));
        $context->setResult('n2', NodeResult::ok($middleText, $middleFiles));
        $runner = new DocumentGenerationRunner($handler, new NullLogger(), $this->createStub(UnreadSourceGuard::class), $this->inputFileText($uploads, []));

        $result = $runner->run(new TaskNode('n3', Capability::DocumentGeneration, ['n2'], ['prompt' => 'Erstelle ein Word-Dokument mit der Zusammenfassung.']), $context);

        self::assertTrue($result->isSuccessful());
        self::assertInstanceOf(Message::class, $seen);

        return $seen;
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
