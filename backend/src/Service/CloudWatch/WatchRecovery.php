<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\SavedTaskRun;
use App\Message\ReadWatchedFile;
use App\Message\RunTaskOnWatchedFile;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use App\Repository\SavedTaskRunRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Files whose worker ended in the middle, for example because it was stopped
 * or ran out of memory. Reading a file again harms nothing, so it is read
 * once more. A task may have sent a mail already, so it is started again only
 * when no run of it was started for this file. A file that stops the worker
 * a second time is given up.
 */
final readonly class WatchRecovery
{
    public function __construct(
        private CloudWatchItemRepository $items,
        private CloudWatchRepository $watches,
        private SavedTaskRunRepository $runs,
        private WatchLocks $locks,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @return array{again: int, ended: int}
     */
    public function recover(int $cutoff): array
    {
        $messages = [];
        $ended = 0;
        foreach ($this->items->stuckRunning($cutoff) as $item) {
            $watch = $this->watches->find($item->getWatchId());
            $lock = $watch instanceof CloudWatch ? $this->lockOf($watch, $item) : null;
            if (null !== $lock && !$lock->acquire()) {
                // Not stuck, only slow: a worker is still on it.
                continue;
            }
            try {
                $this->entityManager->refresh($item);
                if (CloudWatchItem::STATE_RUNNING !== $item->getState() || $item->getUpdated() > $cutoff) {
                    continue;
                }
                $message = $this->next($watch, $item);
                if (null === $message) {
                    ++$ended;
                } elseif ($this->items->putBack((int) $item->getId(), CloudWatchItem::REASON_INTERRUPTED)) {
                    $messages[] = $message;
                }
            } finally {
                $lock?->release();
            }
        }
        foreach ($messages as $message) {
            $this->bus->dispatch($message);
        }

        return ['again' => count($messages), 'ended' => $ended];
    }

    /** The lock the worker of this file holds while it is alive. */
    private function lockOf(CloudWatch $watch, CloudWatchItem $item): ?SharedLockInterface
    {
        if (!$watch->isSearchable()) {
            return $this->locks->ofTask($watch);
        }

        return null !== $item->getFileId() ? $this->locks->ofFile($item->getFileId()) : null;
    }

    /** What to do with the file once more, or null when it ends here. */
    private function next(?CloudWatch $watch, CloudWatchItem $item): ReadWatchedFile|RunTaskOnWatchedFile|null
    {
        if (!$watch instanceof CloudWatch) {
            $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_GONE);
            $this->entityManager->flush();

            return null;
        }
        $secondTime = CloudWatchItem::REASON_INTERRUPTED === $item->getReason();
        if ($watch->isSearchable()) {
            return new ReadWatchedFile((int) $item->getId(), $secondTime ? WatchedFileReading::GIVE_UP : 1);
        }
        if (null === $item->getRunId() && !$secondTime) {
            return new RunTaskOnWatchedFile((int) $item->getId());
        }
        $run = null !== $item->getRunId() ? $this->runs->find($item->getRunId()) : null;
        $done = $run instanceof SavedTaskRun && in_array($run->getStatus(), [SavedTaskRun::STATUS_COMPLETED, SavedTaskRun::STATUS_WAITING_APPROVAL], true);
        $item->mark($done ? CloudWatchItem::STATE_DONE : CloudWatchItem::STATE_FAILED, $done ? null : CloudWatchItem::REASON_FAILED_RUN);
        $this->entityManager->flush();
        $this->watches->tally((int) $watch->getId(), $done ? 'done' : 'failed');

        return null;
    }
}
