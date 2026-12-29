<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\SavedTask;
use PHPUnit\Framework\TestCase;

final class SavedTaskTriggerTest extends TestCase
{
    public function testAcceptsEveryImplementedTriggerType(): void
    {
        $task = new SavedTask(1, 42, 'Meeting requests from mail');

        foreach (SavedTask::TRIGGER_TYPES as $type) {
            $task->setTrigger($type, null);
            self::assertSame($type, $task->getTriggerType());
        }
    }

    public function testAcceptsWebhookTriggerNowThatIngressExists(): void
    {
        $task = new SavedTask(1, 42, 'Meeting requests from mail');
        $task->setTrigger(SavedTask::TRIGGER_WEBHOOK, ['token' => 'abc']);

        self::assertSame(SavedTask::TRIGGER_WEBHOOK, $task->getTriggerType());
        self::assertContains(SavedTask::TRIGGER_WEBHOOK, SavedTask::TRIGGER_TYPES);
    }

    public function testAnEmptyConfigIsStoredAsNull(): void
    {
        $task = new SavedTask(1, 42, 'Meeting requests from mail');
        $task->setTrigger(SavedTask::TRIGGER_MANUAL, []);

        self::assertNull($task->getTriggerConfig());
    }

    public function testTheStoredStepsFollowANewTrigger(): void
    {
        $task = new SavedTask(1, 42, 'Contract check');
        $steps = [['id' => 'step_1', 'capability' => 'chat', 'depends_on' => [], 'params' => []]];
        $task->setGraph(['version' => 1, 'trigger' => ['type' => SavedTask::TRIGGER_MANUAL], 'nodes' => $steps, 'reply_node' => 'step_1']);

        $task->setTrigger(SavedTask::TRIGGER_FILE_EVENT, ['watch_id' => 7]);

        $graph = $task->getGraph();
        self::assertIsArray($graph);
        self::assertSame(['type' => SavedTask::TRIGGER_FILE_EVENT], $graph['trigger'], 'The steps still name the old trigger, so a start would not read them (#4128).');
        self::assertSame($steps, $graph['nodes']);
        self::assertSame('step_1', $graph['reply_node']);
    }

    public function testATaskWithoutStepsGetsNoneFromANewTrigger(): void
    {
        $task = new SavedTask(1, 42, 'Contract check');
        $task->setTrigger(SavedTask::TRIGGER_FILE_EVENT, ['watch_id' => 7]);

        self::assertNull($task->getGraph());
    }
}
