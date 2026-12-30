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
            $message = $this->next($item);
            if (null === $message) {
                // Written at once: the next file must not find the run of this one.
                $this->entityManager->flush();
                ++$ended;
            } elseif ($this->items->putBack((int) $item->getId(), CloudWatchItem::REASON_INTERRUPTED)) {
                $messages[] = $message;
            }
        }
        foreach ($messages as $message) {
            $this->bus->dispatch($message);
        }

        return ['again' => count($messages), 'ended' => $ended];
    }

    /** What to do with the file once more, or null when it ends here. */
    private function next(CloudWatchItem $item): ReadWatchedFile|RunTaskOnWatchedFile|null
    {
        $watch = $this->watches->find($item->getWatchId());
        if (!$watch instanceof CloudWatch) {
            $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_GONE);

            return null;
        }
        $secondTime = CloudWatchItem::REASON_INTERRUPTED === $item->getReason();
        if ($watch->isSearchable()) {
            return new ReadWatchedFile((int) $item->getId(), $secondTime ? WatchedFileReading::GIVE_UP : 1);
        }
        $run = $this->runs->startedByFileSince((int) $watch->getTaskId(), $item->getUpdated());
        if (!$run instanceof SavedTaskRun && !$secondTime) {
            return new RunTaskOnWatchedFile((int) $item->getId());
        }
        $done = $run instanceof SavedTaskRun && in_array($run->getStatus(), [SavedTaskRun::STATUS_COMPLETED, SavedTaskRun::STATUS_WAITING_APPROVAL], true);
        $item->setRunId($run?->getId());
        $item->mark($done ? CloudWatchItem::STATE_DONE : CloudWatchItem::STATE_FAILED, $done ? null : CloudWatchItem::REASON_FAILED_RUN);
        $watch->addCount($done ? 'done' : 'failed');

        return null;
    }
}
