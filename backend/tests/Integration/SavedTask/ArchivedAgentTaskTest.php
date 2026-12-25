<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\Agent;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\SavedTaskRepository;
use App\Service\SavedTask\MailTaskStarter;
use App\Service\SavedTask\SavedTaskDisabledException;
use App\Service\SavedTask\SavedTaskRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Archiving an agent turns off the tasks its triggers made. A task on its
 * prompt must not start either: not by "Run now", not after its owner turned
 * it on again, and not when it never named the agent (#4129).
 */
final class ArchivedAgentTaskTest extends KernelTestCase
{
    use SavedTaskRunFixtures;

    private const array STEPS = [['id' => 'step_1', 'capability' => 'chat', 'depends_on' => [], 'params' => []]];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    /** @return iterable<string, array{string}> */
    public static function starts(): iterable
    {
        yield 'Run now' => [SavedTask::TRIGGER_MANUAL];
        yield 'a schedule' => [SavedTask::TRIGGER_SCHEDULE];
        yield 'a mail' => [SavedTask::TRIGGER_INBOUND_EMAIL];
        yield 'a watched folder' => [SavedTask::TRIGGER_FILE_EVENT];
    }

    #[DataProvider('starts')]
    public function testNoStartReachesATaskOnThePromptOfAnArchivedAgent(string $trigger): void
    {
        $owner = $this->taskOwner('archived');
        $task = $this->taskWithSteps($owner, 'Write the weekly note', self::STEPS, null);
        $this->agentOn($task, $owner, Agent::STATUS_ARCHIVED);

        try {
            static::getContainer()->get(SavedTaskRunner::class)->run($task->getOwnerId(), (int) $task->getId(), '', $trigger);
            self::fail('The task started although the agent of its prompt is archived.');
        } catch (SavedTaskDisabledException $e) {
            self::assertSame('This agent is archived.', $e->getMessage());
        }

        self::assertSame([], $this->em->getRepository(SavedTaskRun::class)->findBy(['savedTaskId' => $task->getId()]), 'A refused start must leave no run.');
        $this->em->clear();
        self::assertSame(0, $this->em->find(SavedTask::class, $task->getId())?->getConsecutiveFailures(), 'A refused start must not count as a failed run.');
    }

    public function testTheSameTaskStartsWhileTheAgentIsLive(): void
    {
        $owner = $this->taskOwner('live');
        $task = $this->taskWithSteps($owner, 'Write the weekly note', self::STEPS, null);
        $this->agentOn($task, $owner, Agent::STATUS_DRAFT);

        $run = $this->runTask($task);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
    }

    public function testTheTickLeavesOutADueTaskOnThePromptOfAnArchivedAgent(): void
    {
        $owner = $this->taskOwner('tick');
        $due = new \DateTimeImmutable('-5 minutes', new \DateTimeZone('UTC'));
        $archived = $this->scheduled($this->taskWithSteps($owner, 'Archived agent', self::STEPS, null), $due);
        $this->agentOn($archived, $owner, Agent::STATUS_ARCHIVED);
        $paused = $this->scheduled($this->taskWithSteps($owner, 'Paused agent', self::STEPS, null), $due);
        $this->agentOn($paused, $owner, Agent::STATUS_PAUSED);
        $live = $this->scheduled($this->taskWithSteps($owner, 'Live agent', self::STEPS, null), $due);
        $this->agentOn($live, $owner, Agent::STATUS_DRAFT);
        $plain = $this->scheduled($this->taskWithSteps($owner, 'No agent', self::STEPS, null), $due);

        $found = array_map(
            static fn (SavedTask $task): ?int => $task->getId(),
            static::getContainer()->get(SavedTaskRepository::class)->findDueScheduled(500, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        );

        self::assertNotContains($archived->getId(), $found, 'The tick still claims a task whose agent is archived.');
        self::assertNotContains($paused->getId(), $found);
        self::assertContains($live->getId(), $found);
        self::assertContains($plain->getId(), $found);
    }

    /** A mail does not even try the task of a paused or archived agent (#4133). */
    public function testAMailLeavesOutTheTaskOfAStoppedAgentAndStartsTheOthers(): void
    {
        $owner = $this->taskOwner('mail');
        $mailbox = 4133;
        $tasks = [];
        foreach ([Agent::STATUS_PAUSED, Agent::STATUS_ARCHIVED, Agent::STATUS_DRAFT, null] as $status) {
            $task = $this->taskWithSteps($owner, 'Mail task '.($status ?? 'plain'), self::STEPS, null);
            $task->setTrigger(SavedTask::TRIGGER_INBOUND_EMAIL, ['accountId' => $mailbox]);
            $this->em->flush();
            if (null !== $status) {
                $this->agentOn($task, $owner, $status);
            }
            $tasks[$status ?? 'plain'] = $task;
        }

        $found = array_map(
            static fn (SavedTask $task): ?int => $task->getId(),
            static::getContainer()->get(SavedTaskRepository::class)->findEnabledInboundEmailTasks((int) $owner->getId(), $mailbox),
        );
        self::assertEqualsCanonicalizing([$tasks[Agent::STATUS_DRAFT]->getId(), $tasks['plain']->getId()], $found);

        $started = static::getContainer()->get(MailTaskStarter::class)->start(
            (int) $owner->getId(),
            $mailbox,
            'Invoice 12',
            ['from' => 'ada@example.org', 'subject' => 'Invoice 12', 'body' => 'Please pay by Friday.'],
        );

        self::assertSame(2, $started);
        $runs = $this->em->getRepository(SavedTaskRun::class);
        self::assertCount(1, $runs->findBy(['savedTaskId' => $tasks['plain']->getId()]));
        self::assertSame([], $runs->findBy(['savedTaskId' => $tasks[Agent::STATUS_PAUSED]->getId()]));
    }

    /**
     * The agent decides only among the mail tasks of the owner that are on.
     * Were its condition an alternative to those, a mail would start every
     * task of a live agent: one that is turned off, one a schedule starts,
     * and one of another account.
     */
    public function testALiveAgentDoesNotGiveAMailATaskThatIsOffOrAnothers(): void
    {
        $owner = $this->taskOwner('mail-live');
        $other = $this->taskOwner('mail-other');
        $mailbox = 4152;
        $mailTask = function (User $of, string $name, string $trigger = SavedTask::TRIGGER_INBOUND_EMAIL) use ($mailbox): SavedTask {
            $task = $this->taskWithSteps($of, $name, self::STEPS, null);
            $task->setTrigger($trigger, ['accountId' => $mailbox, 'kind' => 'daily', 'at' => '08:00', 'tz' => 'UTC']);
            $this->agentOn($task, $of, Agent::STATUS_DRAFT);

            return $task;
        };

        $on = $mailTask($owner, 'On');
        $off = $mailTask($owner, 'Turned off');
        $off->setEnabled(false);
        $scheduled = $mailTask($owner, 'Started by a schedule', SavedTask::TRIGGER_SCHEDULE);
        $others = $mailTask($other, 'Of another account');
        $this->em->flush();

        $found = array_map(
            static fn (SavedTask $task): ?int => $task->getId(),
            static::getContainer()->get(SavedTaskRepository::class)->findEnabledInboundEmailTasks((int) $owner->getId(), $mailbox),
        );

        self::assertSame([$on->getId()], $found);
        self::assertNotContains($off->getId(), $found);
        self::assertNotContains($scheduled->getId(), $found);
        self::assertNotContains($others->getId(), $found, 'A mail of one account found the task of another.');
    }

    /**
     * The agent of a task decides only among the tasks that are on and due.
     * Were its condition an alternative to those (an `OR` beside them, not
     * inside them), every task of a live agent would be claimed by the tick:
     * one that is turned off, one that is not due yet, and one no schedule
     * starts.
     */
    public function testALiveAgentDoesNotMakeATaskDueThatIsOffOrNotDue(): void
    {
        $owner = $this->taskOwner('tick-live');
        $due = new \DateTimeImmutable('-5 minutes', new \DateTimeZone('UTC'));

        $off = $this->scheduled($this->taskWithSteps($owner, 'Turned off', self::STEPS, null), $due);
        $off->setEnabled(false);
        $later = $this->scheduled($this->taskWithSteps($owner, 'Due tomorrow', self::STEPS, null), new \DateTimeImmutable('+1 day', new \DateTimeZone('UTC')));
        $never = $this->scheduled($this->taskWithSteps($owner, 'No next run', self::STEPS, null), $due);
        $never->setNextRunAt(null);
        $mail = $this->scheduled($this->taskWithSteps($owner, 'Started by a mail', self::STEPS, null), $due);
        $mail->setTrigger(SavedTask::TRIGGER_INBOUND_EMAIL, ['accountId' => 1]);
        $mail->setNextRunAt($due);
        $dueNow = $this->scheduled($this->taskWithSteps($owner, 'Due now', self::STEPS, null), $due);
        foreach ([$off, $later, $never, $mail, $dueNow] as $task) {
            $this->agentOn($task, $owner, Agent::STATUS_DRAFT);
        }

        $found = array_map(
            static fn (SavedTask $task): ?int => $task->getId(),
            static::getContainer()->get(SavedTaskRepository::class)->findDueScheduled(500, new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        );

        self::assertContains($dueNow->getId(), $found);
        self::assertNotContains($off->getId(), $found, 'A task that is turned off was claimed because its agent is live.');
        self::assertNotContains($later->getId(), $found, 'A task that is not due yet was claimed because its agent is live.');
        self::assertNotContains($never->getId(), $found, 'A task without a next run was claimed because its agent is live.');
        self::assertNotContains($mail->getId(), $found, 'A task a mail starts was claimed by the schedule because its agent is live.');
    }

    private function agentOn(SavedTask $task, User $owner, string $status): Agent
    {
        $agent = new Agent((int) $owner->getId(), $task->getPromptId(), 'agent-'.bin2hex(random_bytes(4)), 'Weekly writer', ['schema' => 'agent.v1']);
        $agent->setStatus($status);
        $this->em->persist($agent);
        $this->em->flush();

        return $agent;
    }

    private function scheduled(SavedTask $task, \DateTimeImmutable $due): SavedTask
    {
        $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'daily', 'at' => '08:00', 'tz' => 'UTC']);
        $task->setNextRunAt($due);
        $this->em->flush();

        return $task;
    }
}
