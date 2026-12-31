<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\File;
use App\Entity\Message;
use App\Service\Message\Chat\FreshInfoRequest;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NodeContextTest extends TestCase
{
    private function context(Message $message): NodeContext
    {
        return new NodeContext($message, [], 1, ['language' => 'en']);
    }

    private function message(string $text = 'hello', string $fileText = ''): Message
    {
        $m = $this->createMock(Message::class);
        $m->method('getText')->willReturn($text);
        $m->method('getFileText')->willReturn($fileText);
        $m->method('getFile')->willReturn(0);
        $m->method('getFilePath')->willReturn('');
        $m->method('getFiles')->willReturn(new ArrayCollection());

        return $m;
    }

    public function testAStepOfThePlanIsKnownOnceThePlanIs(): void
    {
        $context = $this->context($this->message());

        self::assertNull($context->planNode('n1'));

        $context->usePlan(TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'file_analysis', 'inputs' => ['files' => '$message.files']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['prompt' => '$message.text']],
            ],
        ]));

        self::assertSame(['n1'], $context->planNode('n2')?->dependsOn);
        self::assertSame(Capability::FileAnalysis, $context->planNode('n1')?->capability);
        self::assertNull($context->planNode('n9'));
    }

    public function testANodeNeverGetsTheOptionToAskForAWebSearch(): void
    {
        $context = new NodeContext(new Message(), [], 1, [], [FreshInfoRequest::OPTION => true, 'rag_group_key' => 'grp_p1']);

        self::assertSame(['rag_group_key' => 'grp_p1'], $context->options);
    }

    public function testAGrantedApprovalStaysOnThatNode(): void
    {
        $ctx = $this->context($this->message());
        $ctx->grantApproval('n1', 812);
        $ctx->markApproved('n2');

        self::assertTrue($ctx->isApproved('n1'));
        self::assertSame(812, $ctx->grantedApprovalId('n1'));
        self::assertTrue($ctx->isApproved('n2'));
        self::assertNull($ctx->grantedApprovalId('n2'));
        self::assertNull($ctx->grantedApprovalId('n3'));
    }

    public function testTheTextOfAnAttachedFileIsTheFileTextOfTheMessage(): void
    {
        $file = (new File())->setFileName('contract.txt')->setFileText('The contract runs until March.');
        $message = new Message();
        $message->setText('Summarize the contract.');
        $message->addFile($file);
        $context = $this->context($message);

        self::assertSame('The contract runs until March.', $context->resolve('$message.fileText'));
        self::assertSame('Check this: The contract runs until March.', $context->resolve('Check this: $message.fileText'));
    }

    public function testResolvesMessageText(): void
    {
        $ctx = $this->context($this->message('what is in this?'));

        self::assertSame('what is in this?', $ctx->resolve('$message.text'));
    }

    public function testResolvesMessageFileText(): void
    {
        $ctx = $this->context($this->message(fileText: 'extracted body'));

        self::assertSame('extracted body', $ctx->resolve('$message.fileText'));
    }

    public function testResolvesMessageFiles(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getFilePath')->willReturn('1/000/report.pdf');
        $file->method('getFileType')->willReturn('pdf');
        $file->method('getFileText')->willReturn('doc text');

        $m = $this->createMock(Message::class);
        $m->method('getText')->willReturn('summarize');
        $m->method('getFileText')->willReturn('');
        $m->method('getFile')->willReturn(1);
        $m->method('getFilePath')->willReturn('');
        $m->method('getFiles')->willReturn(new ArrayCollection([$file]));

        $files = $this->context($m)->resolve('$message.files');

        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertSame('1/000/report.pdf', $files[0]['path']);
        self::assertSame('pdf', $files[0]['type']);
    }

    public function testResolvesUpstreamNodeText(): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n1', NodeResult::ok('summary text'));

        self::assertSame('summary text', $ctx->resolve('$n1.text'));
    }

    public function testResolvesUpstreamNodeFileAndFiles(): void
    {
        $ctx = $this->context($this->message());
        $file = ['path' => '/api/v1/files/uploads/x.mp3', 'type' => 'audio'];
        $ctx->setResult('n3', NodeResult::ok(null, [$file]));

        self::assertSame($file, $ctx->resolve('$n3.file'));
        self::assertSame([$file], $ctx->resolve('$n3.files'));
    }

    public function testResolvesListOfRefs(): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n3', NodeResult::ok(null, [['path' => 'a.mp3', 'type' => 'audio']]));

        $resolved = $ctx->resolve(['$n3.file']);

        self::assertSame([['path' => 'a.mp3', 'type' => 'audio']], $resolved);
    }

    public function testLiteralsPassThrough(): void
    {
        $ctx = $this->context($this->message());

        self::assertSame('short', $ctx->resolve('short'));
        self::assertSame(8, $ctx->resolve(8));
        self::assertSame(['style' => 'short'], $ctx->resolve(['style' => 'short']));
    }

    public function testUnknownRefResolvesToNull(): void
    {
        $ctx = $this->context($this->message());

        self::assertNull($ctx->resolve('$nope.text'));
        self::assertNull($ctx->resolve('$n1.text')); // no result set
    }

    public function testResolveInputsMapsAllNodeInputs(): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n2', NodeResult::ok('the summary'));
        $ctx->setResult('n3', NodeResult::ok(null, [['path' => 'a.mp3', 'type' => 'audio']]));

        $node = new TaskNode('n4', Capability::ComposeReply, ['n2', 'n3'], [
            'text' => '$n2.text',
            'attachments' => ['$n3.file'],
        ]);

        $resolved = $ctx->resolveInputs($node);

        self::assertSame('the summary', $resolved['text']);
        self::assertSame([['path' => 'a.mp3', 'type' => 'audio']], $resolved['attachments']);
    }

    // -----------------------------------------------------------------------
    // Prose interpolation (embedded $nX.text tokens — issue #1070 resolver fix)
    // -----------------------------------------------------------------------

    public function testInterpolatesEmbeddedNodeRef(): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n1', NodeResult::ok('Mein Trainingsplan'));

        // Planner emits prose with an embedded reference — should be resolved.
        $resolved = $ctx->resolve('Zusammenfassen: $n1.text');

        self::assertSame('Zusammenfassen: Mein Trainingsplan', $resolved);
    }

    public function testInterpolatesMultipleEmbeddedRefs(): void
    {
        $ctx = $this->context($this->message('user input'));
        $ctx->setResult('n1', NodeResult::ok('Chapter One'));
        $ctx->setResult('n2', NodeResult::ok('Chapter Two'));

        $resolved = $ctx->resolve('$n1.text and also $n2.text');

        self::assertSame('Chapter One and also Chapter Two', $resolved);
    }

    public function testInterpolatesEmbeddedMessageText(): void
    {
        $ctx = $this->context($this->message('user query'));

        $resolved = $ctx->resolve('Echo: $message.text done');

        self::assertSame('Echo: user query done', $resolved);
    }

    public function testInterpolatesEmbeddedMessageFileText(): void
    {
        $ctx = $this->context($this->message(fileText: 'file body'));

        $resolved = $ctx->resolve('From file: $message.fileText end');

        self::assertSame('From file: file body end', $resolved);
    }

    public function testUnresolvableEmbeddedRefBecomesEmptyString(): void
    {
        $ctx = $this->context($this->message());
        // $n99 has no result — should replace with empty string, not leave literal.

        $resolved = $ctx->resolve('Prefix $n99.text suffix');

        self::assertSame('Prefix  suffix', $resolved);
    }

    public function testPureReferenceUnchangedByInterpolation(): void
    {
        // Pure refs still return the typed value (string), not interpolated.
        $ctx = $this->context($this->message('the input'));

        self::assertSame('the input', $ctx->resolve('$message.text'));
    }

    /**
     * Planner models spell the text field in several ways. Every alias must
     * hand over the node text — a literal `$n1.output` in the prompt makes
     * the answering model report that no data was provided.
     *
     * @return iterable<string, array{string}>
     */
    public static function textAliasProvider(): iterable
    {
        foreach (NodeContext::TEXT_FIELD_ALIASES as $alias) {
            yield $alias => [$alias];
        }
    }

    #[DataProvider('textAliasProvider')]
    public function testTextFieldAliasesResolveToNodeText(string $alias): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n1', NodeResult::ok("Bucket 'demo' exists and is accessible."));

        self::assertSame("Bucket 'demo' exists and is accessible.", $ctx->resolve('$n1.'.$alias));
        self::assertSame(
            "Head check: Bucket 'demo' exists and is accessible.",
            $ctx->resolve('Head check: $n1.'.$alias),
        );
    }

    public function testBraceSpellingIsInterpolated(): void
    {
        $ctx = $this->context($this->message('the question'));
        $ctx->setResult('n1', NodeResult::ok('{"locationConstraint":"eu-central-003"}'));

        self::assertSame(
            'Region: {"locationConstraint":"eu-central-003"} for the question',
            $ctx->resolve('Region: ${n1.text} for ${message.text}'),
        );
    }

    public function testFileFieldsKeepTheirMeaning(): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n1', NodeResult::ok('caption', [['path' => 'a.png', 'type' => 'image']]));

        self::assertSame(['path' => 'a.png', 'type' => 'image'], $ctx->resolve('$n1.file'));
        self::assertSame([['path' => 'a.png', 'type' => 'image']], $ctx->resolve('$n1.files'));
    }

    public function testNamedFieldReadsTheFirstSearchResult(): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n1', NodeResult::ok('{"results":[{"id":"39797ad6-0000","title":"Metadist GmbH","url":"https://app.notion.com/p/x","type":"page"}]}'));

        self::assertSame('39797ad6-0000', $ctx->resolve('$n1.page_id'));
        self::assertSame('https://app.notion.com/p/x', $ctx->resolve('$n1.url'));
        self::assertSame(
            ['page_id' => '39797ad6-0000', 'properties' => ['title' => 'Synaplan']],
            $ctx->resolve(['page_id' => '$n1.page_id', 'properties' => ['title' => 'Synaplan']]),
        );
    }

    public function testNamedFieldStaysLiteralWhenItCannotBeRead(): void
    {
        $ctx = $this->context($this->message());
        $ctx->setResult('n1', NodeResult::ok('plain prose, no JSON'));

        self::assertSame('$n1.page_id', $ctx->resolve('$n1.page_id'));
        self::assertSame('$5.00', $ctx->resolve('$5.00'));
    }
}
