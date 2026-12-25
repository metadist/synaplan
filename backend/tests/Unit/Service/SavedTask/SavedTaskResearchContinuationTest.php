<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\SavedTask;

use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Repository\UserRepository;
use App\Service\Agent\AgentPinResolver;
use App\Service\Agent\Exception\AgentPausedException;
use App\Service\Multitask\Execution\DagExecutor;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeContextRehydrator;
use App\Service\Multitask\Execution\NodeStatus;
use App\Service\Multitask\Plan\TaskPlan;
use App\Service\Multitask\TaskPlanStore;
use App\Service\RateLimitService;
use App\Service\SavedTask\Graph\SavedTaskPlanFactory;
use App\Service\SavedTask\SavedTaskContinuation;
use App\Service\SavedTask\SavedTaskResearchContinuation;
use App\Service\SavedTask\SavedTaskResumeReply;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\PausedRunDoubles;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SavedTaskResearchContinuationTest extends TestCase
{
    use PausedRunDoubles;

    private const OWNER = 7;

    private SavedTaskRun $run;

    private DagExecutor&MockObject $dag;

    private SavedTaskResumeReply&MockObject $reply;

    private TaskPlanStore&MockObject $store;

    /** @var array<string, mixed> */
    private array $options = [];

    /** Answers for the agent of the task; null is a task without one. */
    private (AgentPinResolver&Stub)|null $agent = null;

    protected function setUp(): void
    {
        $this->run = new SavedTaskRun(3, 'schedule');
        $this->run->markWaitingApproval('n1', 40, ['cards' => []]);
        $this->dag = $this->createMock(DagExecutor::class);
        $this->reply = $this->createMock(SavedTaskResumeReply::class);
        $this->reply->method('afterResearch')->willReturnCallback(
            static fn (?User $owner, string $sentence): string => ApprovalsTranslator::taskWording()->say('research.'.$sentence, $owner?->getLocale()),
        );
        $this->store = $this->createMock(TaskPlanStore::class);
    }

    public function testTheReportContinuesTheTaskAndTheResultIsPostedToTheChat(): void
    {
        $files = [['path' => '/api/v1/files/uploads/09/ferries.pdf', 'type' => 'pdf']];
        $this->dag->expects(self::once())->method('resume')
            ->with(self::isInstanceOf(TaskPlan::class), self::isInstanceOf(NodeContext::class), 'n1', ['research_report' => 'Ferries run hourly.'])
            ->willReturn(['content' => 'Mail sent.', 'files' => $files, 'node_statuses' => ['n1' => 'done', 'n2' => 'done'], 'all_failed' => false]);
        $this->reply->expects(self::once())->method('post')->with(
            self::isInstanceOf(SavedTask::class),
            $this->run,
            self::callback(static fn (array $assembled): bool => ['Mail sent.', $files] === [$assembled['content'], $assembled['files']]),
            ['Ferries run hourly.'],
        );
        $this->store->expects(self::once())->method('storeResumed')->with(40, self::isInstanceOf(TaskPlan::class), self::isInstanceOf(NodeContext::class), []);

        $this->continuation()->complete(9, 'n1', self::OWNER, ['research_report' => 'Ferries run hourly.']);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->run->getStatus());
        self::assertTrue($this->options['saved_task'] ?? false, 'Later steps must run under the unattended policy.');
    }

    public function testAFailedResearchFailsTheRunWithItsSentence(): void
    {
        $this->dag->method('resume')->willReturn(['content' => '', 'node_statuses' => ['n1' => 'failed', 'n2' => 'skipped'], 'all_failed' => true]);
        $this->reply->expects(self::never())->method('post');

        $this->continuation()->complete(9, 'n1', self::OWNER, ['research_failed' => 'Nothing was found.']);

        self::assertSame(SavedTaskRun::STATUS_FAILED, $this->run->getStatus());
        self::assertSame('Nothing was found.', $this->run->getError());
    }

    public function testAResearchRunOfAnotherPersonDoesNotContinueTheTask(): void
    {
        $this->dag->expects(self::never())->method('resume');

        self::assertNull($this->continuation()->complete(9, 'n1', 99, ['research_report' => 'x']));
        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $this->run->getStatus());
    }

    public function testARunWaitingOnAnotherStepIsLeftAlone(): void
    {
        $this->dag->expects(self::never())->method('resume');

        self::assertNull($this->continuation()->complete(9, 'n2', self::OWNER, ['research_report' => 'x']));
        $this->continuation()->fail(9, 'n2', 'Gave up.');

        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $this->run->getStatus());
    }

    public function testASettleErrorFailsTheRunInsteadOfRunningTheStepsAgain(): void
    {
        $this->dag->expects(self::once())->method('resume')->willReturn(['content' => 'Mail sent.', 'node_statuses' => ['n1' => 'done'], 'all_failed' => false]);
        $this->reply->method('post')->willThrowException(new \RuntimeException('Chat is gone'));

        $this->continuation()->complete(9, 'n1', self::OWNER, ['research_report' => 'Ferries run hourly.']);

        self::assertSame(SavedTaskRun::STATUS_FAILED, $this->run->getStatus());
        self::assertStringContainsString('Check the chat', (string) $this->run->getError());
    }

    public function testAGermanOwnerReadsWhyTheRunEndedInGerman(): void
    {
        $this->dag->method('resume')->willReturn(['content' => '', 'node_statuses' => ['n1' => 'failed', 'n2' => 'skipped'], 'all_failed' => true]);

        // The research left no sentence of its own.
        $this->continuation(locale: 'de')->complete(9, 'n1', self::OWNER, []);

        self::assertSame(
            [SavedTaskRun::STATUS_FAILED, 'Die Recherche wurde nicht abgeschlossen, deshalb wurde der nächste Schritt nicht ausgeführt.'],
            [$this->run->getStatus(), $this->run->getError()],
        );
    }

    /** The worker of an earlier try stopped after it started the steps: they may have run, so none starts again. */
    public function testStepsAreNotStartedAgainAfterAWorkerDied(): void
    {
        $this->store->method('unfinishedSteps')->willReturn(['n1' => NodeStatus::Running, 'n2' => NodeStatus::Pending]);
        $this->dag->expects($this->never())->method('resume');
        $this->reply->method('refusal')->willReturn('Its result was not saved.');
        $this->reply->expects($this->once())->method('postFailedStep')->with($this->anything(), $this->run, 'Its result was not saved.');

        $this->continuation()->complete(9, 'n1', self::OWNER, ['research_report' => 'Report']);

        self::assertSame([SavedTaskRun::STATUS_FAILED, 'Its result was not saved.'], [$this->run->getStatus(), $this->run->getError()]);
    }

    /** The agent was paused while the research ran: the steps after it do not run without it (#4095). */
    public function testAnAgentPausedDuringTheResearchEndsTheRunWithItsReason(): void
    {
        $this->agent = $this->createStub(AgentPinResolver::class);
        $this->agent->method('resolve')->willThrowException(AgentPausedException::forId(4));
        $this->dag->expects($this->never())->method('resume');
        $this->reply->method('refusal')->with($this->anything(), 'agent_paused')->willReturn('The agent of this task is paused.');
        $this->reply->expects($this->once())->method('postFailedStep')->with($this->anything(), $this->run, 'The agent of this task is paused.');

        $this->continuation(agentId: 4)->complete(9, 'n1', self::OWNER, ['research_report' => 'Report']);

        self::assertSame([SavedTaskRun::STATUS_FAILED, 'The agent of this task is paused.'], [$this->run->getStatus(), $this->run->getError()]);
    }

    private function continuation(?int $agentId = null, string $locale = 'en'): SavedTaskResearchContinuation
    {
        $runs = $this->createStub(SavedTaskRunRepository::class);
        $runs->method('find')->willReturn($this->run);
        $task = new SavedTask(self::OWNER, 12, 'Ferry brief');
        if (null !== $agentId) {
            $task->setTrigger(SavedTask::TRIGGER_SCHEDULE, ['kind' => 'cron', 'expression' => '0 7 * * *', 'tz' => 'UTC', 'agentId' => $agentId]);
        }
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('find')->willReturn($task);
        $owner = $this->createStub(User::class);
        $owner->method('getLocale')->willReturn($locale);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($owner);
        $plans = $this->createStub(SavedTaskPlanFactory::class);
        $plans->method('forRun')->willReturn(TaskPlan::fromArray([
            'version' => 1,
            'language' => 'en',
            'reply_node' => 'n2',
            'tasks' => [
                ['id' => 'n1', 'capability' => 'research'],
                ['id' => 'n2', 'capability' => 'email_me', 'depends_on' => ['n1']],
            ],
        ]));
        $rehydrator = $this->createStub(NodeContextRehydrator::class);
        $rehydrator->method('fromRun')->willReturnCallback(function (SavedTaskRun $run, array $options): NodeContext {
            $this->options = $options;

            return $this->createStub(NodeContext::class);
        });
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturn(['allowed' => true]);

        $approvals = $this->createStub(ApprovalRepository::class);

        return new SavedTaskResearchContinuation(
            $runs,
            $tasks,
            $users,
            $plans,
            new SavedTaskContinuation($rehydrator, $this->dag, $this->store, $this->agentPinOn($this->agent)),
            $limits,
            $this->reply,
            new NullLogger(),
            $this->pausedRunOn($runs, $approvals, $this->store),
            $this->runOutcomeOn($runs, $tasks, $users, $approvals, $this->store),
        );
    }
}
