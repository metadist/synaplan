<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution;

use App\Entity\Message;
use App\Entity\SavedTaskRun;
use App\Repository\MessageRepository;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\TaskPlanStore;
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

    private function rehydrator(Message $message): NodeContextRehydrator
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturn($message);
        $store = $this->createStub(TaskPlanStore::class);
        $store->method('loadRows')->willReturn([]);

        return new NodeContextRehydrator($store, $messages);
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
