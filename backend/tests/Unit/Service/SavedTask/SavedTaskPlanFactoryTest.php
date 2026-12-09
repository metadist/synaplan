<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\SavedTask;
use App\Service\Multitask\Plan\Capability;
use App\Service\SavedTask\Graph\SavedTaskGraphValidator;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\SavedTask\WorkflowsConfig;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\TestCase;

final class SavedTaskPlanFactoryTest extends TestCase
{
    public function testAuthoredUrlFetchKeepsInputs(): void
    {
        $task = new SavedTask(1, 12, 'Read the page');
        $task->setGraph([
            'version' => 1,
            'trigger' => ['type' => 'manual'],
            'nodes' => [
                [
                    'id' => 'n1',
                    'capability' => 'url_fetch',
                    'depends_on' => [],
                    'inputs' => ['urls' => 'https://example.com/news'],
                ],
                [
                    'id' => 'n2',
                    'capability' => 'chat',
                    'depends_on' => ['n1'],
                    'inputs' => ['text' => '$n1.text'],
                ],
            ],
        ]);

        $plan = (new SavedTaskPlanFactory(new SavedTaskGraphValidator()))->fromTask($task);

        $fetch = $plan->nodeById('n1');
        self::assertNotNull($fetch);
        self::assertSame(Capability::UrlFetch, $fetch->capability);
        self::assertSame(['urls' => 'https://example.com/news'], $fetch->inputs);

        $chat = $plan->nodeById('n2');
        self::assertNotNull($chat);
        self::assertSame(['text' => '$n1.text'], $chat->inputs);
        self::assertSame('12', $chat->params['prompt_id'] ?? null);
    }

    public function testDeclaredReplyNodeWinsOverTheLastStep(): void
    {
        // A captured chat plan answers with the chat step; the trailing
        // email_me confirmation must not become the reply just because it is
        // last in the list.
        $task = new SavedTask(1, 12, 'Stock mail');
        $task->setGraph([
            'version' => 1,
            'trigger' => ['type' => 'manual'],
            'reply_node' => 'n2',
            'nodes' => [
                ['id' => 'n1', 'capability' => 'url_fetch', 'depends_on' => [], 'inputs' => ['urls' => 'https://example.com/stock']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
                ['id' => 'n3', 'capability' => 'email_me', 'depends_on' => ['n2'], 'inputs' => ['text' => '$n2.text']],
            ],
        ]);

        $plan = (new SavedTaskPlanFactory(new SavedTaskGraphValidator()))->fromTask($task);

        self::assertSame('n2', $plan->replyNode);
        self::assertCount(3, $plan->nodes);
    }

    public function testUnknownDeclaredReplyNodeFallsBackToTheLastStep(): void
    {
        $task = new SavedTask(1, 12, 'Stock mail');
        $task->setGraph([
            'version' => 1,
            'trigger' => ['type' => 'manual'],
            'reply_node' => 'missing',
            'nodes' => [
                ['id' => 'n1', 'capability' => 'url_fetch', 'depends_on' => [], 'inputs' => ['urls' => 'https://example.com/stock']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]);

        $plan = (new SavedTaskPlanFactory(new SavedTaskGraphValidator()))->fromTask($task);

        self::assertSame('n2', $plan->replyNode);
    }

    public function testAWaitingRunOfATaskWithoutStepsGoesOnWithItsOwnPlan(): void
    {
        $factory = new SavedTaskPlanFactory(new SavedTaskGraphValidator());
        $snapshot = [SavedTaskPlanFactory::RUN_PLAN => [
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'research', 'params' => ['question' => 'eu ai act', 'depth' => 'quick']],
                ['id' => 'n2', 'capability' => 'chat', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text']],
            ],
        ]];

        $planned = $factory->forRun(new SavedTask(1, 12, 'Research by the planner'), $snapshot);
        self::assertSame(Capability::Research, $planned->nodeById('n1')?->capability);
        self::assertSame('n2', $planned->replyNode);

        $fresh = $factory->forRun(new SavedTask(1, 12, 'Research by the planner'), null);
        self::assertSame([Capability::Chat], array_map(static fn ($node) => $node->capability, $fresh->nodes));

        $withSteps = new SavedTask(1, 12, 'Edited steps');
        $withSteps->setGraph([
            'version' => 1,
            'trigger' => ['type' => 'manual'],
            'nodes' => [['id' => 'n1', 'capability' => 'chat', 'depends_on' => [], 'inputs' => ['text' => 'Hello']]],
        ]);
        self::assertSame(Capability::Chat, $factory->forRun($withSteps, $snapshot)->nodeById('n1')?->capability, 'A task with steps must rebuild them, so an edited step is noticed.');
    }

    public function testFixtureCorpusCompiles(): void
    {
        $config = $this->createMock(WorkflowsConfig::class);
        $config->method('isBuilderEnabled')->willReturn(true);
        $ssrf = $this->createMock(SsrfGuard::class);
        $ssrf->method('isBlockedUrl')->willReturn(false);
        $factory = new SavedTaskPlanFactory(new SavedTaskGraphValidator($config, $ssrf));

        $dir = dirname(__DIR__, 3).'/Fixtures/saved_task_graphs';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $graph = json_decode((string) file_get_contents($file), true);
            self::assertIsArray($graph, $file);
            $trigger = is_string($graph['trigger']['type'] ?? null) ? $graph['trigger']['type'] : 'manual';
            $task = new SavedTask(1, 12, basename($file));
            $task->setTrigger($trigger, match ($trigger) {
                SavedTask::TRIGGER_SCHEDULE => ['kind' => 'weekly', 'at' => '08:00'],
                SavedTask::TRIGGER_WEBHOOK => ['token' => 'fixture-token'],
                default => null,
            });
            $task->setGraph($graph);
            $plan = $factory->fromTask($task);
            self::assertNotEmpty($plan->nodes, basename($file));
        }
    }
}
