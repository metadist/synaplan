<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\SavedTask;
use App\Repository\ConfigRepository;
use App\Repository\SavedTaskRepository;
use App\Service\SavedTask\MailTaskStarter;
use App\Service\SavedTask\SavedTaskConfig;
use App\Service\SavedTask\SavedTaskDisabledException;
use App\Service\SavedTask\SavedTaskRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * One task that cannot start must not end the handling of the mail (#4133):
 * the tasks after it still run, and nothing is thrown at the caller.
 */
final class MailTaskStarterTest extends TestCase
{
    private const OWNER = 4;
    private const MAILBOX = 9;
    private const MAIL = ['from' => 'ada@example.org', 'subject' => 'Invoice 12', 'body' => 'Please pay by Friday.'];

    /** @var list<int> */
    private array $tried = [];

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    public function testATaskThatRefusesDoesNotStopTheTasksAfterIt(): void
    {
        $starter = $this->starter([$this->task(11), $this->task(12), $this->task(13)], [11 => new SavedTaskDisabledException('This agent is paused.')]);

        $started = $starter->start(self::OWNER, self::MAILBOX, 'Invoice 12', self::MAIL);

        self::assertSame([11, 12, 13], $this->tried, 'The tasks after the one that refused were not tried.');
        self::assertSame(2, $started);
        self::assertSame([['info', 'Mail did not start a Saved Task', ['task_id' => 11, 'mailbox_id' => self::MAILBOX, 'reason' => 'This agent is paused.']]], $this->logged);
    }

    public function testATaskThatBreaksIsLoggedAsAnErrorAndTheNextOneRuns(): void
    {
        $starter = $this->starter([$this->task(11), $this->task(12)], [11 => new \RuntimeException('connection lost')]);

        self::assertSame(1, $starter->start(self::OWNER, self::MAILBOX, 'Invoice 12', self::MAIL));

        self::assertSame([11, 12], $this->tried);
        self::assertSame('error', $this->logged[0][0]);
        self::assertSame(11, $this->logged[0][2]['task_id']);
    }

    public function testOnlyATaskWhoseFilterMatchesTheMailStarts(): void
    {
        $starter = $this->starter([
            $this->task(11, ['contains' => ['invoice']]),
            $this->task(12, ['contains' => ['meeting']]),
        ]);

        self::assertSame(1, $starter->start(self::OWNER, self::MAILBOX, 'Invoice 12', self::MAIL));

        self::assertSame([11], $this->tried);
    }

    public function testWithoutAMailEveryTaskOfTheMailboxStarts(): void
    {
        $starter = $this->starter([
            $this->task(11, ['contains' => ['invoice']]),
            $this->task(12, ['contains' => ['meeting']]),
        ]);

        self::assertSame(2, $starter->start(self::OWNER, self::MAILBOX, 'Look into my mailbox.', null));
    }

    public function testNothingStartsWhileSavedTasksAreOff(): void
    {
        $starter = $this->starter([$this->task(11)], enabled: false);

        self::assertSame(0, $starter->start(self::OWNER, self::MAILBOX, 'Invoice 12', self::MAIL));

        self::assertSame([], $this->tried);
    }

    /**
     * @param list<SavedTask>        $tasks
     * @param array<int, \Throwable> $refusals what the start of a task throws, by task id
     */
    private function starter(array $tasks, array $refusals = [], bool $enabled = true): MailTaskStarter
    {
        $repository = $this->createStub(SavedTaskRepository::class);
        $repository->method('findEnabledInboundEmailTasks')->willReturn($tasks);
        $runner = $this->createStub(SavedTaskRunner::class);
        $runner->method('run')->willReturnCallback(function (int $ownerId, int $taskId, string $text, string $trigger) use ($refusals): array {
            self::assertSame(SavedTask::TRIGGER_INBOUND_EMAIL, $trigger);
            $this->tried[] = $taskId;
            if (isset($refusals[$taskId])) {
                throw $refusals[$taskId];
            }

            return [];
        });
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn($enabled ? '1' : '0');
        $logger = $this->createStub(LoggerInterface::class);
        foreach (['info', 'error'] as $level) {
            $logger->method($level)->willReturnCallback(function (string $message, array $context) use ($level): void {
                $this->logged[] = [$level, $message, $context];
            });
        }

        return new MailTaskStarter($repository, $runner, new SavedTaskConfig($config), $logger);
    }

    /** @param array<string, mixed>|null $filter */
    private function task(int $id, ?array $filter = null): SavedTask
    {
        $task = new SavedTask(self::OWNER, 20, 'Mail task '.$id);
        $task->setTrigger(SavedTask::TRIGGER_INBOUND_EMAIL, ['accountId' => self::MAILBOX] + (null !== $filter ? ['filter' => $filter] : []));
        (new \ReflectionProperty(SavedTask::class, 'id'))->setValue($task, $id);

        return $task;
    }
}
