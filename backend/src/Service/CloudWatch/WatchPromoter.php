<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Message\ReadWatchedFile;
use App\Message\RunTaskOnWatchedFile;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Hands every file that has been quiet long enough to the worker: a watch that
 * keeps files searchable has it read, a watch with a task has the task run on
 * it. The sweep itself reads nothing and runs nothing, because it is stopped
 * after five minutes and a run cut off there would never end.
 */
final readonly class WatchPromoter
{
    /** A file that waited for the hourly limit, or for the person's reading limit, is tried again after this. */
    public const LIMIT_WAIT_SECONDS = 3600;
    /** A queued file no worker took by then is handed over again. Taking it is atomic, so it is never handled twice. */
    public const LOST_SECONDS = 3600;

    public function __construct(
        private CloudWatchItemRepository $items,
        private CloudWatchRepository $watches,
        private WatchLimits $limits,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
    ) {
    }

    public function promote(int $now): int
    {
        $ready = [
            ...$this->items->due($now - QuietPeriod::SECONDS),
            ...$this->released($now),
            ...$this->items->lostInQueue($now - self::LOST_SECONDS),
        ];
        $messages = [];
        foreach ($ready as $item) {
            $watch = $this->watches->find($item->getWatchId());
            if (!$watch instanceof CloudWatch) {
                continue;
            }
            if (CloudWatchItem::REASON_LIMIT_WAITING === $item->getReason()) {
                $watch->takeCount('waiting');
            }
            $item->mark(CloudWatchItem::STATE_QUEUED, null);
            $messages[] = $watch->isSearchable()
                ? new ReadWatchedFile((int) $item->getId())
                : new RunTaskOnWatchedFile((int) $item->getId());
        }
        // Written before the hand-over, so a fast worker finds the file queued.
        $this->entityManager->flush();
        foreach ($messages as $message) {
            $this->bus->dispatch($message);
        }

        return count($messages);
    }

    /**
     * Files over the hourly limit of their watch, as many as fit into this hour.
     *
     * @return list<CloudWatchItem>
     */
    private function released(int $now): array
    {
        $released = [];
        $room = [];
        foreach ($this->items->heldByLimit($now - self::LIMIT_WAIT_SECONDS) as $item) {
            $watchId = $item->getWatchId();
            if (!isset($room[$watchId])) {
                $watch = $this->watches->find($watchId);
                $room[$watchId] = $watch instanceof CloudWatch
                    ? $this->limits->perHour($watch->isSearchable()) - $this->items->countHandledSince($watchId, $now - self::LIMIT_WAIT_SECONDS)
                    : 0;
            }
            if ($room[$watchId] <= 0) {
                continue;
            }
            --$room[$watchId];
            $released[] = $item;
        }

        return $released;
    }
}
