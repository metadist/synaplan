<?php

declare(strict_types=1);

namespace App\Service\File\Index;

use App\Entity\File;
use App\Message\IndexFileChunks;
use App\Model\FileIndexingRow;
use App\Repository\FileIndexingQuery;
use App\Repository\FileRepository;
use App\Service\File\FileFailure;
use App\Service\File\VectorizationService;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * One short piece of a file that is indexed in the background. The place is
 * stored after every window, so the piece after a killed worker goes on where
 * that one stopped, and the file is looked up again: a file deleted, replaced
 * or moved meanwhile is not indexed as it was before.
 */
final readonly class IndexStep
{
    /** Then the next file in the queue has its turn. */
    public const STEP_SECONDS = 10;

    /** Attempts at the same place before the file is given up. */
    private const MAX_ATTEMPTS = 4;
    private const RETRY_DELAY_MS = 15_000;
    /** After this a message that found the file taken looks again. */
    private const BUSY_DELAY_MS = 30_000;
    /** Looks at a vector store that is away; then the reaper goes on looking, and gives up in the end. */
    private const MAX_WAITS = 5;

    public function __construct(
        private VectorizationService $vectors,
        private VectorStorageFacade $storage,
        private IndexSpool $spool,
        private FileIndexingQuery $rows,
        private FileRepository $files,
        private IndexCompletion $completion,
        private MessageBusInterface $bus,
        private EventDispatcherInterface $events,
        private LoggerInterface $logger,
    ) {
    }

    public function run(int $userId, int $fileId, string $token, int $step): void
    {
        $row = $this->rows->find($fileId);
        if (null === $row) {
            $this->storage->deleteByFile($userId, $fileId);

            return;
        }
        $run = $this->spool->load($row->path, $fileId);
        if (null === $run || $run->token !== $token || $run->step > $step) {
            return;
        }
        if ($run->step < $step) {
            // Another node wrote the state a moment ago and this one does not see it yet.
            throw new \RuntimeException('The state of the index run is not here yet');
        }
        $lock = $this->completion->lock($fileId);
        if (!$lock->acquire()) {
            $this->bus->dispatch(new IndexFileChunks($userId, $fileId, $token, $step), [new DelayStamp(self::BUSY_DELAY_MS)]);

            return;
        }
        try {
            $this->work($run, $row, $lock);
        } finally {
            $lock->release();
        }
    }

    private function work(IndexRun $run, FileIndexingRow $row, LockInterface $lock): void
    {
        if (!$this->isCurrent($run, $row)) {
            return;
        }
        if ($run->store !== $this->storage->getProviderName()) {
            if (++$run->waits <= self::MAX_WAITS && $this->spool->save($row->path, $run)) {
                $this->bus->dispatch(new IndexFileChunks($run->userId, $run->fileId, $run->token, $run->step), [new DelayStamp(self::BUSY_DELAY_MS * $run->waits)]);
            }

            return;
        }
        // Counted before the work: a file that kills its worker is given up too.
        if (++$run->attempts > self::MAX_ATTEMPTS) {
            $this->giveUp($run, FileFailure::NOT_SAVED);

            return;
        }
        if (!$this->spool->save($row->path, $run)) {
            return;
        }

        $chunks = $this->spool->chunks($row->path, $run);
        if (0 === $run->next) {
            // Nothing of this run is saved: whatever is there is of an earlier one. Without this the run is tried again.
            $this->storage->deleteByFile($run->userId, $run->fileId, true);
        } else {
            // A worker that died after storing a window and before saving its place left that window behind.
            $this->storage->keepFirstChunks($run->userId, $run->fileId, $run->stored);
        }
        $stalled = false;
        // Chunks passed over at the last attempt; they count once the next ones are in the index.
        $passed = 0;
        $passedToEnd = false;
        $current = true;
        // How far the run is saved: less than what was read when the model broke off in between.
        $saved = $run->offset;
        if ($chunks->valid()) {
            $until = microtime(true) + self::STEP_SECONDS;
            [$stored, $failed] = [0, 0];
            $this->vectors->indexChunks($chunks, $run->userId, $run->fileId, $run->groupKey, $run->fileType, $run->modelId,
                function (IndexedPart $part) use ($run, $row, $lock, $chunks, $until, &$stored, &$failed, &$passed, &$passedToEnd, &$stalled, &$current, &$saved): bool {
                    [$gained, $lost] = [$part->stored - $stored, $part->failed - $failed];
                    [$stored, $failed] = [$part->stored, $part->failed];
                    if (0 === $gained && $lost > 0) {
                        if (self::MAX_ATTEMPTS === $run->attempts && 0 === $passed) {
                            // Waiting did not help. The next chunks tell a model that is away from a text it cannot take.
                            [$passed, $passedToEnd] = [$lost, self::atEnd($chunks)];

                            return false;
                        }
                        // The model answers nothing at all: wait for it instead of leaving the text out.
                        $stalled = true;

                        return true;
                    }
                    $run->advance($chunks->offset(), $chunks->key(), $gained, $lost + $passed);
                    $passed = 0;
                    $folder = $run->groupKey;
                    $current = $this->spool->save($row->path, $run)
                        ? $this->isCurrent($run, $this->rows->find($run->fileId))
                        : $this->discarded($run);
                    $moved = $folder !== $run->groupKey;
                    if ($current && $moved) {
                        $this->spool->save($row->path, $run);
                    }
                    $lock->refresh();
                    $saved = $run->offset;

                    return !$current || $moved || microtime(true) >= $until;
                },
                $run->store,
            );
        }
        if (!$current) {
            return;
        }
        if ($passedToEnd) {
            // What the model does not take is the end of the file.
            $run->failed += $passed;
            $this->finish($run, $row->path);

            return;
        }
        if ($stalled || $saved !== $chunks->offset()) {
            $this->bus->dispatch(new IndexFileChunks($run->userId, $run->fileId, $run->token, $run->step), [new DelayStamp(self::RETRY_DELAY_MS * 2 ** $run->attempts)]);

            return;
        }
        if ($chunks->valid()) {
            ++$run->step;
            if ($this->spool->save($row->path, $run)) {
                $this->rows->touch($run->fileId);
                $this->bus->dispatch(new IndexFileChunks($run->userId, $run->fileId, $run->token, $run->step));
            }

            return;
        }
        $this->finish($run, $row->path);
    }

    private static function atEnd(SpooledChunks $chunks): bool
    {
        return !$chunks->valid();
    }

    /**
     * The file was deleted or is read again. That took the entries along, but
     * not those of the window that was on its way.
     */
    private function discarded(IndexRun $run): bool
    {
        $this->storage->deleteByFile($run->userId, $run->fileId);

        return false;
    }

    /**
     * Whether the file still waits for this run. A deleted file takes its
     * entries along, and so does one that got new text or left its source; a
     * moved one gets them in its new folder.
     */
    private function isCurrent(IndexRun $run, ?FileIndexingRow $row): bool
    {
        if (null === $row) {
            return $this->discarded($run);
        }
        if (!$row->isIndexing()) {
            $this->completion->discard($run, $row->path);

            // Only a run that was done and died before it could clean up has entries that count.
            return 'vectorized' !== $row->status && $this->discarded($run);
        }
        if ($row->groupKey !== $run->rowGroup) {
            $run->groupKey = $row->groupKey ?? '';
            $run->rowGroup = $row->groupKey;
            $this->storage->updateGroupKey($run->userId, $run->fileId, $run->groupKey);
        }
        $this->rows->touch($run->fileId);

        return true;
    }

    private function finish(IndexRun $run, string $path): void
    {
        if (0 === $run->stored) {
            $this->giveUp($run, FileFailure::NOT_SAVED);

            return;
        }
        $file = $this->files->find($run->fileId);
        if (!$file instanceof File) {
            $this->storage->deleteByFile($run->userId, $run->fileId);

            return;
        }
        if (!$this->completion->succeed($file, $run->stored, $run, $path, $run->version, $run->stamp)) {
            // Moved or replaced at the last moment: a moved one is done after another look.
            if ($this->isCurrent($run, $this->rows->find($run->fileId)) && $this->spool->save($path, $run)) {
                $this->bus->dispatch(new IndexFileChunks($run->userId, $run->fileId, $run->token, $run->step));
            }

            return;
        }
        $this->events->dispatch(new FileIndexed($run->fileId, $run->userId, $run->groupKey));
        $this->logger->info('IndexStep: the file is in the index', ['file_id' => $run->fileId, 'chunks' => $run->stored, 'left_out' => $run->failed]);
    }

    private function giveUp(IndexRun $run, string $failure): void
    {
        $this->logger->error('IndexStep: indexing is given up', ['file_id' => $run->fileId, 'at_chunk' => $run->next, 'stored' => $run->stored]);
        $file = $this->files->find($run->fileId);
        if ($file instanceof File && !$this->completion->giveUp($file, $run, $failure)) {
            $this->discarded($run);
        }
    }
}
