<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\Entity\Approval;
use App\Entity\SavedTaskRun;
use App\Message\ResumeSavedTaskRunCommand;
use App\MessageHandler\ResumeSavedTaskRunCommandHandler;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRunRepository;
use App\Service\SavedTask\SavedTaskNotWaitingException;
use App\Service\SavedTask\SavedTaskResumeService;
use App\Service\SavedTask\SavedTaskRunBusyException;
use App\Service\SavedTask\SavedTaskRunOutcome;
use App\Service\Tool\UnapprovedTaskRun;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ResumeSavedTaskRunCommandHandlerTest extends TestCase
{
    /**
     * @return iterable<string, array{\Throwable, ?string, bool, bool}>
     */
    public static function approvedButNotResumed(): iterable
    {
        yield 'another worker has the run' => [new SavedTaskRunBusyException(8), SavedTaskRun::STATUS_WAITING_APPROVAL, false, false];
        yield 'the run still works on its other steps' => [new SavedTaskNotWaitingException(), SavedTaskRun::STATUS_RUNNING, true, false];
        yield 'the run waits, but not for this step' => [new SavedTaskNotWaitingException(), SavedTaskRun::STATUS_WAITING_APPROVAL, false, false];
        yield 'the run has ended' => [new SavedTaskNotWaitingException(), SavedTaskRun::STATUS_FAILED, false, true];
        yield 'the run is gone' => [new SavedTaskNotWaitingException(), null, false, true];
        yield 'something broke' => [new \RuntimeException('The database went away'), SavedTaskRun::STATUS_WAITING_APPROVAL, true, false];
    }

    #[DataProvider('approvedButNotResumed')]
    public function testAnApprovedStepThatCannotRunNow(\Throwable $error, ?string $runStatus, bool $retried, bool $closed): void
    {
        $approval = $this->approval();
        $approval->markApproved(9);
        $resume = $this->createStub(SavedTaskResumeService::class);
        $resume->method('resume')->willThrowException($error);
        $run = $this->createStub(SavedTaskRun::class);
        $run->method('getStatus')->willReturn((string) $runStatus);
        $outcome = $this->createMock(SavedTaskRunOutcome::class);
        $outcome->expects($closed ? self::once() : self::never())->method('close')->with($approval);
        if ($retried) {
            $this->expectExceptionObject($error);
        }

        $this->handler($approval, $resume, null === $runStatus ? null : $run, outcome: $outcome)(new ResumeSavedTaskRunCommand(8, 'n2', 1));
    }

    #[DataProvider('refusals')]
    public function testAnyOtherAnswerEndsTheRun(string $answer): void
    {
        $approval = $this->approval();
        'rejected' === $answer ? $approval->markRejected(9) : $approval->markExpired();
        $resume = $this->createMock(SavedTaskResumeService::class);
        $resume->expects(self::never())->method('resume');
        $unapproved = $this->createMock(UnapprovedTaskRun::class);
        $unapproved->expects(self::once())->method($answer)->with($approval);

        $this->handler($approval, $resume, unapproved: $unapproved)(new ResumeSavedTaskRunCommand(8, 'n2', 1));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusals(): iterable
    {
        yield 'rejected' => ['rejected'];
        yield 'expired' => ['expired'];
    }

    private function approval(): Approval
    {
        return new Approval(9, 'task_run:8:n2', 'custom:crm', 'write', time() + 3600);
    }

    private function handler(Approval $approval, SavedTaskResumeService $resume, ?SavedTaskRun $run = null, ?UnapprovedTaskRun $unapproved = null, ?SavedTaskRunOutcome $outcome = null): ResumeSavedTaskRunCommandHandler
    {
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);
        $runs = $this->createStub(SavedTaskRunRepository::class);
        $runs->method('find')->willReturn($run);

        return new ResumeSavedTaskRunCommandHandler(
            $resume,
            $approvals,
            $runs,
            $unapproved ?? $this->createStub(UnapprovedTaskRun::class),
            $outcome ?? $this->createStub(SavedTaskRunOutcome::class),
            new NullLogger(),
        );
    }
}
