<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Service\SavedTask\SavedTaskDisabledException;
use App\Service\SavedTask\SavedTaskRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Run now" on a task that is turned off, through the real runner and the
 * real processor (#4118). The unit tests of this rule stub the processor or
 * mock the runner, so none of them shows which steps a run executes.
 */
final class RunNowOnATurnedOffTaskTest extends KernelTestCase
{
    use SavedTaskRunFixtures;

    private const array ANSWERS = [['id' => 'step_1', 'capability' => 'chat', 'depends_on' => [], 'params' => []]];

    /** A step that fails without a request: the tool it names is not connected. */
    private const array BREAKS = [['id' => 'step_1', 'capability' => 'tool_call', 'depends_on' => [], 'params' => ['tool' => 'custom:not-connected']]];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testItRunsTheStepsStoredOnTheTask(): void
    {
        $task = $this->taskWithSteps($this->taskOwner('off'), 'Write the weekly note', self::ANSWERS, null);
        $task->setEnabled(false);
        $this->em->flush();

        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        self::assertSame([['step_1', 'chat', 'done']], $this->steps($run), 'The run must execute the stored step, not a plan made for the instruction.');
        self::assertFalse($this->reloaded($task)->isEnabled(), 'A run by hand does not turn the task on.');
    }

    /**
     * The count and the "Paused automatically" notice go only when the
     * stored steps ran and succeeded.
     */
    public function testAPausedTaskKeepsItsStateWhenItsStepFailsAgain(): void
    {
        $task = $this->pausedAfterThreeFailures($this->taskWithSteps($this->taskOwner('paused'), 'Create the ticket', self::BREAKS, null));

        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_FAILED, $run->getStatus());
        self::assertSame([['step_1', 'tool_call', 'failed']], $this->steps($run));
        $after = $this->reloaded($task);
        self::assertSame(SavedTask::AUTO_PAUSE_AFTER, $after->getConsecutiveFailures());
        self::assertTrue($after->isAutoPaused());
        self::assertFalse($after->isEnabled());
    }

    public function testAPausedTaskLosesTheNoticeOnceItsStepsSucceed(): void
    {
        $task = $this->pausedAfterThreeFailures($this->taskWithSteps($this->taskOwner('repaired'), 'Write the weekly note', self::ANSWERS, null));

        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        self::assertSame([['step_1', 'chat', 'done']], $this->steps($run));
        $after = $this->reloaded($task);
        self::assertSame(0, $after->getConsecutiveFailures());
        self::assertFalse($after->isAutoPaused());
        self::assertFalse($after->isEnabled(), 'Turning the task on again stays the owner\'s step.');
    }

    /** @return iterable<string, array{string}> */
    public static function automaticStarts(): iterable
    {
        yield 'a schedule' => [SavedTask::TRIGGER_SCHEDULE];
        yield 'a webhook' => [SavedTask::TRIGGER_WEBHOOK];
        yield 'a mail' => [SavedTask::TRIGGER_INBOUND_EMAIL];
        yield 'a watched folder' => [SavedTask::TRIGGER_FILE_EVENT];
    }

    #[DataProvider('automaticStarts')]
    public function testAnAutomaticStartDoesNotRunIt(string $trigger): void
    {
        $task = $this->taskWithSteps($this->taskOwner('automatic'), 'Write the weekly note', self::ANSWERS, null);
        $task->setEnabled(false);
        $this->em->flush();

        try {
            static::getContainer()->get(SavedTaskRunner::class)->run($task->getOwnerId(), (int) $task->getId(), '', $trigger);
            self::fail('The task started although it is turned off.');
        } catch (SavedTaskDisabledException $e) {
            self::assertSame(SavedTaskDisabledException::TASK_OFF, $e->reason);
        }

        self::assertSame([], $this->em->getRepository(SavedTaskRun::class)->findBy(['savedTaskId' => $task->getId()]), 'A refused start must leave no run.');
    }

    private function pausedAfterThreeFailures(SavedTask $task): SavedTask
    {
        for ($failure = 0; $failure < SavedTask::AUTO_PAUSE_AFTER; ++$failure) {
            $task->recordFailure();
        }
        $this->em->flush();
        self::assertTrue($task->isAutoPaused());

        return $task;
    }

    private function reloaded(SavedTask $task): SavedTask
    {
        $this->em->clear();
        $found = $this->em->find(SavedTask::class, $task->getId());
        self::assertInstanceOf(SavedTask::class, $found);

        return $found;
    }

    /**
     * @return list<array{string, string, string}> step id, capability and state of each step the run shows
     */
    private function steps(SavedTaskRun $run): array
    {
        $steps = [];
        foreach ($run->getPlanSnapshot()['cards'] ?? [] as $card) {
            $steps[] = [(string) $card['nodeId'], (string) $card['capability'], (string) $card['state']];
        }

        return $steps;
    }
}
