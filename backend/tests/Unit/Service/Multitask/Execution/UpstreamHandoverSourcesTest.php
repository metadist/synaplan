<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\UpstreamHandover;
use App\Service\Multitask\Plan\TaskPlan;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

/**
 * An answer planned after the document step sees what the document was made
 * from. With only "Document created …" it told the person that nothing was
 * attached, while the Word file had been made from the upload.
 */
final class UpstreamHandoverSourcesTest extends TestCase
{
    private const REQUEST = 'Turn the attached contract into a short summary as a Word document and save it to my Dropbox.';
    private const CONTRACT = "Maintenance Agreement No. MA-2027-0815\n2. Term: 24 months from 1 February 2027.";
    private const CREATED = 'Document created: document.docx';

    public function testAnAnswerAfterTheDocumentSeesWhatTheDocumentWasMadeFrom(): void
    {
        $missing = $this->answerAfter('extract_text', NodeResult::ok(self::CONTRACT));

        self::assertSame(['n2' => self::CREATED, 'n1' => self::CONTRACT], $missing);
    }

    public function testTheSourceIsNotRepeatedWhenThePromptCarriesIt(): void
    {
        $missing = $this->answerAfter('extract_text', NodeResult::ok(self::CONTRACT), self::REQUEST."\n\n".self::CONTRACT);

        self::assertSame(['n2' => self::CREATED], $missing);
    }

    /** A folder read hands its files to the document; its text is a status line, too. */
    public function testAFolderReadBehindTheDocumentIsNotHandedOver(): void
    {
        $missing = $this->answerAfter('folder_fetch', NodeResult::ok('Read 2 files.', [['local_path' => '02/a.txt'], ['local_path' => '02/b.txt']], ['folder_fetch' => true]));

        self::assertSame(['n2' => self::CREATED], $missing);
    }

    public function testAFailedSourceIsNotHandedOver(): void
    {
        $missing = $this->answerAfter('extract_text', NodeResult::failed('There was no file to read text from.'));

        self::assertArrayNotHasKey('n1', $missing);
    }

    /** A document step that refused made no file; the answer explains the refusal, not the source. */
    public function testADocumentStepThatMadeNoFileHandsOnOnlyItsSentence(): void
    {
        $refusal = 'The contract could not be read, so no document was made.';
        $missing = $this->answerAfter('extract_text', NodeResult::ok(self::CONTRACT), self::REQUEST, NodeResult::ok($refusal));

        self::assertSame(['n2' => $refusal], $missing);
    }

    /** Extraction, document, export to PDF, answer: the walk goes through every file step. */
    public function testTheWalkGoesThroughSeveralFileSteps(): void
    {
        $context = $this->context([
            ['id' => 'n1', 'capability' => 'extract_text', 'inputs' => ['files' => '$message.files']],
            ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1'], 'inputs' => ['prompt' => 'Write the summary as a Word document.']],
            ['id' => 'n3', 'capability' => 'document_export', 'depends_on' => ['n2'], 'inputs' => ['file' => '$n2.file', 'format' => 'pdf']],
            ['id' => 'n4', 'capability' => 'chat', 'depends_on' => ['n3'], 'inputs' => ['text' => '$message.text']],
        ], 'n4');
        $context->setResult('n1', NodeResult::ok(self::CONTRACT));
        $context->setResult('n2', NodeResult::ok(self::CREATED, [['path' => '02/document.docx', 'type' => 'docx']]));
        $context->setResult('n3', NodeResult::ok('Exported: document.pdf', [['path' => '02/document.pdf', 'type' => 'pdf']]));

        $missing = UpstreamHandover::missing($context->planNode('n4') ?? self::fail('no n4'), $context, self::REQUEST);

        self::assertSame(['n3' => 'Exported: document.pdf', 'n1' => self::CONTRACT], $missing);
    }

    /** A reply shown as-is keeps only failures; the source never reaches the person. */
    public function testTheSourceIsNotAFailureBlock(): void
    {
        $missing = $this->answerAfter('extract_text', NodeResult::ok(self::CONTRACT));

        self::assertSame([], array_filter($missing, static fn (string $label): bool => str_ends_with($label, ' · FAILED'), ARRAY_FILTER_USE_KEY));
    }

    /** An answer step already passes on what it was given; only file steps are looked through. */
    public function testAStepThatIsNoFileStepIsNotLookedThrough(): void
    {
        $context = $this->context([
            ['id' => 'n1', 'capability' => 'extract_text', 'inputs' => ['files' => '$message.files']],
            ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1'], 'inputs' => ['text' => 'Summarize: $n1.text']],
            ['id' => 'n3', 'capability' => 'chat', 'depends_on' => ['n2'], 'inputs' => ['text' => '$message.text']],
        ]);
        $context->setResult('n1', NodeResult::ok(self::CONTRACT));
        $context->setResult('n2', NodeResult::ok('Short summary.'));

        $missing = UpstreamHandover::missing($context->planNode('n3') ?? self::fail('no n3'), $context, self::REQUEST);

        self::assertSame(['n2' => 'Short summary.'], $missing);
    }

    /**
     * n1 the given source, n2 document from n1, n3 answer that names only n2.
     *
     * @return array<string, string>
     */
    private function answerAfter(string $source, NodeResult $sourceResult, string $prompt = self::REQUEST, ?NodeResult $documentResult = null): array
    {
        $context = $this->context([
            ['id' => 'n1', 'capability' => $source, 'inputs' => ['files' => '$message.files', 'path' => '/Contracts']],
            ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1'], 'inputs' => ['prompt' => 'Write the summary as a Word document.']],
            ['id' => 'n3', 'capability' => 'chat', 'depends_on' => ['n2'], 'inputs' => ['text' => '$message.text']],
        ]);
        $context->setResult('n1', $sourceResult);
        $context->setResult('n2', $documentResult ?? NodeResult::ok(self::CREATED, [['path' => '02/document.docx', 'type' => 'docx']]));

        return UpstreamHandover::missing($context->planNode('n3') ?? self::fail('no n3'), $context, $prompt);
    }

    /**
     * @param list<array<string, mixed>> $tasks
     */
    private function context(array $tasks, string $replyNode = 'n3'): NodeContext
    {
        $message = $this->createStub(Message::class);
        $message->method('getText')->willReturn(self::REQUEST);
        $message->method('getFiles')->willReturn(new ArrayCollection());
        $context = new NodeContext($message, [], 1, ['language' => 'en']);
        $context->usePlan(TaskPlan::fromArray(['version' => 1, 'language' => 'en', 'reply_node' => $replyNode, 'tasks' => $tasks]));

        return $context;
    }
}
