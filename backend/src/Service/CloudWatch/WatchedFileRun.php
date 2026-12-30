<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\ExternalIdentity;
use App\Entity\File;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use App\Repository\FileRepository;
use App\Service\SavedTask\SavedTaskRunner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Runs the task of a watch on one file. The file is attached to the run like
 * a file a person attaches in a chat, so every step of the task has it.
 *
 * A failure is a terminal state. A watch whose task is gone or no longer
 * bound to it stops here and tells the cloud why, instead of failing every
 * new file.
 */
final readonly class WatchedFileRun
{
    public function __construct(
        private CloudWatchItemRepository $items,
        private CloudWatchRepository $watches,
        private FileRepository $files,
        private SavedTaskRunner $runner,
        private EntityManagerInterface $entityManager,
        private WatchTasks $tasks,
        private WatchPublisher $publisher,
    ) {
    }

    public function run(int $itemId, int $now): void
    {
        $item = $this->items->take($itemId, $now);
        if (!$item instanceof CloudWatchItem) {
            return;
        }
        $watch = $this->watches->find($item->getWatchId());
        if (!$watch instanceof CloudWatch) {
            return;
        }
        if (CloudWatch::STATE_ACTIVE !== $watch->getState()) {
            // Paused since the hand-over: the file waits for its watch.
            $item->mark(CloudWatchItem::STATE_WAITING, null);
            $this->entityManager->flush();

            return;
        }
        $stopped = $this->handle($watch, $item, $now);
        $this->entityManager->flush();
        if ($stopped instanceof ExternalIdentity) {
            $this->publisher->changed($watch, $stopped);
        }
    }

    /**
     * @return ExternalIdentity|null the cloud person to tell when the watch stopped
     */
    private function handle(CloudWatch $watch, CloudWatchItem $item, int $now): ?ExternalIdentity
    {
        $lost = $this->tasks->lostReason($watch);
        if (null !== $lost) {
            $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_FAILED_RUN);
            $watch->addCount('failed');

            return $this->stop($watch, $lost);
        }
        $file = null !== $item->getFileId() ? $this->files->find($item->getFileId()) : null;
        if (!$file instanceof File) {
            // A task that is told to work on a file never runs without it.
            $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_GONE);
            $watch->addCount('failed');

            return null;
        }
        try {
            $result = $this->runner->run($watch->getOwnerId(), (int) $watch->getTaskId(), '', SavedTask::TRIGGER_FILE_EVENT, [
                'watch' => [
                    'id' => $watch->getId(),
                    'target_kind' => $watch->getTargetKind(),
                    'target_id' => $watch->getTargetId(),
                    'target_path' => $watch->getTargetPath(),
                ],
                'files' => [['id' => $file->getId(), 'name' => $file->getFileName(), 'cloud' => $file->getSource()]],
            ], [$file]);
            // A run that started and failed comes back as a result, not as an
            // exception: the file is listed by what its run says.
            $failed = SavedTaskRun::STATUS_FAILED === $result['run']->getStatus();
            $item->mark($failed ? CloudWatchItem::STATE_FAILED : CloudWatchItem::STATE_DONE, $failed ? CloudWatchItem::REASON_FAILED_RUN : null);
            $item->setRunId($result['run']->getId());
            $watch->setLastRunAt($now);
            $watch->addCount($failed ? 'failed' : 'done');
        } catch (\Throwable $error) {
            // A refused start is listed as not started and is no part of the
            // failing; an error that is no refusal is a failed run.
            $failed = RefusedStart::isAFailedRun($error, $this->tasks->pausedAutomatically($watch));
            $item->mark(CloudWatchItem::STATE_FAILED, $failed ? CloudWatchItem::REASON_FAILED_RUN : CloudWatchItem::REASON_NOT_STARTED);
            $watch->addCount('failed');
        }

        return $failed ? $this->stopWhenFailing($watch) : null;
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
