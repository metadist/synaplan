<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRepository;
use App\Repository\SavedTaskRunRepository;
use App\Service\Tool\ApprovalExpiryService;
use App\Service\Tool\UnapprovedTaskRun;
use App\Tests\Support\ApprovalsTranslator;
use App\Tests\Support\ToolGateDoubles;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ApprovalExpiryServiceTest extends TestCase
{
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
        $runs->expects($this->once())->method('failIfWaiting')->with(44)->willReturn(true);
        $runs->expects($this->once())->method('save')->with($run);

        $tasks = $this->createMock(SavedTaskRepository::class);
        $tasks->method('find')->willReturnCallback(static fn (int $id): ?SavedTask => 9 === $id ? $task : null);
        $tasks->expects($this->once())->method('save')->with($task);

        $service = $this->service($approvals, $runs, $tasks);

        $count = $service->sweep(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

        $this->assertSame(1, $count);
        $this->assertSame(Approval::STATUS_EXPIRED, $approval->getStatus());
        $this->assertSame(SavedTaskRun::STATUS_FAILED, $run->getStatus());
        $this->assertSame('Niemand hat rechtzeitig freigegeben', $run->getError());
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
     * The owner can reject while the run still works on its other steps. That
     * request finds no waiting run, so the sweep ends it once it waits.
     */
    public function testARunThatPausedAfterItsRejectionIsEnded(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $approval = $this->approvalWithId(3);
        $approval->markRejected(7);
        $run = (new SavedTaskRun(9, 'schedule'))->markWaitingApproval('n2');
        $task = new SavedTask(7, 1, 'Weekly digest');

        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->method('findExpiredPending')->willReturn([]);
        $approvals->expects($this->once())->method('findRejectedWithWaitingRun')->with($now->getTimestamp() - 86400)->willReturn([$approval]);
        $runs = $this->createStub(SavedTaskRunRepository::class);
        $runs->method('find')->willReturn($run);
        $runs->method('failIfWaiting')->willReturn(true);
        $tasks = $this->createStub(SavedTaskRepository::class);
        $tasks->method('find')->willReturn($task);

        $this->assertSame(0, $this->service($approvals, $runs, $tasks)->sweep($now), 'nothing expired');
        $this->assertSame(SavedTaskRun::STATUS_FAILED, $run->getStatus());
        $this->assertSame('Der Schritt wurde abgelehnt. Es wurde nichts gesendet.', $run->getError());
        $this->assertSame(1, $task->getConsecutiveFailures());
    }

    public function testAnApprovedHubCallNobodyAskedForAgainExpires(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $approvals = $this->createMock(ApprovalRepository::class);
        $approvals->method('findExpiredPending')->willReturn([]);
        $approvals->expects($this->once())->method('expireApproved')->with('hub:', $now->getTimestamp())->willReturn(2);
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

        return new ApprovalExpiryService(
            $approvals,
            new UnapprovedTaskRun($runs, $tasks, $users, ApprovalsTranslator::create()),
            $users,
            new NullLogger(),
        );
    }

    private function approvalWithId(int $id): Approval
    {
        $approval = new Approval(7, 'task_run:44:n2', 'mcp:1:create', 'write', time() - 10);
        (new \ReflectionProperty(Approval::class, 'id'))->setValue($approval, $id);

        return $approval;
    }
}
