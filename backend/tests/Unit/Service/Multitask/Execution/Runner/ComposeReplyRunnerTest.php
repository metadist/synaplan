<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\Message;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Runner\ComposeReplyRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

final class ComposeReplyRunnerTest extends TestCase
{
    private function context(): NodeContext
    {
        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn('check both buckets');
        $message->method('getFileText')->willReturn('');
        $message->method('getFile')->willReturn(0);
        $message->method('getFilePath')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection());

        $ctx = new NodeContext($message, [], 1, ['language' => 'en']);
        $ctx->setResult('n1', NodeResult::ok('real-bucket exists', [], ['query' => 'Backblaze · s3_head_bucket']));
        $ctx->setResult('n2', NodeResult::reportableFailure(
            'Backblaze reported an error: NotFound',
            ['query' => 'Backblaze · s3_head_bucket'],
        ));

        return $ctx;
    }

    public function testFailedStepErrorIsAppendedWhenTheReplyOnlyCopiesTheSuccess(): void
    {
        $node = new TaskNode('n3', Capability::ComposeReply, ['n1', 'n2'], ['text' => '$n1.text']);

        $result = (new ComposeReplyRunner())->run($node, $this->context());

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('real-bucket exists', (string) $result->text);
        self::assertStringContainsString('[n2 · Backblaze · s3_head_bucket · FAILED]', (string) $result->text);
        self::assertStringContainsString('Backblaze reported an error: NotFound', (string) $result->text);
        self::assertStringNotContainsString('source of truth', (string) $result->text);
        self::assertStringNotContainsString('was attempted', (string) $result->text);
    }

    public function testErrorAlreadyQuotedIsNotAppendedTwice(): void
    {
        $node = new TaskNode('n3', Capability::ComposeReply, ['n1', 'n2'], [
            'text' => "real-bucket exists\n\nBackblaze reported an error: NotFound",
        ]);

        $result = (new ComposeReplyRunner())->run($node, $this->context());

        self::assertSame(1, substr_count((string) $result->text, 'Backblaze reported an error: NotFound'));
        self::assertStringNotContainsString('FAILED', (string) $result->text);
    }

    public function testAStepThatExplainsItsOwnFailureIsShownAsItsSentence(): void
    {
        $sentence = 'I could not create the document: the AI model did not answer in time. Please try again in a few minutes.';
        $ctx = $this->context();
        $ctx->setResult('n4', NodeResult::explainedFailure($sentence));
        $node = new TaskNode('n5', Capability::ComposeReply, ['n4'], ['text' => '$n4.text', 'attachments' => ['$n4.file']]);

        $result = (new ComposeReplyRunner())->run($node, $ctx);

        self::assertTrue($result->isSuccessful());
        self::assertSame($sentence, $result->text);
        self::assertSame([], $result->files);
    }

    public function testAnExplainedFailureFollowsTheTextThatWasWritten(): void
    {
        $sentence = 'I could not create the document: the AI model did not answer in time. Please try again in a few minutes.';
        $ctx = $this->context();
        $ctx->setResult('n4', NodeResult::explainedFailure($sentence));
        $node = new TaskNode('n5', Capability::ComposeReply, ['n1', 'n2', 'n4'], ['text' => '$n1.text']);

        $result = (new ComposeReplyRunner())->run($node, $ctx);

        self::assertStringStartsWith("real-bucket exists\n\n".$sentence, (string) $result->text);
        self::assertSame(1, substr_count((string) $result->text, $sentence));
        self::assertStringNotContainsString('n4', (string) $result->text);
        self::assertStringContainsString('[n2 · Backblaze · s3_head_bucket · FAILED]', (string) $result->text);
    }

    /**
     * The planner writes the reply before any step runs. With the document
     * step failed, "Here is the document" is not true any more.
     */
    public function testAnAnnouncementWrittenByThePlannerGivesWayToTheFailureSentence(): void
    {
        $sentence = 'I could not create the document: the AI model did not answer in time. Please try again in a few minutes.';
        $ctx = $this->context();
        $ctx->setResult('n4', NodeResult::explainedFailure($sentence));
        $node = new TaskNode('n5', Capability::ComposeReply, ['n4'], [
            'text' => 'Here is the Word document with the population table.',
            'attachments' => ['$n4.file'],
        ]);

        $result = (new ComposeReplyRunner())->run($node, $ctx);

        self::assertSame($sentence, $result->text);
        self::assertSame([], $result->files);
    }

    public function testAnAnnouncementStaysWhenTheStepWorked(): void
    {
        $ctx = $this->context();
        $ctx->setResult('n4', NodeResult::ok('Created report.docx', [['path' => '/api/v1/files/uploads/1/report.docx']]));
        $node = new TaskNode('n5', Capability::ComposeReply, ['n4'], [
            'text' => 'Here is the Word document with the population table.',
            'attachments' => ['$n4.file'],
        ]);

        $result = (new ComposeReplyRunner())->run($node, $ctx);

        self::assertSame('Here is the Word document with the population table.', $result->text);
        self::assertCount(1, $result->files);
    }
}
