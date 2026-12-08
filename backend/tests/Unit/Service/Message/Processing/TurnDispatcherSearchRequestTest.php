<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Processing;

use App\Entity\Message;
use App\Service\Message\InferenceRouter;
use App\Service\Message\Processing\TurnDispatcher;
use App\Service\ModelConfigService;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\TaskPlanExecutor;
use App\Service\Multitask\TaskPlanner;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Project\ProjectTurnContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * When the answering model may ask the turn for a web search: only where
 * its request comes back to the processor unchanged.
 */
final class TurnDispatcherSearchRequestTest extends TestCase
{
    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     */
    #[DataProvider('turns')]
    public function testTheRequestIsOnlyOfferedWhereItComesBack(bool $routing, array $options, array $classification, bool $expected): void
    {
        $multitask = $this->createStub(MultitaskRoutingConfig::class);
        $multitask->method('isRoutingEnabled')->willReturn($routing);
        $dispatcher = new TurnDispatcher(
            $this->createStub(InferenceRouter::class),
            $this->createStub(TaskPlanExecutor::class),
            $this->createStub(TaskPlanner::class),
            $this->createStub(TaskPlanStore::class),
            $multitask,
            $this->createStub(ModelConfigService::class),
            new NullLogger(),
        );

        self::assertSame($expected, $dispatcher->returnsHandlerResult(new Message(), $options, $classification));
    }

    /**
     * @return iterable<string, array{bool, array<string, mixed>, array<string, mixed>, bool}>
     */
    public static function turns(): iterable
    {
        $project = [ProjectTurnContext::TURN_OPTION => true];

        yield 'routing off' => [false, [], [], true];
        yield 'routing on, plain chat' => [true, [], ['multi_step' => false], false];
        yield 'routing on, project chat voted single-step' => [true, $project, ['multi_step' => false], true];
        yield 'routing on, project chat voted multi-step' => [true, $project, ['multi_step' => true], false];
        yield 'routing on, project chat without a vote' => [true, $project, [], false];
    }
}
