<?php

declare(strict_types=1);

namespace App\Service\Compute;

use App\Entity\Approval;
use App\Entity\ComputeRun;
use App\Repository\ApprovalRepository;
use App\Repository\ComputeRunRepository;
use Psr\Log\LoggerInterface;

/**
 * Closes run rows the worker will never finish (CS28) and purges finished
 * sidecar runs whose scratch can go. It works whenever a sidecar is wired,
 * whatever the switch says: file work can be on for one group while it is
 * off for everyone else, and rows left open stay open otherwise.
 *
 * A stale running row is only closed when the sidecar answers: unknown (404)
 * or terminal means the result is lost to the user (`failed`, reason `lost`).
 * Transport errors leave the row alone for the next cycle. A stale queued row
 * never reached the sidecar, so it is decided here: it stays while its
 * approval can still start it and is closed otherwise. Rows that finished in
 * the last purge window get their sidecar run deleted (artefacts were pulled
 * before the row went final); older ones the sidecar's own retention already
 * removed. Never opens artefacts (C5).
 */
final readonly class ComputeRunReaper
{
    private const STALE_GRACE_SECONDS = 120;
    private const FINAL_PURGE_AFTER_SECONDS = 600;
    /** The scheduler calls the reaper every minute; one window is enough for each finished run. */
    private const FINAL_PURGE_WINDOW_SECONDS = 600;
    private const REASON_LOST = 'lost';
    private const REASON_NOT_APPROVED = 'not_approved';

    public function __construct(
        private ComputeConfig $config,
        private ComputeClient $client,
        private ComputeRunRepository $runs,
        private ApprovalRepository $approvals,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{closed: int, purged: int, skipped: int}
     */
    public function reap(): array
    {
        if (!$this->config->hasSidecar()) {
            return ['closed' => 0, 'purged' => 0, 'skipped' => 0];
        }
        $now = new \DateTimeImmutable();
        $closed = 0;
        $purged = 0;
        $skipped = 0;

        $staleBefore = $now->modify(sprintf('-%d seconds', $this->config->maxTimeoutSec() + self::STALE_GRACE_SECONDS));
        foreach ($this->runs->findStaleOpenRuns($staleBefore) as $run) {
            try {
                if (ComputeRun::STATUS_QUEUED === $run->getStatus()) {
                    if ($this->closeQueued($run, $staleBefore)) {
                        ++$closed;
                    }
                    continue;
                }
                if ($this->isLost($run)) {
                    $run->setReason(self::REASON_LOST);
                    $run->markFinished(ComputeRun::STATUS_FAILED);
                    $this->runs->save($run);
                    $this->cancelQuietly($run);
                    ++$closed;
                }
            } catch (\Throwable $e) {
                ++$skipped;
                $this->logger->warning('ComputeRunReaper: stale run kept for next cycle', [
                    'run_id' => $run->getRunId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $purgeBefore = $now->modify(sprintf('-%d seconds', self::FINAL_PURGE_AFTER_SECONDS));
        $purgeAfter = $purgeBefore->modify(sprintf('-%d seconds', self::FINAL_PURGE_WINDOW_SECONDS));
        foreach ($this->runs->findFinalRunsBetween($purgeAfter, $purgeBefore) as $run) {
            try {
                $this->cancelQuietly($run);
                ++$purged;
            } catch (\Throwable $e) {
                ++$skipped;
                $this->logger->warning('ComputeRunReaper: purge deferred to next cycle', [
                    'run_id' => $run->getRunId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['closed' => $closed, 'purged' => $purged, 'skipped' => $skipped];
    }

    /**
     * A queued row carries a placeholder id until the sidecar accepted the
     * run, so the sidecar is not asked. The row stays while its approval is
     * pending (the hourly expiry ends that), or shortly after it was given
     * and the run is starting.
     */
    private function closeQueued(ComputeRun $run, \DateTimeImmutable $staleBefore): bool
    {
        $approvalId = $run->getApprovalId();
        $approval = null !== $approvalId ? $this->approvals->find($approvalId) : null;
        if ($approval instanceof Approval) {
            if ($approval->isPending()) {
                return false;
            }
            if (Approval::STATUS_APPROVED === $approval->getStatus() && ($approval->getDecidedAt() ?? 0) >= $staleBefore->getTimestamp()) {
                return false;
            }
        }

        $notApproved = $approval instanceof Approval && \in_array($approval->getStatus(), [
            Approval::STATUS_REJECTED,
            Approval::STATUS_EXPIRED,
        ], true);
        $run->setReason($notApproved ? self::REASON_NOT_APPROVED : self::REASON_LOST);
        $run->markFinished($notApproved ? ComputeRun::STATUS_CANCELLED : ComputeRun::STATUS_FAILED);
        $this->runs->save($run);

        return true;
    }

    private function isLost(ComputeRun $run): bool
    {
        try {
            $status = $this->client->status(ComputeWorkspaceService::ownerString($run->getUserId()), $run->getRunId());
        } catch (ComputeRefusedException $e) {
            if (404 === $e->getCode()) {
                return true;
            }

            throw $e;
        }

        return \in_array($status->status, [
            ComputeRun::STATUS_SUCCEEDED,
            ComputeRun::STATUS_FAILED,
            ComputeRun::STATUS_CANCELLED,
        ], true);
    }

    private function cancelQuietly(ComputeRun $run): void
    {
        try {
            $this->client->cancel(ComputeWorkspaceService::ownerString($run->getUserId()), $run->getRunId());
        } catch (ComputeRefusedException $e) {
            if (404 !== $e->getCode()) {
                throw $e;
            }
        }
    }
}
