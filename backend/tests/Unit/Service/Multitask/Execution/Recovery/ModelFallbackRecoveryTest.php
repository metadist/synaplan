<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Recovery;

use App\Entity\Message;
use App\Service\Exception\StreamCancelledException;
use App\Service\Media\MediaCancellationStore;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Recovery\FallbackModels;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRecovery;
use App\Service\Multitask\Execution\Recovery\ModelFallbackRunner;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Execution\TurnStop;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Tests\Support\RecordingFallbackRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class ModelFallbackRecoveryTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-08 10:00:00');
    }

    public function testTheNextModelThatDeliversEndsTheSearch(): void
    {
        $runner = $this->runner(static fn (int $modelId): NodeResult => 6 === $modelId
            ? NodeResult::ok('Created plan.docx', [['path' => '/api/v1/files/uploads/1/plan.docx']])
            : self::failure(true, 'openai', $modelId));
        $announced = 0;

        $result = $this->recovery([5, 6])->recover(
            $runner,
            $this->node(),
            $this->context(),
            self::failure(true, 'google'),
            static function () use (&$announced): void {
                ++$announced;
            },
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame([5, 6], $runner->models);
        self::assertSame(2, $announced);
        self::assertSame(['model_id' => 6, 'attempts' => 2], $result->metadata[ModelFallbackRecovery::META_FALLBACK]);
        self::assertSame('/api/v1/files/uploads/1/plan.docx', $result->files[0]['path']);
    }

    public function testTheFailedProviderAndModelAreHandedToTheModelList(): void
    {
        $models = $this->createMock(FallbackModels::class);
        $models->expects(self::once())->method('after')->with(7, 'google', 31, [])->willReturn([]);
        $failed = self::failure(true, 'google', 31);

        $result = (new ModelFallbackRecovery($models, new NullLogger(), $this->clock))->recover(
            $this->runner(static fn (): NodeResult => NodeResult::ok('unused')),
            $this->node(),
            $this->context(7),
            $failed,
        );

        self::assertSame($failed, $result);
    }

    public function testAStepThatNeedsVisionHandsThatOn(): void
    {
        $models = $this->createMock(FallbackModels::class);
        $models->expects(self::once())->method('after')->with(7, 'google', 31, ['vision'])->willReturn([]);
        $failed = NodeResult::explainedFailure('I could not create the document.', [
            ModelFallbackRunner::META_FAILURE => [
                'retryable' => true,
                'provider' => 'google',
                'model_id' => 31,
                'features' => ['vision'],
            ],
        ]);

        $result = (new ModelFallbackRecovery($models, new NullLogger(), $this->clock))->recover(
            $this->runner(static fn (): NodeResult => NodeResult::ok('unused')),
            $this->node(),
            $this->context(7),
            $failed,
        );

        self::assertSame($failed, $result);
    }

    public function testAFailureAnotherModelCannotFixIsNotRepeated(): void
    {
        $runner = $this->runner(static fn (): NodeResult => NodeResult::ok('unused'));
        $failed = self::failure(false, 'google');

        $result = $this->recovery([5, 6])->recover($runner, $this->node(), $this->context(), $failed);

        self::assertSame($failed, $result);
        self::assertSame([], $runner->models);
    }

    public function testAFailureWithoutModelDetailsIsLeftAlone(): void
    {
        $runner = $this->runner(static fn (): NodeResult => NodeResult::ok('unused'));
        $failed = NodeResult::failed('The attached document has no readable text, so no new file was created.');

        $result = $this->recovery([5, 6])->recover($runner, $this->node(), $this->context(), $failed);

        self::assertSame($failed, $result);
        self::assertSame([], $runner->models);
    }

    public function testAStepThatWorkedIsLeftAlone(): void
    {
        $runner = $this->runner(static fn (): NodeResult => NodeResult::ok('unused'));
        $done = NodeResult::ok('Created plan.docx', [], [ModelFallbackRunner::META_FAILURE => ['retryable' => true]]);

        $result = $this->recovery([5, 6])->recover($runner, $this->node(), $this->context(), $done);

        self::assertSame($done, $result);
        self::assertSame([], $runner->models);
    }

    public function testARunnerThatCannotSwitchModelsIsLeftAlone(): void
    {
        $plain = new class implements TaskRunner {
            public function supportedCapabilities(): array
            {
                return [Capability::DocumentGeneration];
            }

            public function describe(): array
            {
                return [];
            }

            public function run(TaskNode $node, NodeContext $context): NodeResult
            {
                throw new \LogicException('The step must not run again.');
            }
        };
        $failed = self::failure(true, 'google');

        self::assertSame($failed, $this->recovery([5, 6])->recover($plain, $this->node(), $this->context(), $failed));
    }

    public function testTheLastFailureIsReturnedWhenEveryModelFails(): void
    {
        $runner = $this->runner(static fn (int $modelId): NodeResult => self::failure(true, 'openai', $modelId, 'No model answered: '.$modelId));

        $result = $this->recovery([5, 6])->recover($runner, $this->node(), $this->context(), self::failure(true, 'google'));

        self::assertFalse($result->isSuccessful());
        self::assertTrue($result->isExplainedFailure());
        self::assertSame('No model answered: 6', $result->error);
        self::assertSame([5, 6], $runner->models);
    }

    public function testAFallbackThatFailsForGoodStopsTheSearch(): void
    {
        $runner = $this->runner(static fn (int $modelId): NodeResult => self::failure(false, 'openai', $modelId));

        $result = $this->recovery([5, 6])->recover($runner, $this->node(), $this->context(), self::failure(true, 'google'));

        self::assertFalse($result->isSuccessful());
        self::assertSame([5], $runner->models);
    }

    public function testNoFurtherModelIsStartedOnceTheTimeIsUsedUp(): void
    {
        $clock = $this->clock;
        $runner = $this->runner(static function (int $modelId) use ($clock): NodeResult {
            $clock->sleep(ModelFallbackRecovery::BUDGET_SECONDS + 1);

            return self::failure(true, 'openai', $modelId);
        });

        $result = $this->recovery([5, 6])->recover($runner, $this->node(), $this->context(), self::failure(true, 'google'));

        self::assertFalse($result->isSuccessful());
        self::assertSame([5], $runner->models);
    }

    public function testNoOtherModelIsStartedForATurnThePersonStopped(): void
    {
        $stops = new MediaCancellationStore(new ArrayAdapter());
        $stops->requestCancel(1, 'track-7');
        $models = $this->createStub(FallbackModels::class);
        $models->method('after')->willReturn([5, 6]);
        $runner = $this->runner(static fn (): NodeResult => NodeResult::ok('unused'));
        $message = new Message();
        $message->setText('Write the plan as a Word file');
        $message->setUserId(1);
        $context = new NodeContext($message, [], 1, ['language' => 'en'], ['track_id' => 'track-7']);
        $recovery = new ModelFallbackRecovery($models, new NullLogger(), $this->clock, new TurnStop($stops));

        try {
            $recovery->recover($runner, $this->node(), $context, self::failure(true, 'google'));
            self::fail('Stop must end the turn.');
        } catch (StreamCancelledException) {
            self::assertSame([], $runner->models);
        }
    }

    /**
     * @param list<int> $modelIds
     */
    private function recovery(array $modelIds): ModelFallbackRecovery
    {
        $models = $this->createStub(FallbackModels::class);
        $models->method('after')->willReturn($modelIds);

        return new ModelFallbackRecovery($models, new NullLogger(), $this->clock);
    }

    /**
     * @param callable(int): NodeResult $withModel
     */
    private function runner(callable $withModel): RecordingFallbackRunner
    {
        return new RecordingFallbackRunner($withModel);
    }

    private static function failure(bool $retryable, ?string $provider, ?int $modelId = null, string $sentence = 'I could not create the document.'): NodeResult
    {
        return NodeResult::explainedFailure($sentence, [
            ModelFallbackRunner::META_FAILURE => ['retryable' => $retryable, 'provider' => $provider, 'model_id' => $modelId],
        ]);
    }

    private function node(): TaskNode
    {
        return new TaskNode('n2', Capability::DocumentGeneration, [], ['prompt' => 'Write the plan as a Word file']);
    }

    private function context(int $userId = 1): NodeContext
    {
        $message = new Message();
        $message->setText('Write the plan as a Word file');
        $message->setUserId($userId);

        return new NodeContext($message, [], $userId, ['language' => 'en']);
    }
}
