<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Entity\SavedTaskRun;
use App\Repository\MessageRepository;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\Execution\Runner\FileAnalysisRunner;
use App\Service\Multitask\TaskPlanStore;
use App\Tests\Support\ChatOfOnePerson;
use PHPUnit\Framework\TestCase;

/**
 * A Saved Task step that waited for an approval runs in a fresh job. It runs
 * under the topic the run was sorted into: an MCP step checks that the topic
 * allows MCP, and without it every approved MCP step failed.
 */
final class NodeContextRehydratorTest extends TestCase
{
    private const MESSAGE_ID = 41;

    public function testAResumedRunKeepsTheTopicItWasSortedInto(): void
    {
        $context = $this->rehydrator($this->message('notes-assistant'))->fromRun($this->waitingRun(), ['saved_task_run_id' => 7]);

        self::assertSame(['topic' => 'notes-assistant'], $context->classification);
        self::assertSame(['saved_task_run_id' => 7], $context->options);
    }

    public function testARunWithoutATopicResumesWithout(): void
    {
        $context = $this->rehydrator($this->message(''))->fromRun($this->waitingRun());

        self::assertSame([], $context->classification);
    }

    /**
     * A document step resumed after an approval still writes from the
     * analysis answer, not from the upload it already read.
     */
    public function testAFileAnalysisThatReadTheUploadsSaysSoAfterAResume(): void
    {
        $message = $this->message('');
        $message->setFile(1);
        $message->setFileType('pdf');
        $rows = [
            ['nodeId' => 'n1', 'capability' => 'file_analysis', 'status' => 'done', 'text' => 'Summary.', 'url' => null, 'type' => null, 'jobKey' => null, 'error' => null],
            ['nodeId' => 'n2', 'capability' => 'chat', 'status' => 'done', 'text' => 'Answer.', 'url' => null, 'type' => null, 'jobKey' => null, 'error' => null],
        ];

        $context = $this->rehydrator($message, $rows)->fromRun($this->waitingRun());

        self::assertTrue($context->getResult('n1')?->metadata[FileAnalysisRunner::META_READ_UPLOADS] ?? false);
        self::assertSame([], $context->getResult('n2')?->metadata);
    }

    /** Extraction, summary, approval, document: the resumed document step gets no upload either. */
    public function testATextExtractionThatReadTheUploadsSaysSoAfterAResume(): void
    {
        $message = $this->message('');
        $message->setFile(1);
        $message->setFileType('pdf');
        $message->setFileText('Contract text.');
        $rows = [
            ['nodeId' => 'n1', 'capability' => 'extract_text', 'status' => 'done', 'text' => 'Contract text.', 'url' => null, 'type' => null, 'jobKey' => null, 'error' => null],
            ['nodeId' => 'n2', 'capability' => 'summarize', 'status' => 'done', 'text' => 'Summary.', 'url' => null, 'type' => null, 'jobKey' => null, 'error' => null],
        ];

        $context = $this->rehydrator($message, $rows)->fromRun($this->waitingRun());

        self::assertTrue($context->getResult('n1')?->metadata[FileAnalysisRunner::META_READ_UPLOADS] ?? false);
        self::assertSame([], $context->getResult('n2')?->metadata);
    }

    public function testAnExtractionWithoutUploadsSaysNothingAfterAResume(): void
    {
        $rows = [
            ['nodeId' => 'n1', 'capability' => 'extract_text', 'status' => 'done', 'text' => 'Folder text.', 'url' => null, 'type' => null, 'jobKey' => null, 'error' => null],
        ];

        $context = $this->rehydrator($this->message(''), $rows)->fromRun($this->waitingRun());

        self::assertSame([], $context->getResult('n1')?->metadata);
    }

    /** An extraction of a folder's files beside an upload did not read the upload. */
    public function testAnExtractionThatHoldsNotTheUploadSaysNothingAfterAResume(): void
    {
        $message = $this->message('');
        $message->setFile(1);
        $message->setFileType('pdf');
        $message->setFileText('Price list 2027.');
        $rows = [
            ['nodeId' => 'n1', 'capability' => 'extract_text', 'status' => 'done', 'text' => 'Folder text.', 'url' => null, 'type' => null, 'jobKey' => null, 'error' => null],
        ];

        $context = $this->rehydrator($message, $rows)->fromRun($this->waitingRun());

        self::assertSame([], $context->getResult('n1')?->metadata);
    }

    /**
     * @param list<array{nodeId: string, capability: string, status: string, text: ?string, url: ?string, type: ?string, jobKey: ?string, error: ?string}> $rows
     */
    private function rehydrator(Message $message, array $rows = []): NodeContextRehydrator
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturn($message);
        $store = $this->createStub(TaskPlanStore::class);
        $store->method('loadRows')->willReturn($rows);

        return new NodeContextRehydrator($store, $messages, ChatOfOnePerson::shared());
    }

    private function message(string $topic): Message
    {
        $message = new Message();
        $message->setUserId(5);
        $message->setTopic($topic);
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, self::MESSAGE_ID);

        return $message;
    }

    private function waitingRun(): SavedTaskRun
    {
        return (new SavedTaskRun(3, 'manual'))->markWaitingApproval('n1', self::MESSAGE_ID);
    }
}
