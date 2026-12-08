<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\ExternalIdentity;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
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
            $item->mark(CloudWatchItem::STATE_DONE, null);
            $item->setRunId($result['run']->getId());
            $watch->setLastRunAt($now);
            $watch->addCount('done');
        } catch (\Throwable) {
            $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_FAILED_RUN);
            $watch->addCount('failed');
        }

        return true;
    }

    /**
     * A deleted task leaves the watch waiting for another task; a task its
     * owner moved to another trigger ends the watch.
     *
     * @param list<array{CloudWatch, ExternalIdentity}> $stopped
     */
    private function stop(CloudWatch $watch, string $reason, array &$stopped): void
    {
        $watch->mark(CloudWatch::REASON_TASK_GONE === $reason ? CloudWatch::STATE_ATTENTION : CloudWatch::STATE_STOPPED, $reason);
        $identityId = $watch->getIdentityId();
        $identity = null !== $identityId ? $this->entityManager->find(ExternalIdentity::class, $identityId) : null;
        if (!$identity instanceof ExternalIdentity) {
            return;
        }
        $this->watches->stamp($watch, $identity->getInstanceId());
        $stopped[] = [$watch, $identity];
    }
}
