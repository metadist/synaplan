<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Repository\McpServerConfigRepository;
use App\Service\Exception\StreamCancelledException;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Parallel\MediaNodeDispatcher;
use App\Service\Multitask\Execution\Parallel\MediaNodeJob;
use App\Service\Multitask\Execution\Parallel\MediaNodeRequest;
use App\Service\Multitask\Execution\Parallel\SettledMediaNodeJob;
use App\Service\Multitask\Execution\Recovery\EmptyResultDetector;
use App\Service\Multitask\Execution\Recovery\QueryRelaxer;
use App\Service\Multitask\Execution\Recovery\SearchRecovery;
use App\Service\Multitask\Execution\Recovery\ToolArgumentRepair;
use App\Service\Multitask\Execution\Recovery\ToolCallRecovery;
use App\Service\Multitask\Execution\ReplyLanguage;
use App\Service\Multitask\Execution\ResultAssembler;
use App\Service\Multitask\Execution\RunnerRegistry;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class DagExecutorTest extends TestCase
{
    /**
     * A configurable runner: supports all capabilities, delegates to a closure.
     *
     * @param callable(TaskNode, NodeContext): NodeResult $fn
     */
    private function runner(callable $fn): TaskRunner
    {
        return new class($fn) implements TaskRunner {
            /** @param callable(TaskNode, NodeContext): NodeResult $fn */
            public function __construct(private $fn)
            {
            }

            public function supportedCapabilities(): array
            {
                return Capability::cases();
            }

            public function describe(): array
            {
                return [];
            }

            public function run(TaskNode $node, NodeContext $context): NodeResult
            {
                return ($this->fn)($node, $context);
            }
        };
    }

    /**
     * @param callable(MediaNodeRequest): NodeResult|null $dispatchFn
     */
    private function dispatcher(?callable $dispatchFn = null): MediaNodeDispatcher
    {
        return new class($dispatchFn) implements MediaNodeDispatcher {
            /** @param callable(MediaNodeRequest): NodeResult|null $fn */
            public function __construct(private $fn)
            {
            }

            public function dispatch(MediaNodeRequest $request): MediaNodeJob
            {
                $result = null !== $this->fn
                    ? ($this->fn)($request)
                    : NodeResult::ok(null, [['path' => '/api/v1/files/uploads/'.$request->nodeId.'.png', 'type' => 'image']]);

                return new SettledMediaNodeJob($result);
            }
        };
    }

    private function config(bool $parallel, int $cap = 3, int $timeout = 120, ?int $expectedUserId = 1): MultitaskRoutingConfig
    {
        $config = $this->createMock(MultitaskRoutingConfig::class);
        $config->method('isParallelEnabled')
            ->with($expectedUserId)
            ->willReturn($parallel);
        $config->method('maxParallel')->willReturn($cap);
        $config->method('nodeTimeoutSeconds')->willReturn($timeout);

        return $config;
    }

    private function executor(TaskRunner $runner, bool $parallel = false, ?MediaNodeDispatcher $dispatcher = null, int $cap = 3, ?SearchRecovery $recovery = null): DagExecutor
    {
        return new DagExecutor(
            new RunnerRegistry([$runner]),
            new ResultAssembler(),
            $dispatcher ?? $this->dispatcher(),
            $this->config($parallel, $cap),
            $this->createMock(LoggerInterface::class),
            $recovery ?? $this->passthroughRecovery(),
        );
    }

    /** Leaves every result as the runner returned it. Widening is covered on its own. */
    private function passthroughRecovery(): SearchRecovery
    {
        $recovery = $this->createMock(SearchRecovery::class);
        $recovery->method('recover')->willReturnArgument(3);

        return $recovery;
    }

    /**
     * @param array<string, mixed>      $options
     * @param array<string, mixed>|null $classification what the sorter said; a resumed run has none
     */
    private function context(string $language = 'en', array $options = [], ?array $classification = null): NodeContext
    {
        $m = $this->createMock(Message::class);
        $m->method('getText')->willReturn('Create an image of a dog and summarize the scene as an mp3');
        $m->method('getFileText')->willReturn('');
        $m->method('getFile')->willReturn(0);
        $m->method('getFilePath')->willReturn('');
        $m->method('getFiles')->willReturn(new ArrayCollection());

        return new NodeContext($m, [], 1, $classification ?? ['language' => $language], $options);
    }

    public function testCanonicalDocToMp3Chain(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n4',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text', 'inputs' => ['files' => '$message.files']],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
                ['id' => 'n3', 'capability' => 'text2sound', 'depends_on' => ['n2'], 'inputs' => ['text' => '$n2.text']],
                ['id' => 'n4', 'capability' => 'compose_reply', 'depends_on' => ['n2', 'n3'], 'inputs' => ['text' => '$n2.text', 'attachments' => ['$n3.file']]],
            ],
        ]);

        $runner = $this->runner(function (TaskNode $node, NodeContext $ctx): NodeResult {
            $in = $ctx->resolveInputs($node);

            return match ($node->capability) {
                Capability::ExtractText => NodeResult::ok('DOC BODY'),
                Capability::Summarize => NodeResult::ok('SUMMARY of '.$in['text']),
                Capability::Text2Sound => NodeResult::ok(null, [['path' => '/api/v1/files/uploads/x.mp3', 'type' => 'audio']]),
                Capability::ComposeReply => NodeResult::ok($in['text'], $in['attachments']),
                default => NodeResult::failed('unexpected'),
            };
        });

        $result = $this->executor($runner)->execute($plan, $this->context());

        self::assertFalse($result['partial_failure']);
        self::assertFalse($result['all_failed']);
        self::assertSame('SUMMARY of DOC BODY', $result['content']);
        self::assertCount(1, $result['files']);
        self::assertSame('audio', $result['files'][0]['type']);
        self::assertSame(
            ['n1' => 'done', 'n2' => 'done', 'n3' => 'done', 'n4' => 'done'],
            $result['node_statuses'],
        );
    }

    /**
     * A step names only the steps it reads, but some rules look further back
     * (a document step after analysis and answer): the run hands every step
     * the plan it runs in.
     */
    public function testEveryStepSeesThePlanItRunsIn(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text', 'inputs' => ['files' => '$message.files']],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n2'], 'inputs' => ['text' => '$n2.text']],
            ],
        ]);
        $seen = null;
        $runner = $this->runner(function (TaskNode $node, NodeContext $ctx) use (&$seen): NodeResult {
            if ('n3' === $node->id) {
                $seen = $ctx->planNode('n2')?->dependsOn;
            }

            return NodeResult::ok('text of '.$node->id);
        });

        $this->executor($runner)->execute($plan, $this->context());

        self::assertSame(['n1'], $seen);
    }

    /** A run resumed on a context rebuilt from storage knows the plan too. */
    public function testAResumedStepSeesThePlanItRunsIn(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_action', 'params' => ['server_id' => 3, 'tool' => 'create']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $seen = null;
        $runner = $this->runner(function (TaskNode $node, NodeContext $ctx) use (&$seen): NodeResult {
            $seen = $ctx->planNode('n1')?->capability;

            return NodeResult::ok('done');
        });
        $context = $this->context();
        $context->setResult('n1', NodeResult::waitingApproval(42));

        $this->executor($runner)->resume($plan, $context, 'n1', []);

        self::assertSame(Capability::McpAction, $seen);
    }

    /**
     * A write-class step pauses the plan; resume() must mark that node as
     * approved so the runner skips the gate (otherwise a second approval would
     * be opened and the run would pause forever), merge the approved arguments,
     * and continue with the dependents.
     */
    public function testResumeMarksNodeApprovedMergesArgsAndContinues(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'calendar_event', 'params' => ['title' => 'draft']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $gateConsultations = 0;
        $runner = $this->runner(function (TaskNode $node, NodeContext $ctx) use (&$gateConsultations): NodeResult {
            if (Capability::CalendarEvent === $node->capability) {
                if (!$ctx->isApproved($node->id)) {
                    ++$gateConsultations;

                    return NodeResult::waitingApproval(42, ['title' => 'draft']);
                }

                return NodeResult::ok('created '.$node->params['title']);
            }

            return NodeResult::ok((string) $ctx->resolveInputs($node)['text']);
        });
        $executor = $this->executor($runner);
        $context = $this->context();

        $paused = $executor->execute($plan, $context);
        self::assertSame('waiting_approval', $paused['node_statuses']['n1']);
        self::assertSame(1, $gateConsultations);

        $resumed = $executor->resume($plan, $context, 'n1', ['title' => 'final']);
        self::assertSame(1, $gateConsultations, 'the gate must not be consulted again after approval');
        self::assertSame(['n1' => 'done', 'n2' => 'done'], $resumed['node_statuses']);
        self::assertSame('created final', $resumed['content']);
    }

    /**
     * The arguments of a connected tool carry names the tool chose. One that is
     * called like a setting of the step must not replace that setting.
     */
    #[TestWith(['tool_call'])]
    #[TestWith(['mcp_action'])]
    #[TestWith(['mcp_fetch'])]
    public function testApprovedToolArgumentsLeaveTheSettingsOfTheStep(string $capability): void
    {
        $settings = ['server_id' => 3, 'tool' => 'create', 'approval' => 'approve', 'inputs' => ['title' => 'Printer']];
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => $capability, 'params' => $settings]],
        ]);
        $seen = null;
        $runner = $this->runner(function (TaskNode $node) use (&$seen): NodeResult {
            $seen = $node->params;

            return NodeResult::ok('done');
        });
        $context = $this->context();
        $context->setResult('n1', NodeResult::waitingApproval(42));

        $this->executor($runner)->resume($plan, $context, 'n1', ['tool' => 'hammer', 'server_id' => 9, 'approval' => 'block', 'inputs' => 'none', 'title' => 'Printer']);

        self::assertSame($settings, $seen);
    }

    /**
     * A media node another step needs does not keep the web request waiting.
     * The first pass records the render as still running. After the worker
     * supplies the file, the same plan finishes.
     */
    public function testMediaNodeWithDependentReturnsBeforeTheRenderAndFinishesAfterIt(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a cat']],
                ['id' => 'n2', 'capability' => 'file_analysis', 'depends_on' => ['n1'], 'inputs' => ['prompt' => 'describe it', 'file' => '$n1.file']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2'], 'inputs' => ['text' => '$n2.text', 'attachments' => ['$n1.file']]],
            ],
        ]);

        $inlineSeen = [];
        $runner = $this->runner(function (TaskNode $node, NodeContext $ctx) use (&$inlineSeen): NodeResult {
            $inlineSeen[$node->id] = $ctx->mustRunMediaInline($node->id);
            if (Capability::ImageGeneration === $node->capability && null === $ctx->getResult($node->id)) {
                return NodeResult::running(['media_job' => ['job_id' => 'job-1', 'state' => 'running']]);
            }
            $in = $ctx->resolveInputs($node);

            return match ($node->capability) {
                Capability::FileAnalysis => NodeResult::ok('a cat on a windowsill'),
                Capability::ComposeReply => NodeResult::ok(is_string($in['text']) ? $in['text'] : '', array_values(array_filter((array) ($in['attachments'] ?? []), 'is_array'))),
                default => NodeResult::failed('unexpected'),
            };
        });

        $executor = $this->executor($runner);
        $context = $this->context();
        $paused = $executor->execute($plan, $context);

        self::assertFalse($inlineSeen['n1'] ?? true, 'a dependent render must not block the request');
        self::assertSame('running', $paused['node_statuses']['n1']);
        self::assertArrayNotHasKey('n2', array_filter($paused['node_statuses'], static fn (string $status): bool => 'done' === $status));
        self::assertFalse($paused['all_failed']);

        $context->setResult('n1', NodeResult::ok(null, [['path' => '/api/v1/files/uploads/n1.png', 'type' => 'image']]));
        $finished = $executor->execute($plan, $context);

        self::assertSame('a cat on a windowsill', $finished['content']);
        self::assertSame(['n1' => 'done', 'n2' => 'done', 'n3' => 'done'], $finished['node_statuses']);
    }

    /**
     * Control: a terminal media node (nothing depends on it) is NOT flagged for
     * inline generation — it keeps the async detach for the non-blocking
     * "generating…" UX.
     */
    public function testTerminalMediaNodeIsNotFlaggedForInline(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a cat']]],
        ]);

        $inline = null;
        $runner = $this->runner(function (TaskNode $node, NodeContext $ctx) use (&$inline): NodeResult {
            $inline = $ctx->mustRunMediaInline($node->id);

            return NodeResult::ok(null, [['path' => '/api/v1/files/uploads/n1.png', 'type' => 'image']]);
        });

        $this->executor($runner)->execute($plan, $this->context());

        self::assertFalse($inline, 'terminal media node must keep the async detach');
    }

    /**
     * Issue #1873: parallel mode is resolved for the context user, not globally.
     * A lookup that dropped the id (or passed a different one) would still pass
     * a stub that ignores arguments.
     */
    public function testParallelLookupUsesTheContextUserIdAndNotAnotherIdentity(): void
    {
        $config = $this->createMock(MultitaskRoutingConfig::class);
        $config->expects(self::once())
            ->method('isParallelEnabled')
            ->with(42)
            ->willReturn(false);
        $config->method('maxParallel')->willReturn(3);
        $config->method('nodeTimeoutSeconds')->willReturn(120);

        $executor = new DagExecutor(
            new RunnerRegistry([$this->runner(fn (): NodeResult => NodeResult::ok('hi'))]),
            new ResultAssembler(),
            $this->dispatcher(),
            $config,
            $this->createMock(LoggerInterface::class),
            $this->passthroughRecovery(),
        );

        $message = $this->createMock(Message::class);
        $message->method('getText')->willReturn('hi');
        $message->method('getFileText')->willReturn('');
        $message->method('getFile')->willReturn(0);
        $message->method('getFilePath')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection());

        $result = $executor->execute(
            TaskPlan::singleChatPlan('en'),
            new NodeContext($message, [], 42, ['language' => 'en']),
        );

        self::assertSame('hi', $result['content']);
    }

    public function testFailureIsolationSkipsDependentsButRunsIndependentBranch(): void
    {
        // n1 fails -> n2 (depends n1) skipped; n3 (independent) still runs; reply = n3.
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1']],
                ['id' => 'n3', 'capability' => 'chat'],
            ],
        ]);

        $runner = $this->runner(fn (TaskNode $node): NodeResult => match ($node->capability) {
            Capability::ExtractText => NodeResult::failed('tika down'),
            Capability::Chat => NodeResult::ok('independent answer'),
            default => NodeResult::failed('should not run'),
        });

        $result = $this->executor($runner)->execute($plan, $this->context());

        self::assertSame('failed', $result['node_statuses']['n1']);
        self::assertSame('skipped', $result['node_statuses']['n2']);
        self::assertSame('done', $result['node_statuses']['n3']);
        self::assertTrue($result['partial_failure']);
        self::assertFalse($result['all_failed']);
        self::assertSame('independent answer', $result['content']);
    }

    public function testMissingRunnerMarksNodeFailed(): void
    {
        $plan = TaskPlan::singleChatPlan('en');
        $executor = new DagExecutor(
            new RunnerRegistry([]), // no runners registered
            new ResultAssembler(),
            $this->dispatcher(),
            $this->config(false),
            $this->createMock(LoggerInterface::class),
            $this->passthroughRecovery(),
        );

        $result = $executor->execute($plan, $this->context());

        self::assertTrue($result['all_failed']);
        self::assertSame('failed', $result['node_statuses']['n1']);
    }

    public function testRunnerThrowIsIsolated(): void
    {
        $plan = TaskPlan::singleChatPlan('en');
        $runner = $this->runner(function (): NodeResult {
            throw new \RuntimeException('boom');
        });

        $result = $this->executor($runner)->execute($plan, $this->context());

        self::assertTrue($result['all_failed']);
        self::assertSame('failed', $result['node_statuses']['n1']);
        // Best-effort content rather than a crash.
        self::assertNotSame('', $result['content']);
    }

    /**
     * A user cancel is the ONE throw that must not be isolated: ending the turn
     * is the point. Swallowing it into a failed node dropped the `cancelled`
     * marker, and the caller's failure path then wrote a second assistant card
     * with raw English text for a single Stop click (#1501).
     */
    #[DataProvider('executionModes')]
    public function testUserCancellationEndsTheWholeTurnInsteadOfFailingOneNode(bool $parallel): void
    {
        $runner = $this->runner(function (): NodeResult {
            throw new StreamCancelledException('Stream cancelled by user');
        });

        $this->expectException(StreamCancelledException::class);

        $this->executor($runner, parallel: $parallel)
            ->execute(TaskPlan::singleChatPlan('en'), $this->context());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function executionModes(): iterable
    {
        yield 'sequential' => [false];
        yield 'parallel' => [true];
    }

    public function testProgressCallbackEmitsPerNodeStateUpdates(): void
    {
        $plan = TaskPlan::singleChatPlan('en');
        $runner = $this->runner(fn (): NodeResult => NodeResult::ok('hi'));

        $states = [];
        $this->executor($runner)->execute($plan, $this->context(), function (array $e) use (&$states): void {
            if ('task_update' === $e['status']) {
                $states[] = $e['metadata']['state'];
            }
        });

        self::assertContains('running', $states);
        self::assertContains('done', $states);
    }

    public function testProgressCallbackEmitsTaskFileForMediaNode(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'text2sound']],
        ]);
        $runner = $this->runner(fn (): NodeResult => NodeResult::ok(null, [['path' => '/api/v1/files/uploads/x.mp3', 'type' => 'audio']]));

        $fileEvents = [];
        $this->executor($runner)->execute($plan, $this->context(), function (array $e) use (&$fileEvents): void {
            if ('task_file' === $e['status']) {
                $fileEvents[] = $e['metadata'];
            }
        });

        self::assertCount(1, $fileEvents);
        self::assertSame('audio', $fileEvents[0]['type']);
        self::assertSame('n1', $fileEvents[0]['node_id']);
    }

    public function testStreamingChunkSinkTagsCurrentNode(): void
    {
        $plan = TaskPlan::singleChatPlan('en');
        // A runner that streams two chunks via the context sink.
        $runner = $this->runner(function ($node, NodeContext $ctx): NodeResult {
            $ctx->streamChunk('Hel');
            $ctx->streamChunk('lo');

            return NodeResult::ok('Hello');
        });

        $chunks = [];
        $this->executor($runner)->execute($plan, $this->context(), function (array $e) use (&$chunks): void {
            if ('task_chunk' === $e['status']) {
                $chunks[] = $e['metadata'];
            }
        });

        self::assertSame([['node_id' => 'n1', 'chunk' => 'Hel'], ['node_id' => 'n1', 'chunk' => 'lo']], $chunks);
    }

    public function testBatchTextResultEmitsFinalChunkBeforeDoneState(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n1',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
            ],
        ]);
        $runner = $this->runner(fn (): NodeResult => NodeResult::ok('Complete extracted text'));

        $events = [];
        $this->executor($runner)->execute($plan, $this->context(), function (array $event) use (&$events): void {
            $events[] = $event;
        });

        $chunkEvents = array_values(array_filter($events, static fn (array $event): bool => 'task_chunk' === $event['status']));
        self::assertSame([
            [
                'node_id' => 'n1',
                'chunk' => 'Complete extracted text',
            ],
        ], array_column($chunkEvents, 'metadata'));

        self::assertSame(['task_update', 'task_chunk', 'task_update'], array_column($events, 'status'));
    }

    // ---- Sprint 4: parallel mode ----

    private function dogMp3Plan(): TaskPlan
    {
        return TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n4',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a dog']],
                ['id' => 'n2', 'capability' => 'summarize', 'inputs' => ['text' => '$message.text']],
                ['id' => 'n3', 'capability' => 'text2sound', 'depends_on' => ['n2'], 'inputs' => ['text' => '$n2.text']],
                ['id' => 'n4', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n3'], 'inputs' => ['text' => '$n2.text', 'attachments' => ['$n1.file', '$n3.file']]],
            ],
        ]);
    }

    /** Inline runner that handles only the text/compose nodes (media is offloaded). */
    private function textRunner(): TaskRunner
    {
        return $this->runner(function (TaskNode $node, NodeContext $ctx): NodeResult {
            $in = $ctx->resolveInputs($node);

            return match ($node->capability) {
                Capability::Summarize => NodeResult::ok('SUMMARY'),
                Capability::ComposeReply => NodeResult::ok(is_string($in['text']) ? $in['text'] : '', array_values(array_filter((array) ($in['attachments'] ?? []), 'is_array'))),
                default => NodeResult::failed('media must be offloaded, not run inline: '.$node->capability->value),
            };
        });
    }

    public function testParallelOffloadsMediaAndRunsTextInline(): void
    {
        $dispatcher = $this->dispatcher(function (MediaNodeRequest $req): NodeResult {
            $type = 'text2sound' === $req->capability ? 'audio' : 'image';

            return NodeResult::ok(null, [['path' => '/api/v1/files/uploads/'.$req->nodeId.'.'.$type, 'type' => $type]]);
        });

        $result = $this->executor($this->textRunner(), parallel: true, dispatcher: $dispatcher)
            ->execute($this->dogMp3Plan(), $this->context());

        self::assertFalse($result['partial_failure']);
        self::assertSame(['n1' => 'done', 'n2' => 'done', 'n3' => 'done', 'n4' => 'done'], $result['node_statuses']);
        self::assertSame('SUMMARY', $result['content']);
        // Both media files (image from n1, audio from n3) gathered by compose.
        $types = array_map(static fn ($f) => $f['type'], $result['files']);
        sort($types);
        self::assertSame(['audio', 'image'], $types);
    }

    public function testParallelMediaFailureIsIsolated(): void
    {
        // Image node fails; its dependent compose is skipped, but the summary survives.
        $dispatcher = $this->dispatcher(function (MediaNodeRequest $req): NodeResult {
            return 'image_generation' === $req->capability
                ? NodeResult::failed('provider 500')
                : NodeResult::ok(null, [['path' => '/x.mp3', 'type' => 'audio']]);
        });

        $result = $this->executor($this->textRunner(), parallel: true, dispatcher: $dispatcher)
            ->execute($this->dogMp3Plan(), $this->context());

        self::assertSame('failed', $result['node_statuses']['n1']);
        self::assertSame('done', $result['node_statuses']['n2']);
        self::assertSame('skipped', $result['node_statuses']['n4']);
        self::assertTrue($result['partial_failure']);
        self::assertFalse($result['all_failed']);
        self::assertSame('SUMMARY', $result['content']); // best-effort recovery
    }

    public function testParallelRespectsConcurrencyCap(): void
    {
        // Two independent image nodes + cap=1 → never more than 1 in flight.
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a']],
                ['id' => 'n2', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'b']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n1', 'n2'], 'inputs' => ['attachments' => ['$n1.file', '$n2.file']]],
            ],
        ]);

        $concurrent = 0;
        $maxConcurrent = 0;
        $dispatcher = new class($concurrent, $maxConcurrent) implements MediaNodeDispatcher {
            public function __construct(private int &$concurrent, private int &$max)
            {
            }

            public function dispatch(MediaNodeRequest $request): MediaNodeJob
            {
                ++$this->concurrent;
                $this->max = max($this->max, $this->concurrent);
                $concurrentRef = &$this->concurrent;

                return new class($concurrentRef, $request->nodeId) implements MediaNodeJob {
                    public function __construct(private int &$concurrent, private string $nodeId)
                    {
                    }

                    public function wait(int $timeoutSeconds): NodeResult
                    {
                        --$this->concurrent;

                        return NodeResult::ok(null, [['path' => '/'.$this->nodeId.'.png', 'type' => 'image']]);
                    }

                    public function cancel(): void
                    {
                    }
                };
            }
        };

        $result = $this->executor($this->textRunner(), parallel: true, dispatcher: $dispatcher, cap: 1)
            ->execute($plan, $this->context());

        self::assertSame('done', $result['node_statuses']['n1']);
        self::assertSame('done', $result['node_statuses']['n2']);
        self::assertLessThanOrEqual(1, $maxConcurrent, 'cap=1 must never run two media nodes at once');
    }

    public function testParallelRequestCarriesMessageContext(): void
    {
        // The subprocess needs the message id, thread snapshot and options to
        // reload attachments (pic2pic) — assert they survive into the request.
        $captured = null;
        $dispatcher = $this->dispatcher(function (MediaNodeRequest $req) use (&$captured): NodeResult {
            $captured = $req;

            return NodeResult::ok(null, [['path' => '/n1.png', 'type' => 'image']]);
        });

        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a dog']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['attachments' => ['$n1.file']]],
            ],
        ]);

        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(4711);
        $message->method('getText')->willReturn('draw a dog');
        $thread = [['role' => 'user', 'content' => 'earlier turn']];
        $context = new NodeContext($message, $thread, 1, ['language' => 'en'], ['quality' => 'high']);

        $this->executor($this->textRunner(), parallel: true, dispatcher: $dispatcher)
            ->execute($plan, $context);

        self::assertInstanceOf(MediaNodeRequest::class, $captured);
        self::assertSame(4711, $captured->messageId);
        self::assertSame([['role' => 'user', 'content' => 'earlier turn']], $captured->thread);
        self::assertSame(['quality' => 'high'], $captured->options);
    }

    public function testAbortCancelsInflightMediaJobs(): void
    {
        // The streaming client disconnecting surfaces as a throw from the
        // progress callback. Any in-flight media subprocess must be cancelled
        // before the exception propagates (cost/resource leak otherwise).
        $cancelled = [];
        $onCancel = function (string $nodeId) use (&$cancelled): void {
            $cancelled[] = $nodeId;
        };
        $dispatcher = new class($onCancel) implements MediaNodeDispatcher {
            /** @param callable(string): void $onCancel */
            public function __construct(private $onCancel)
            {
            }

            public function dispatch(MediaNodeRequest $request): MediaNodeJob
            {
                return new class($this->onCancel, $request->nodeId) implements MediaNodeJob {
                    /** @param callable(string): void $onCancel */
                    public function __construct(private $onCancel, private string $nodeId)
                    {
                    }

                    public function wait(int $timeoutSeconds): NodeResult
                    {
                        return NodeResult::ok(null, [['path' => '/'.$this->nodeId.'.png', 'type' => 'image']]);
                    }

                    public function cancel(): void
                    {
                        ($this->onCancel)($this->nodeId);
                    }
                };
            }
        };

        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a dog']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['attachments' => ['$n1.file']]],
            ],
        ]);

        // First progress event arrives after n1 was dispatched ('running') —
        // throwing there simulates the disconnected SSE client.
        $progress = static function (array $e): void {
            if ('task_update' === $e['status'] && 'running' === $e['metadata']['state']) {
                throw new \RuntimeException('client disconnected');
            }
        };

        try {
            $this->executor($this->textRunner(), parallel: true, dispatcher: $dispatcher)
                ->execute($plan, $this->context(), $progress);
            self::fail('abort must propagate');
        } catch (\RuntimeException) {
            // expected
        }

        self::assertSame(['n1'], $cancelled);
    }

    // ---- Failure metadata on task_update (per-task error + retry payload) ----

    /**
     * @param list<array<string, mixed>> $events
     *
     * @return array<string, mixed>|null first task_update metadata matching the state
     */
    private function firstUpdateWithState(array $events, string $state): ?array
    {
        foreach ($events as $metadata) {
            if (($metadata['state'] ?? null) === $state) {
                return $metadata;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>> captured task_update metadata payloads
     */
    private function collectUpdates(DagExecutor $executor, TaskPlan $plan): array
    {
        $updates = [];
        $executor->execute($plan, $this->context(), function (array $e) use (&$updates): void {
            if ('task_update' === $e['status']) {
                $updates[] = $e['metadata'];
            }
        });

        return $updates;
    }

    public function testFailedNodeEmitsTruncatedErrorWithoutRetryPayload(): void
    {
        $longError = str_repeat('e', 300);
        $runner = $this->runner(fn (): NodeResult => NodeResult::failed($longError));

        $updates = $this->collectUpdates($this->executor($runner), TaskPlan::singleChatPlan('en'));
        $failed = $this->firstUpdateWithState($updates, 'failed');

        self::assertNotNull($failed);
        self::assertSame(str_repeat('e', 240), $failed['error']);
        // Non-media node: no retry payload.
        self::assertArrayNotHasKey('prompt', $failed);
        self::assertArrayNotHasKey('media_type', $failed);
    }

    public function testFailedMediaNodeEmitsPromptAndMediaTypeForRetry(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n1',
            'tasks' => [['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a dog in the rain']]],
        ]);
        $runner = $this->runner(fn (): NodeResult => NodeResult::failed('provider 500'));

        $failed = $this->firstUpdateWithState($this->collectUpdates($this->executor($runner), $plan), 'failed');

        self::assertNotNull($failed);
        self::assertSame('provider 500', $failed['error']);
        self::assertSame('image', $failed['media_type']);
        self::assertSame('a dog in the rain', $failed['prompt']);
    }

    public function testSkippedNodeEmitsDependencyErrorWithoutRetryPayload(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1']],
            ],
        ]);
        $runner = $this->runner(fn (TaskNode $node): NodeResult => match ($node->capability) {
            Capability::ExtractText => NodeResult::failed('tika down'),
            default => NodeResult::ok('should be skipped'),
        });

        $skipped = $this->firstUpdateWithState($this->collectUpdates($this->executor($runner), $plan), 'skipped');

        self::assertNotNull($skipped);
        self::assertSame('n2', $skipped['node_id']);
        self::assertSame('Skipped because an earlier step did not finish.', $skipped['error']);
        self::assertArrayNotHasKey('prompt', $skipped);
    }

    public function testASkippedStepSaysWhyInTheRunsLanguage(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'de', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1']],
                ['id' => 'n3', 'capability' => 'chat', 'depends_on' => ['n2']],
            ],
        ]);
        $runner = $this->runner(static fn (TaskNode $node): NodeResult => NodeResult::failed('Synaplan found no text in scan.png.'));
        $context = $this->context('de');

        $this->executor($runner)->execute($plan, $context);

        self::assertSame('Übersprungen, weil ein vorheriger Schritt nicht fertig wurde.', $context->getResult('n2')?->error);
        self::assertSame('Übersprungen, weil ein vorheriger Schritt nicht fertig wurde.', $context->getResult('n3')?->error);
    }

    /**
     * A Saved Task run has no message of now: the reason follows the account
     * language of the task's owner, as the rest of its sentences do. A resumed
     * run has no classification either.
     *
     * @param array<string, mixed>|null $classification
     */
    #[DataProvider('savedTaskRunsOfAGermanAccount')]
    public function testASkippedStepOfASavedTaskRunSaysWhyInTheAccountLanguage(bool $parallel, ?array $classification): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1']],
                ['id' => 'n3', 'capability' => 'chat', 'depends_on' => ['n2']],
            ],
        ]);
        $runner = $this->runner(static fn (TaskNode $node): NodeResult => NodeResult::failed('Synaplan found no text in scan.png.'));
        $context = $this->context('en', ['saved_task' => true] + ReplyLanguage::optionFor('de'), $classification);

        $this->executor($runner, parallel: $parallel)->execute($plan, $context);

        self::assertSame('Übersprungen, weil ein vorheriger Schritt nicht fertig wurde.', $context->getResult('n2')?->error);
        self::assertSame('Übersprungen, weil ein vorheriger Schritt nicht fertig wurde.', $context->getResult('n3')?->error);
    }

    /** @return iterable<string, array{bool, array<string, mixed>|null}> */
    public static function savedTaskRunsOfAGermanAccount(): iterable
    {
        yield 'one step after the other, instruction classified as English' => [false, ['language' => 'en']];
        yield 'side by side, instruction classified as English' => [true, ['language' => 'en']];
        yield 'one step after the other, resumed without a classification' => [false, []];
        yield 'side by side, resumed without a classification' => [true, []];
    }

    public function testASkippedStepOfAChatTurnKeepsTheLanguageOfTheMessage(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'extract_text'],
                ['id' => 'n2', 'capability' => 'summarize', 'depends_on' => ['n1']],
            ],
        ]);
        $runner = $this->runner(static fn (TaskNode $node): NodeResult => NodeResult::failed('Synaplan found no text in scan.png.'));
        // The account language of a chat turn is not the run's: the person typed the message now.
        $context = $this->context('en', ReplyLanguage::optionFor('de'));

        $this->executor($runner)->execute($plan, $context);

        self::assertSame('Skipped because an earlier step did not finish.', $context->getResult('n2')?->error);
    }

    public function testParallelFailedMediaNodeEmitsRetryPayload(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'image_generation', 'inputs' => ['prompt' => 'a dog']],
                ['id' => 'n2', 'capability' => 'compose_reply', 'depends_on' => ['n1'], 'inputs' => ['attachments' => ['$n1.file']]],
            ],
        ]);
        $dispatcher = $this->dispatcher(fn (): NodeResult => NodeResult::failed('gpu oom'));

        $updates = [];
        $this->executor($this->textRunner(), parallel: true, dispatcher: $dispatcher)
            ->execute($plan, $this->context(), function (array $e) use (&$updates): void {
                if ('task_update' === $e['status']) {
                    $updates[] = $e['metadata'];
                }
            });

        $failed = $this->firstUpdateWithState($updates, 'failed');
        self::assertNotNull($failed);
        self::assertSame('n1', $failed['node_id']);
        self::assertSame('gpu oom', $failed['error']);
        self::assertSame('image', $failed['media_type']);
        self::assertSame('a dog', $failed['prompt']);
    }

    public function testParallelAndSequentialProduceSameResult(): void
    {
        $dispatcher = $this->dispatcher(function (MediaNodeRequest $req): NodeResult {
            $type = 'text2sound' === $req->capability ? 'audio' : 'image';

            return NodeResult::ok(null, [['path' => '/'.$req->nodeId.'.'.$type, 'type' => $type]]);
        });

        // Sequential runner must also handle media inline (no dispatch in seq mode).
        $seqRunner = $this->runner(function (TaskNode $node, NodeContext $ctx): NodeResult {
            $in = $ctx->resolveInputs($node);

            return match ($node->capability) {
                Capability::Summarize => NodeResult::ok('SUMMARY'),
                Capability::ImageGeneration => NodeResult::ok(null, [['path' => '/n1.image', 'type' => 'image']]),
                Capability::Text2Sound => NodeResult::ok(null, [['path' => '/n3.audio', 'type' => 'audio']]),
                Capability::ComposeReply => NodeResult::ok(is_string($in['text']) ? $in['text'] : '', array_values(array_filter((array) ($in['attachments'] ?? []), 'is_array'))),
                default => NodeResult::failed('x'),
            };
        });

        $seq = $this->executor($seqRunner, parallel: false)->execute($this->dogMp3Plan(), $this->context());
        $par = $this->executor($this->textRunner(), parallel: true, dispatcher: $dispatcher)->execute($this->dogMp3Plan(), $this->context());

        self::assertSame($seq['node_statuses'], $par['node_statuses']);
        self::assertSame($seq['content'], $par['content']);
        self::assertSame(
            array_map(static fn ($f) => $f['type'], $seq['files']),
            array_map(static fn ($f) => $f['type'], $par['files']),
        );
    }

    public function testAnswerNodeRunsWhenDataNodeReportsAnError(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch'],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $ran = [];
        $runner = $this->runner(function (TaskNode $node) use (&$ran): NodeResult {
            $ran[] = $node->id;

            return match ($node->capability) {
                Capability::McpFetch => NodeResult::reportableFailure(
                    'Company CRM reported an error: NotFound',
                    ['query' => 'Company CRM · search_customers'],
                ),
                Capability::Chat => NodeResult::ok('The bucket was not found.'),
                default => NodeResult::failed('unexpected '.$node->capability->value),
            };
        });

        $result = $this->executor($runner)->execute($plan, $this->context());

        self::assertSame(['n1', 'n2'], $ran);
        self::assertFalse($result['all_failed']);
        self::assertSame('failed', $result['node_statuses']['n1']);
        self::assertSame('done', $result['node_statuses']['n2']);
        self::assertSame('The bucket was not found.', $result['content']);
    }

    public function testParallelAnswerNodeRunsWhenDataNodeReportsAnError(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch'],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $runner = $this->runner(function (TaskNode $node): NodeResult {
            return match ($node->capability) {
                Capability::McpFetch => NodeResult::reportableFailure('NotFound', ['query' => 'Backblaze · s3_head_bucket']),
                Capability::Chat => NodeResult::ok('Not found.'),
                default => NodeResult::failed('unexpected'),
            };
        });

        $result = $this->executor($runner, parallel: true)->execute($plan, $this->context());

        self::assertFalse($result['all_failed']);
        self::assertSame('done', $result['node_statuses']['n2']);
        self::assertSame('Not found.', $result['content']);
    }

    public function testActionNodeStillSkipsOnReportableFailure(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch'],
                ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => ['n1']],
            ],
        ]);
        $ran = [];
        $runner = $this->runner(function (TaskNode $node) use (&$ran): NodeResult {
            $ran[] = $node->id;

            return NodeResult::reportableFailure('NotFound');
        });

        $result = $this->executor($runner)->execute($plan, $this->context());

        self::assertSame(['n1'], $ran);
        self::assertSame('skipped', $result['node_statuses']['n2']);
        self::assertTrue($result['all_failed']);
    }

    public function testMixedLookupStillRunsTheAnswer(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch'],
                ['id' => 'n2', 'capability' => 'mcp_fetch'],
                ['id' => 'n3', 'capability' => 'chat', 'depends_on' => ['n1', 'n2']],
            ],
        ]);
        $runner = $this->runner(function (TaskNode $node): NodeResult {
            return match ($node->id) {
                'n1' => NodeResult::ok('real-bucket exists'),
                'n2' => NodeResult::reportableFailure('NotFound: does-not-exist-123'),
                'n3' => NodeResult::ok('real-bucket exists. does-not-exist-123 was not found.'),
                default => NodeResult::failed('unexpected'),
            };
        });

        $result = $this->executor($runner)->execute($plan, $this->context());

        self::assertFalse($result['all_failed']);
        self::assertSame('done', $result['node_statuses']['n1']);
        self::assertSame('failed', $result['node_statuses']['n2']);
        self::assertSame('done', $result['node_statuses']['n3']);
        self::assertSame('real-bucket exists. does-not-exist-123 was not found.', $result['content']);
    }

    public function testStoppedDependencyStillSkipsTheAnswer(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'condition'],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1']],
            ],
        ]);
        $ran = [];
        $runner = $this->runner(function (TaskNode $node) use (&$ran): NodeResult {
            $ran[] = $node->id;

            return NodeResult::stopped('Condition was not met');
        });

        $result = $this->executor($runner)->execute($plan, $this->context());

        self::assertSame(['n1'], $ran);
        self::assertSame('skipped', $result['node_statuses']['n2']);
    }

    public function testAStepAfterAnUnmetConditionDoesNotBlameAFailure(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'condition'],
                ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => ['n1']],
                ['id' => 'n3', 'capability' => 'chat', 'depends_on' => ['n2']],
            ],
        ]);
        $runner = $this->runner(static fn (TaskNode $node): NodeResult => NodeResult::stopped('Condition was not met'));
        $context = $this->context();

        $this->executor($runner)->execute($plan, $context);

        self::assertSame('Skipped because the condition was not met.', $context->getResult('n2')?->error);
        self::assertSame('Skipped because the condition was not met.', $context->getResult('n3')?->error);
    }

    public function testAnEmptyReadIsBroadenedBeforeTheAnswer(): void
    {
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch', 'inputs' => ['arguments' => ['query' => 'Metadsit']], 'params' => ['tool' => 'notion-search']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $relaxer = $this->createMock(QueryRelaxer::class);
        $relaxer->method('suggest')->willReturn(['query' => 'Metadist']);
        $relaxer->method('broaden')->willReturn(null);
        $recovery = new SearchRecovery(new EmptyResultDetector(), $relaxer, new NullLogger());

        $runner = $this->runner(function (TaskNode $node): NodeResult {
            if (Capability::Chat === $node->capability) {
                return NodeResult::ok('Found the Metadist page.');
            }
            $query = is_array($node->inputs['arguments'] ?? null) ? ($node->inputs['arguments']['query'] ?? '') : '';

            return 'Metadist' === $query
                ? NodeResult::ok('{"results":[{"title":"Metadist"}]}', [], ['query' => 'Notion · notion-search'])
                : NodeResult::ok('{"results":[]}', [], ['query' => 'Notion · notion-search']);
        });

        $events = [];
        $result = $this->executor($runner, recovery: $recovery)->execute(
            $plan,
            $this->context(),
            static function (array $event) use (&$events): void {
                $events[] = $event;
            },
        );

        self::assertSame('Found the Metadist page.', $result['content']);
        self::assertSame('done', $result['node_statuses']['n1']);
        $retrying = array_values(array_filter(
            $events,
            static fn (array $event): bool => true === ($event['metadata']['retrying'] ?? false),
        ));
        self::assertSame('Metadist', $retrying[0]['metadata']['query'] ?? null);
        $cards = $result['metadata']['task_plan_render']['cards'] ?? [];
        self::assertSame('Metadist', $cards[0]['recovery']['matched_query'] ?? null);
    }

    public function testARefusedReadIsCorrectedOnceBeforeTheAnswer(): void
    {
        $sent = ['aggregations' => [['field' => 'audio.artist', 'metric' => 'sum']]];
        $corrected = ['aggregations' => [['field' => 'audio.artist', 'subAggregations' => [['field' => 'audio.duration', 'metric' => 'sum']]]]];
        $plan = TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'mcp_fetch', 'inputs' => ['arguments' => $sent], 'params' => ['server_id' => 95, 'tool' => 'search']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);
        $runner = $this->runner(static function (TaskNode $node, NodeContext $context) use ($sent): NodeResult {
            if (Capability::Chat === $node->capability) {
                return NodeResult::ok('Rammstein plays longest: '.$context->resolveInputs($node)['text']);
            }
            if ($node->inputs['arguments'] === $sent) {
                return NodeResult::reportableFailure('OpenCloud reported an error: metric aggregation needs a numeric field', [
                    'query' => 'OpenCloud · search',
                    ToolCallRecovery::META => ['arguments' => $sent, 'error' => 'metric aggregation needs a numeric field', 'problems' => []],
                ]);
            }

            return NodeResult::ok('Rammstein: 1403840', [], ['query' => 'OpenCloud · search']);
        });
        $repair = $this->createMock(ToolArgumentRepair::class);
        $repair->expects(self::once())->method('correct')->willReturn($corrected);
        $server = (new McpServerConfig())->setUserId(4)->setName('OpenCloud')->setUrl('http://opencloud-mcp:8090/mcp')->setEnabled(true);
        (new \ReflectionProperty($server, 'id'))->setValue($server, 95);
        $servers = $this->createMock(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturn($server);
        $registry = $this->createMock(McpToolRegistry::class);
        $registry->method('refresh')->willReturn([['name' => 'search', 'description' => 'Search', 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]]]);
        $executor = new DagExecutor(
            new RunnerRegistry([$runner]),
            new ResultAssembler(),
            $this->dispatcher(),
            $this->config(false, 3),
            $this->createMock(LoggerInterface::class),
            $this->passthroughRecovery(),
            new ToolCallRecovery($repair, $servers, $registry, new NullLogger()),
        );

        $events = [];
        $result = $executor->execute($plan, $this->context(), static function (array $event) use (&$events): void {
            $events[] = $event;
        });

        self::assertSame('Rammstein plays longest: Rammstein: 1403840', $result['content']);
        self::assertSame('done', $result['node_statuses']['n1']);
        $retrying = array_values(array_filter($events, static fn (array $event): bool => true === ($event['metadata']['retrying'] ?? false)));
        self::assertCount(1, $retrying);
        self::assertSame('n1', $retrying[0]['metadata']['node_id']);
        $cards = $result['metadata']['task_plan_render']['cards'] ?? [];
        self::assertSame(json_encode(['arguments' => $corrected], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), $cards[0]['step_input'] ?? null, 'the card shows the call that ran');
    }
}
