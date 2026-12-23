<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Approval;
use App\Entity\SavedTaskRun;
use App\Message\ResumeSavedTaskRunCommand;
use App\Repository\ApprovalRepository;
use App\Repository\SavedTaskRunRepository;
use App\Service\SavedTask\SavedTaskNotWaitingException;
use App\Service\SavedTask\SavedTaskResumeService;
use App\Service\SavedTask\SavedTaskRunBusyException;
use App\Service\SavedTask\SavedTaskRunOutcome;
use App\Service\Tool\UnapprovedTaskRun;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Takes a paused run further with what its owner answered: the approved step runs, any other answer ends the run. */
#[AsMessageHandler]
final readonly class ResumeSavedTaskRunCommandHandler
{
    public function __construct(
        private SavedTaskResumeService $resume,
        private ApprovalRepository $approvals,
        private SavedTaskRunRepository $runs,
        private UnapprovedTaskRun $unapprovedRun,
        private SavedTaskRunOutcome $outcome,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ResumeSavedTaskRunCommand $command): void
    {
        $approval = $this->approvals->find($command->approvalId);
        match ($approval?->getStatus()) {
            Approval::STATUS_APPROVED => $this->approved($command, $approval),
            Approval::STATUS_REJECTED => $this->unapprovedRun->rejected($approval),
            Approval::STATUS_EXPIRED => $this->unapprovedRun->expired($approval),
            default => null,
        };
    }

    private function approved(ResumeSavedTaskRunCommand $command, Approval $approval): void
    {
        try {
            $this->resume->resume($command->runId, $command->nodeId, $command->approvalId);
        } catch (SavedTaskRunBusyException) {
            // The worker that takes the run further sees this answer when it is done.
        } catch (\Throwable $e) {
            $status = $this->runs->find($command->runId)?->getStatus();
            if ($e instanceof SavedTaskNotWaitingException && !in_array($status, [SavedTaskRun::STATUS_QUEUED, SavedTaskRun::STATUS_RUNNING], true)) {
                if (SavedTaskRun::STATUS_WAITING_APPROVAL !== $status) {
                    $this->outcome->close($approval);
                }

                return;
            }
            $this->logger->warning('ResumeSavedTaskRun failed', [
                'run_id' => $command->runId,
                'node_id' => $command->nodeId,
                'approval_id' => $command->approvalId,
                'error' => $e->getMessage(),
            ]);

            // Also when the run still works on its other steps: it waits in a moment.
            throw $e;
        }
    }
}
