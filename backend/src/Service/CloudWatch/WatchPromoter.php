<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Message\ReadWatchedFile;
use App\Message\RunTaskOnWatchedFile;
use App\Model\WatchTry;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Hands every file that has been quiet long enough to the worker: a watch that
 * keeps files searchable has it read, a watch with a task has the task run on
 * it. The sweep itself reads nothing and runs nothing, because it is stopped
 * after five minutes and a run cut off there would never end.
 *
 * This is where the hourly limits hold. What does not fit into the hour of
 * its watch or its cloud is held back and comes in a later hour.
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
        $hour = new WatchHour($this->items, $this->watches, $this->entityManager, $this->limits, $now - 3600);
        $messages = [];
        /** @var array<int, int> $waiting watch id => files that wait more, or fewer, than before */
        $waiting = [];
        // These had their place in an earlier hour, so they are not held back again.
        foreach ($this->items->lostInQueue($now - self::LOST_SECONDS) as $item) {
            $watch = $this->watches->find($item->getWatchId());
            if ($watch instanceof CloudWatch) {
                $messages[] = $this->handOn($watch, $item, $hour);
            }
        }
        // Files that were held back came first, so they go first: new files
        // could otherwise take every hour, and these would never have a turn.
        $held = $now - self::LIMIT_WAIT_SECONDS;
        foreach ($this->items->watchesHeldByLimit($held) as $watchId) {
            $watch = $this->watches->find($watchId);
            $room = $watch instanceof CloudWatch ? $hour->room($watch) : 0;
            if (!$watch instanceof CloudWatch || 0 === $room) {
                continue;
            }
            foreach ($this->items->heldByLimit($watchId, $held, $room) as $item) {
                $waiting[$watchId] = ($waiting[$watchId] ?? 0) - 1;
                $messages[] = $this->handOn($watch, $item, $hour);
            }
        }
        foreach ($this->items->due($now - QuietPeriod::SECONDS) as $item) {
            $watch = $this->watches->find($item->getWatchId());
            if (!$watch instanceof CloudWatch) {
                continue;
            }
            if ($hour->room($watch) > 0) {
                $messages[] = $this->handOn($watch, $item, $hour);
                continue;
            }
            $item->mark(CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING);
            $waiting[$item->getWatchId()] = ($waiting[$item->getWatchId()] ?? 0) + 1;
        }
        // Written before the hand-over, so a fast worker finds the file queued.
        $this->entityManager->flush();
        foreach ($waiting as $watchId => $by) {
            $this->watches->tally($watchId, 'waiting', $by);
        }
        foreach ($messages as $message) {
            $this->bus->dispatch($message);
        }

        return count($messages);
    }

    private function handOn(CloudWatch $watch, CloudWatchItem $item, WatchHour $hour): ReadWatchedFile|RunTaskOnWatchedFile
    {
        $hour->use($watch);
        // A file whose message was lost goes on with the try it was at.
        $try = WatchTry::of($item->getReason());
        $item->mark(CloudWatchItem::STATE_QUEUED, $try->reason());

        return $watch->isSearchable()
            ? new ReadWatchedFile((int) $item->getId(), $try->number)
            : new RunTaskOnWatchedFile((int) $item->getId(), $try->number);
    }
}
