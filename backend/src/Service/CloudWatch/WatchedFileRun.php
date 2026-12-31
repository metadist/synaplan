<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\ExternalIdentity;
use App\Entity\File;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Message\RunTaskOnWatchedFile;
use App\Model\WatchTry;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use App\Service\SavedTask\SavedTaskRunner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Runs the task of a watch on one file. The file is attached to the run like
 * a file a person attaches in a chat, so every step of the task has it.
 *
 * The files of one task run one after the other: the first run opens the chat
 * of the task, and each failure counts towards its automatic pause.
 *
 * The file is read before the run starts, so a task never sends a mail about a
 * file that no reader could read just now. Such a file is tried again, and
 * says that it was not read after the last try. A damaged or encrypted file
 * fails at once, also without a run. A file without text is an answer: the
 * task runs, and its steps are told.
 *
 * A failure is a terminal state. A watch whose task is gone or no longer
 * bound to it stops here and tells the cloud why, instead of failing every
 * new file.
 */
final readonly class WatchedFileRun
{
    private const BUSY_MILLISECONDS = 30000;

    public function __construct(
        private CloudWatchItemRepository $items,
        private CloudWatchRepository $watches,
        private TaskFile $file,
        private SavedTaskRunner $runner,
        private EntityManagerInterface $entityManager,
        private WatchTasks $tasks,
        private WatchPublisher $publisher,
        private WatchLocks $locks,
        private MessageBusInterface $bus,
    ) {
    }

    public function run(int $itemId, int $now, int $attempt = 1): void
    {
        $watchId = $this->items->find($itemId)?->getWatchId();
        $watch = null !== $watchId ? $this->watches->find($watchId) : null;
        if (!$watch instanceof CloudWatch) {
            return;
        }
        $lock = $this->locks->ofTask($watch);
        if (!$lock->acquire()) {
            if ($this->items->keepInQueue($itemId, $attempt)) {
                $this->bus->dispatch(new RunTaskOnWatchedFile($itemId, $attempt), [new DelayStamp(self::BUSY_MILLISECONDS)]);
            }

            return;
        }
        try {
            $this->runLocked($watch, $itemId, $now, $attempt);
        } finally {
            $lock->release();
        }
    }

    private function runLocked(CloudWatch $watch, int $itemId, int $now, int $attempt): void
    {
        $item = $this->items->take($itemId, $now, $attempt);
        if (!$item instanceof CloudWatchItem) {
            return;
        }
        // The run before this one may have changed the watch in another worker.
        $this->entityManager->refresh($watch);
        if (CloudWatch::STATE_ACTIVE !== $watch->getState()) {
            // Paused since the hand-over: the file waits for its watch.
            $item->mark(CloudWatchItem::STATE_WAITING, null);
            $this->entityManager->flush();

            return;
        }
        try {
            $stopped = $this->handle($watch, $item, $now, $attempt);
        } finally {
            $this->file->readingEnded($item, $watch);
        }
        $this->entityManager->flush();
        if ($stopped instanceof ExternalIdentity) {
            $this->publisher->changed($watch, $stopped);
        }
    }

    /**
     * @return ExternalIdentity|null the cloud person to tell when the watch stopped
     */
    private function handle(CloudWatch $watch, CloudWatchItem $item, int $now, int $attempt): ?ExternalIdentity
    {
        $lost = $this->tasks->lostReason($watch);
        if (null !== $lost) {
            $this->end($watch, $item, CloudWatchItem::REASON_FAILED_RUN);

            return $this->stop($watch, $lost);
        }
        $file = $this->file->of($item);
        if (!$file instanceof File) {
            // A task that is told to work on a file never runs without it.
            $this->end($watch, $item, CloudWatchItem::REASON_GONE);

            return null;
        }
        if (!$this->file->mayBeRead($file, $watch)) {
            // The person's own limit for reading files: tried again later.
            $item->mark(CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING);
            $this->entityManager->flush();
            $this->watches->tally((int) $watch->getId(), 'waiting');

            return null;
        }
        $reading = $this->file->read($file);
        if (TaskReading::NoReader === $reading) {
            $this->notRead($watch, $item, $file, $now, $attempt);

            return null;
        }
        if (TaskReading::Unreadable === $reading) {
            $this->end($watch, $item, CloudWatchItem::REASON_NO_TEXT);
            $this->file->release($file, false, $now);

            return null;
        }
        $stillNeeded = false;
        try {
            $result = $this->runner->run($watch->getOwnerId(), (int) $watch->getTaskId(), '', SavedTask::TRIGGER_FILE_EVENT, [
                'watch' => [
                    'id' => $watch->getId(),
                    'target_kind' => $watch->getTargetKind(),
                    'target_id' => $watch->getTargetId(),
                    'target_path' => $watch->getTargetPath(),
                ],
                'files' => [['id' => $file->getId(), 'name' => $file->getFileName(), 'cloud' => $file->getSource()]],
            ], [$file], function (SavedTaskRun $run) use ($item): void {
                // Written before the first step, so a file whose worker dies is known by its run.
                $item->setRunId($run->getId());
                $this->entityManager->flush();
            });
            // A run that started and failed comes back as a result, not as an
            // exception: the file is listed by what its run says.
            $failed = SavedTaskRun::STATUS_FAILED === $result['run']->getStatus();
            $stillNeeded = SavedTaskRun::STATUS_WAITING_APPROVAL === $result['run']->getStatus();
            $watch->setLastRunAt($now);
            $this->end($watch, $item, $failed ? CloudWatchItem::REASON_FAILED_RUN : null);
        } catch (\Throwable $error) {
            // A refused start is listed as not started and is no part of the
            // failing; an error that is no refusal is a failed run.
            $failed = RefusedStart::isAFailedRun($error, $this->tasks->pausedAutomatically($watch));
            $this->end($watch, $item, $failed ? CloudWatchItem::REASON_FAILED_RUN : CloudWatchItem::REASON_NOT_STARTED);
        }
        $this->file->release($file, $stillNeeded, $now);

        return $failed ? $this->stopWhenFailing($watch) : null;
    }

    /** No reader answered. The file goes back into the queue, or fails after the last try. */
    private function notRead(CloudWatch $watch, CloudWatchItem $item, File $file, int $now, int $attempt): void
    {
        if ($attempt >= WatchTry::LAST) {
            $this->end($watch, $item, CloudWatchItem::REASON_NOT_READ);
            $this->file->release($file, false, $now);

            return;
        }
        if ($this->items->putBack((int) $item->getId(), new WatchTry($attempt + 1))) {
            $this->bus->dispatch(new RunTaskOnWatchedFile((int) $item->getId(), $attempt + 1), [new DelayStamp(1000 * WatchTry::pauseAfter($attempt))]);
        }
    }

    /** The file is done, or it failed for this reason. */
    private function end(CloudWatch $watch, CloudWatchItem $item, ?string $failure): void
    {
        $item->mark(null === $failure ? CloudWatchItem::STATE_DONE : CloudWatchItem::STATE_FAILED, $failure);
        $this->entityManager->flush();
        $this->watches->tally((int) $watch->getId(), null === $failure ? 'done' : 'failed');
    }

    /**
     * The watch stops, and says why, once failed runs have paused its task
     * and its last files all failed. A task that still runs has not given
     * up: a watch its owner started again is not stopped by the first new
     * failure because of the files that failed before. The row is read from
     * the stored files, so this file is written first.
     */
    private function stopWhenFailing(CloudWatch $watch): ?ExternalIdentity
    {
        $this->entityManager->flush();
        if ($this->tasks->pausedAutomatically($watch)
            && $this->items->lastAllFailed((int) $watch->getId(), CloudWatch::FAILING_AFTER)) {
            return $this->stop($watch, CloudWatch::REASON_FAILING);
        }

        return null;
    }

    /**
     * A deleted task, or one that keeps failing, leaves the watch waiting
     * for its owner; a task its owner moved to another trigger ends the watch.
     */
    private function stop(CloudWatch $watch, string $reason): ?ExternalIdentity
    {
        $needsOwner = in_array($reason, [CloudWatch::REASON_TASK_GONE, CloudWatch::REASON_FAILING], true);
        $watch->mark($needsOwner ? CloudWatch::STATE_ATTENTION : CloudWatch::STATE_STOPPED, $reason);
        $identityId = $watch->getIdentityId();
        $identity = null !== $identityId ? $this->entityManager->find(ExternalIdentity::class, $identityId) : null;
        if (!$identity instanceof ExternalIdentity) {
            return null;
        }
        $this->watches->stamp($watch, $identity->getInstanceId());

        return $identity;
    }
}
