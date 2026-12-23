<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\UserRepository;
use App\Service\Hub\HubApprovals;
use Psr\Log\LoggerInterface;

final readonly class ApprovalExpiryService
{
    /** Longer than any run works before it pauses; older rejections are history. */
    private const REJECTED_LOOKBACK_SECONDS = 86400;

    public function __construct(
        private ApprovalRepository $approvalRepository,
        private UnapprovedTaskRun $unapprovedRun,
        private UserRepository $userRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function sweep(\DateTimeImmutable $now): int
    {
        $expired = $this->approvalRepository->findExpiredPending($now->getTimestamp());
        $count = 0;
        foreach ($expired as $approval) {
            $id = $approval->getId();
            if (null === $id || !$this->approvalRepository->expireIfPending($id, $now->getTimestamp())) {
                continue;
            }
            $approval->markExpired();
            $this->unapprovedRun->expired($approval);
            ++$count;
        }
        $this->approvalRepository->flush();
        // Rejected while the run was still working on its other steps: the
        // request found no waiting run to end.
        foreach ($this->approvalRepository->findRejectedWithWaitingRun($now->getTimestamp() - self::REJECTED_LOOKBACK_SECONDS) as $approval) {
            $this->unapprovedRun->rejected($approval);
        }
        // An approved hub call runs when its client asks again; one nobody
        // asked for again within the approval's lifetime must not stay approved.
        $count += $this->approvalRepository->expireApproved(HubApprovals::REQUESTER_PREFIX, $now->getTimestamp());
        if ($count > 0) {
            $this->logger->info('Expired pending approvals', ['count' => $count]);
        }

        return $count;
    }

    /**
     * @return list<array{user: User, approvals: list<Approval>}>
     */
    public function pendingForDigest(): array
    {
        $pending = $this->approvalRepository->findPending();
        $byUser = [];
        foreach ($pending as $approval) {
            $userId = $approval->getOwnerId();
            $byUser[$userId] ??= [];
            $byUser[$userId][] = $approval;
        }

        $out = [];
        foreach ($byUser as $userId => $approvals) {
            $user = $this->userRepository->find($userId);
            if ($user instanceof User) {
                $out[] = ['user' => $user, 'approvals' => $approvals];
            }
        }

        return $out;
    }
}
