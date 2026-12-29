<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Message\ResumeSavedTaskRunCommand;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Service\Multitask\Execution\NodeStatus;
use App\Service\Multitask\TaskPlanStore;
use App\Service\SavedTask\SavedTaskResumeReply;
use App\Service\Tool\ApprovalExpiryService;
use App\Service\Tool\UnapprovedTaskRun;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\PausedRunDoubles;
use App\Tests\Support\ToolGateDoubles;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ApprovalExpiryServiceTest extends TestCase
{
    use PausedRunDoubles;
    use ToolGateDoubles;

    public function testExpiredTaskRunFailsWithTheReasonInTheOwnersLanguage(): void
    {
        $approval = $this->approvalWithId(3);
        $run = new SavedTaskRun(9, 'schedule');
        $run->markWaitingApproval('n2');
        $task = new SavedTask(7, 1, 'Weekly digest');

        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->method('findExpiredPending')->willReturn([$approval]);
        $approvals->expects($this->once())->method('expireIfPending')->with(3, $this->anything())->willReturn(true);
        $approvals->expects($this->once())->method('flush');

        $runs = $this->createMock(SavedTaskRunRepository::class);
        $runs->method('find')->willReturnCallback(static fn (int $id): ?SavedTaskRun => 44 === $id ? $run : null);
        $runs->expects($this->once())->method('save')->with($run);

        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->method('find')->willReturnCallback(static fn (int $id): ?SavedTask => 9 === $id ? $task : null);
        $tasks->expects($this->once())->method('save')->with($task);

        $service = $this->service($approvals, $runs, $tasks);

        $count = $service->sweep(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        $this->assertSame(1, $count);
        $this->assertSame(Approval::STATUS_EXPIRED, $approval->getStatus());
        $this->assertSame(SavedTaskRun::STATUS_FAILED, $run->getStatus());
        $this->assertSame('Niemand hat rechtzeitig freigegeben, deshalb wurde der Schritt nicht ausgeführt.', $run->getError());
        $this->assertNull($run->getWaitingNode());
        $this->assertSame(1, $task->getConsecutiveFailures());
    }

    public function testApprovalExpiredByAnotherSweepIsNotCountedTwice(): void
    {
        $approval = $this->approvalWithId(3);
        $run = new SavedTaskRun(9, 'schedule');
        $run->markWaitingApproval('n2');

        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('findExpiredPending')->willReturn([$approval]);
        $approvals->method('expireIfPending')->willReturn(false);

        $runs = $this->createMock(SavedTaskRunRepository::class);
        $runs->method('find')->willReturn($run);
        $runs->expects($this->never())->method('save');

        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->expects($this->never())->method('save');

        $service = $this->service($approvals, $runs, $tasks);

        $this->assertSame(0, $service->sweep(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
        $this->assertSame(Approval::STATUS_PENDING, $approval->getStatus());
        $this->assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus());
    }

    /**
     * The owner can answer while the run still works on its other steps. That
     * answer finds no waiting run, so the sweep hands it on once the run waits.
     */
    public function testAnAnswerFromBeforeThePauseIsTakenUp(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $approval = $this->approvalWithId(3);
        $approval->markRejected(7);
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('findAnsweredOfRun')->willReturnCallback(static fn (int $runId): array => 44 === $runId ? [$approval] : []);
        $runs = $this->createMock(SavedTaskRunRepository::class);
        $runs->expects($this->once())->method('findWaitingWithAnswer')->with($now->getTimestamp() - 86400)->willReturn([44]);
        $runs->method('find')->willReturn((new SavedTaskRun(9, 'schedule'))->markWaitingApproval('n2', 15));

        $this->assertSame(0, $this->service($approvals, $runs, $this->createStub(SavedTaskRepository::class))->sweep($now), 'nothing expired');
        $this->assertEquals([new ResumeSavedTaskRunCommand(44, 'n2', 3)], $this->queued);
    }

    public function testARequestWhoseRunHasEndedIsClosed(): void
    {
        $approval = $this->approvalWithId(3);
        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->method('findPendingOfEndedRuns')->willReturn([$approval]);
        $approvals->expects($this->once())->method('closeIfOpen')->with($approval, 'Der Lauf endete, bevor dieser Schritt ausgeführt wurde.');

        $this->service($approvals, $this->createStub(SavedTaskRunRepository::class), $this->createStub(SavedTaskRepository::class))->sweep(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    public function testAnApprovedHubCallNobodyAskedForAgainExpires(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->method('findExpiredPending')->willReturn([]);
        $approvals->expects($this->once())->method('expireApproved')->with('hub:', $now->getTimestamp())->willReturn(2);
        $approvals->expects($this->once())->method('forgetArgsOfUnusedApprovals')->with($now->getTimestamp() - 86400);
        $approvals->expects($this->once())->method('flush');

        $service = $this->service(
            $approvals,
            $this->createStub(SavedTaskRunRepository::class),
            $this->createStub(SavedTaskRepository::class),
        );

        $this->assertSame(2, $service->sweep($now));
    }

    private function service(ApprovalRepository $approvals, SavedTaskRunRepository $runs, SavedTaskRepository $tasks): ApprovalExpiryService
    {
        $users = $this->accountsSpeaking('de');
        $plans = $this->createStub(TaskPlanStore::class);
        $plans->method('unfinishedSteps')->willReturn(['n2' => NodeStatus::WaitingApproval]);
        $pausedRun = $this->pausedRunOn($runs, $approvals, $plans);
        $outcome = $this->runOutcomeOn($runs, $tasks, $users, $approvals, $plans);

        return new ApprovalExpiryService(
            $approvals,
            new UnapprovedTaskRun($runs, $tasks, $users, ApprovalsTranslator::create(), $pausedRun, $outcome, $this->createStub(SavedTaskResumeReply::class)),
            $users,
            new NullLogger(),
            $runs,
            $pausedRun,
            $outcome,
        );
    }

    private function approvalWithId(int $id): Approval
    {
        $approval = new Approval(7, 'task_run:44:n2', 'mcp:1:create', 'write', time() - 10);
        (new \ReflectionProperty(Approval::class, 'id'))->setValue($approval, $id);

        return $approval;
    }
}
