<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\ExternalIdentity;
use App\Entity\SavedTaskRun;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use App\Service\SavedTask\SavedTaskDisabledException;
use App\Service\SavedTask\SavedTaskRunner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A version that has been quiet long enough is finished: a searchable copy
 * is done, and a task watch starts its task. A failure is a terminal state.
 * A watch whose task is gone or no longer bound to it stops here and tells
 * the cloud why, instead of failing every new file.
 */
final readonly class WatchPromoter
{
    public function __construct(
        private CloudWatchItemRepository $items,
        private CloudWatchRepository $watches,
        private SavedTaskRunner $runner,
        private QuietPeriod $quiet,
        private EntityManagerInterface $entityManager,
        private WatchTasks $tasks,
        private WatchPublisher $publisher,
    ) {
    }

    public function promote(int $now): int
    {
        $done = 0;
        /** @var list<array{CloudWatch, ExternalIdentity}> $stopped */
        $stopped = [];
        foreach ($this->items->due($now - QuietPeriod::SECONDS) as $item) {
            if ($this->finish($item, $now, $stopped)) {
                ++$done;
            }
        }
        $this->entityManager->flush();
        foreach ($stopped as [$watch, $identity]) {
            $this->publisher->changed($watch, $identity);
        }

        return $done;
    }

    /**
     * @param list<array{CloudWatch, ExternalIdentity}> $stopped
     */
    private function finish(CloudWatchItem $item, int $now, array &$stopped): bool
    {
        $watch = $this->watches->find($item->getWatchId());
        if (!$watch instanceof CloudWatch || CloudWatch::STATE_ACTIVE !== $watch->getState()) {
            return false;
        }
        if (!$this->quiet->due($item->getUpdated(), $now)) {
            return false;
        }
        if ($watch->isSearchable() || null === $watch->getTaskId()) {
            $item->mark(CloudWatchItem::STATE_DONE, null);
            $watch->addCount('done');

            return true;
        }
        $lost = $this->tasks->lostReason($watch);
        if (null !== $lost) {
            $this->stop($watch, $lost, $stopped);
            $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_FAILED_RUN);
            $watch->addCount('failed');

            return true;
        }
        try {
            $result = $this->runner->run($watch->getOwnerId(), (int) $watch->getTaskId(), '', 'file_event', [
                'watch' => [
                    'id' => $watch->getId(),
                    'target_kind' => $watch->getTargetKind(),
                    'target_id' => $watch->getTargetId(),
                ],
            ]);
            // A run that started and failed comes back as a result, not as an
            // exception: the file is listed by what its run says.
            $failed = SavedTaskRun::STATUS_FAILED === $result['run']->getStatus();
            $item->mark($failed ? CloudWatchItem::STATE_FAILED : CloudWatchItem::STATE_DONE, $failed ? CloudWatchItem::REASON_FAILED_RUN : null);
            $item->setRunId($result['run']->getId());
            $watch->setLastRunAt($now);
            $watch->addCount($failed ? 'failed' : 'done');
        } catch (\Throwable $refusal) {
            // A start that is refused for a task its owner turned off, for a
            // paused agent, or because Saved Tasks are off for the account is
            // no failed run: the file is listed as not started and is no part
            // of the failing. One that is refused because failed runs turned
            // the task off is.
            $failed = $refusal instanceof SavedTaskDisabledException
                && SavedTaskDisabledException::TASK_OFF === $refusal->reason
                && $this->tasks->pausedAutomatically($watch);
            $item->mark(CloudWatchItem::STATE_FAILED, $failed ? CloudWatchItem::REASON_FAILED_RUN : CloudWatchItem::REASON_NOT_STARTED);
            $watch->addCount('failed');
        }
        if ($failed) {
            $this->stopWhenFailing($watch, $stopped);
        }

        return true;
    }

    /**
     * The watch stops, and says why, once failed runs have paused its task
     * and its last files all failed. A task that still runs has not given
     * up: a watch its owner started again is not stopped by the first new
     * failure because of the files that failed before. The row is read from
     * the stored files, so this file is written first.
     *
     * @param list<array{CloudWatch, ExternalIdentity}> $stopped
     */
    private function stopWhenFailing(CloudWatch $watch, array &$stopped): void
    {
        $this->entityManager->flush();
        if ($this->tasks->pausedAutomatically($watch)
            && $this->items->lastAllFailed((int) $watch->getId(), CloudWatch::FAILING_AFTER)) {
            $this->stop($watch, CloudWatch::REASON_FAILING, $stopped);
        }
    }

    /**
     * A deleted task, or one that keeps failing, leaves the watch waiting
     * for its owner; a task its owner moved to another trigger ends the watch.
     *
     * @param list<array{CloudWatch, ExternalIdentity}> $stopped
     */
    private function stop(CloudWatch $watch, string $reason, array &$stopped): void
    {
        $needsOwner = in_array($reason, [CloudWatch::REASON_TASK_GONE, CloudWatch::REASON_FAILING], true);
        $watch->mark($needsOwner ? CloudWatch::STATE_ATTENTION : CloudWatch::STATE_STOPPED, $reason);
        $identityId = $watch->getIdentityId();
        $identity = null !== $identityId ? $this->entityManager->find(ExternalIdentity::class, $identityId) : null;
        if (!$identity instanceof ExternalIdentity) {
            return;
        }
        $this->watches->stamp($watch, $identity->getInstanceId());
        $stopped[] = [$watch, $identity];
    }
}
