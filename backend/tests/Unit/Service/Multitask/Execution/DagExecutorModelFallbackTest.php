<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Parallel\MediaNodeDispatcher;
use App\Service\Multitask\Execution\Recovery\FallbackModels;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRecovery;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRunner;
use App\Service\Multitask\Execution\Recovery\SearchRecovery;
use App\Service\Multitask\Execution\ResultAssembler;
use App\Service\Multitask\Execution\Runner\ComposeReplyRunner;
use App\Service\Multitask\Execution\RunnerRegistry;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use App\Tests\Support\RecordingFallbackRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * Reported from production: a search worked, the document step ran into the
 * provider's idle limit, and the person got the raw search results with a
 * provider error on the card. The step now runs again with another model,
 * and when no model delivers, the reply is one plain sentence.
 */
final class DagExecutorModelFallbackTest extends TestCase
{
    private const SEARCH_TEXT = "Web search results. Use them as the source of truth.\n[1] Example — https://example.com";
    private const FIRST = 'I could not create the document: the AI model did not answer in time. Please try again in a few minutes.';
    private const LAST = 'I could not create the document: the AI model did not answer in time, and neither did the other models I tried. Please try again in a few minutes.';

    public function testTheDocumentIsWrittenByAnotherModelWhenTheFirstOneStalls(): void
    {
        $runner = $this->runner(static fn (int $modelId): NodeResult => NodeResult::ok(
            'Created report.docx',
            [['path' => '/api/v1/files/uploads/1/report.docx', 'type' => 'document']],
            ['model_id' => $modelId],
        ));
        $events = [];

        $result = $this->executor($runner, [40, 50])->execute($this->plan(), $this->context(), static function (array $event) use (&$events): void {
            $events[] = $event;
        });

        self::assertSame('Here is the Word document with the report.', $result['content']);
        self::assertSame('/api/v1/files/uploads/1/report.docx', $result['files'][0]['path']);
        self::assertSame(['n1' => 'done', 'n2' => 'done', 'n3' => 'done'], $result['node_statuses']);
        self::assertFalse($result['partial_failure']);
        self::assertSame([40], $runner->models);
        $retrying = array_values(array_filter($events, static fn (array $event): bool => 'model' === ($event['metadata']['retry'] ?? null)));
        self::assertCount(1, $retrying);
        self::assertSame('n2', $retrying[0]['metadata']['node_id']);
        self::assertSame('running', $retrying[0]['metadata']['state']);
        self::assertTrue($retrying[0]['metadata']['retrying']);
    }

    public function testTheReplyIsOnePlainSentenceWhenNoModelDelivers(): void
    {
        $runner = $this->runner(static fn (int $modelId): NodeResult => self::stalled(self::LAST, 'openai', $modelId));
        $events = [];

        $result = $this->executor($runner, [40, 50])->execute($this->plan(), $this->context(), static function (array $event) use (&$events): void {
            $events[] = $event;
        });

        self::assertSame(self::LAST, $result['content']);
        self::assertSame([], $result['files']);
        self::assertSame(['n1' => 'done', 'n2' => 'failed', 'n3' => 'done'], $result['node_statuses']);
        self::assertTrue($result['partial_failure']);
        self::assertFalse($result['all_failed']);
        self::assertSame([40, 50], $runner->models);
        $failed = array_values(array_filter($events, static fn (array $event): bool => 'failed' === ($event['metadata']['state'] ?? null)));
        self::assertCount(1, $failed);
        self::assertSame(self::LAST, $failed[0]['metadata']['error']);
    }

    public function testWithoutAnotherModelTheFirstSentenceIsTheReply(): void
    {
        $runner = $this->runner(static fn (): NodeResult => throw new \LogicException('No other model was offered.'));

        $result = $this->executor($runner, [])->execute($this->plan(), $this->context());

        self::assertSame(self::FIRST, $result['content']);
        self::assertStringNotContainsString('Web search results', $result['content']);
        self::assertSame([], $runner->models);
    }

    /**
     * @param list<int> $fallbackModels
     */
    private function executor(RecordingFallbackRunner $runner, array $fallbackModels): DagExecutor
    {
        $config = $this->createStub(MultitaskRoutingConfig::class);
        $config->method('isParallelEnabled')->willReturn(false);
        $config->method('maxParallel')->willReturn(3);
        $config->method('nodeTimeoutSeconds')->willReturn(120);
        $search = $this->createStub(SearchRecovery::class);
        $search->method('recover')->willReturnArgument(3);
        $models = $this->createStub(FallbackModels::class);
        $models->method('after')->willReturn($fallbackModels);

        return new DagExecutor(
            new RunnerRegistry([$runner, new ComposeReplyRunner()]),
            new ResultAssembler(),
            $this->createStub(MediaNodeDispatcher::class),
            $config,
            new NullLogger(),
            $search,
            null,
            new ModelFallbackRecovery($models, new NullLogger(), new MockClock('2026-12-08 10:00:00')),
        );
    }

    /**
     * Search answers, the document step stalls on its first model, and
     * `$withModel` decides what the next models do.
     *
     * @param callable(int): NodeResult $withModel
     */
    private function runner(callable $withModel): RecordingFallbackRunner
    {
        return new RecordingFallbackRunner(
            $withModel,
            static fn (TaskNode $node): NodeResult => Capability::WebSearch === $node->capability
                ? NodeResult::ok(self::SEARCH_TEXT)
                : self::stalled(self::FIRST, 'google', null),
            [Capability::WebSearch, Capability::DocumentGeneration],
        );
    }

    private static function stalled(string $sentence, string $provider, ?int $modelId): NodeResult
    {
        return NodeResult::explainedFailure($sentence, [
            ModelFallbackRunner::META_FAILURE => ['retryable' => true, 'provider' => $provider, 'model_id' => $modelId, 'reason' => 'timeout'],
        ]);
    }

    private function plan(): TaskPlan
    {
        return TaskPlan::fromArray([
            'version' => 1, 'language' => 'en', 'reply_node' => 'n3',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'web_search', 'inputs' => ['query' => '$message.text']],
                ['id' => 'n2', 'capability' => 'document_generation', 'depends_on' => ['n1'], 'inputs' => ['prompt' => 'Write the report from: $n1.text']],
                ['id' => 'n3', 'capability' => 'compose_reply', 'depends_on' => ['n2'], 'inputs' => ['text' => 'Here is the Word document with the report.', 'attachments' => ['$n2.file']]],
            ],
        ]);
    }

    private function context(): NodeContext
    {
        $message = new Message();
        $message->setText('Market report for 2026 as a Word file');
        $message->setUserId(1);

        return new NodeContext($message, [], 1, ['language' => 'en']);
    }
}
