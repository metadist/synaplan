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
 * This is where the hourly limits hold, for every file that is handed on. What
 * does not fit into the hour of its watch or its cloud comes in a later hour.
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
        $this->items->forgetAbandoned($now);
        $hour = new WatchHour($this->items, $this->watches, $this->entityManager, $this->limits, $now - 3600);
        $messages = [];
        /** @var array<int, int> $waiting watch id => files that wait more, or fewer, than before */
        $waiting = [];
        // Files whose message was lost were let in before all others, so they go
        // first. They are read in this hour, so they need room in it: what does
        // not fit stays in the queue and is first again in the next sweep.
        $lost = $now - self::LOST_SECONDS;
        foreach ($this->items->watchesLostInQueue($lost) as $watchId) {
            foreach ($this->handOnWithRoom($watchId, $hour, fn (int $room): array => $this->items->lostInQueue($watchId, $lost, $room)) as $message) {
                $messages[] = $message;
            }
        }
        // Files that were held back came before the new ones: new files could
        // otherwise take every hour, and these would never have a turn.
        $held = $now - self::LIMIT_WAIT_SECONDS;
        foreach ($this->items->watchesHeldByLimit($held) as $watchId) {
            foreach ($this->handOnWithRoom($watchId, $hour, fn (int $room): array => $this->items->heldByLimit($watchId, $held, $room)) as $message) {
                $waiting[$watchId] = ($waiting[$watchId] ?? 0) - 1;
                $messages[] = $message;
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

    /**
     * @param callable(int): list<CloudWatchItem> $files the files of the watch, at most as many as there is room for
     *
     * @return list<ReadWatchedFile|RunTaskOnWatchedFile>
     */
    private function handOnWithRoom(int $watchId, WatchHour $hour, callable $files): array
    {
        $watch = $this->watches->find($watchId);
        $room = $watch instanceof CloudWatch ? $hour->room($watch) : 0;
        if (!$watch instanceof CloudWatch || 0 === $room) {
            return [];
        }

        return array_map(fn (CloudWatchItem $item): ReadWatchedFile|RunTaskOnWatchedFile => $this->handOn($watch, $item, $hour), $files($room));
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
