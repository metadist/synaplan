<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\File;
use App\Entity\User;
use App\Message\ReadWatchedFile;
use App\Model\FileIndexingRow;
use App\Model\WatchTry;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use App\Repository\FileRepository;
use App\Service\File\CloudFileState;
use App\Service\File\CloudFileStatusCache;
use App\Service\File\FileFailure;
use App\Service\File\FileUploadService;
use App\Service\File\ReaderOutage;
use App\Service\File\UploadRefusal;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Makes one file of a "Keep searchable" watch searchable: its text is read and
 * its vectors are made, and only then the file counts as done.
 *
 * One cloud file is one file in Synaplan, whatever version it has. Two
 * versions are therefore read one after the other, and the one that is no
 * longer the current version is left out.
 *
 * A file without text is a final answer. A reader or a vector store that is
 * down is not: the file is tried again, and says that it failed only after
 * the last try.
 *
 * The rest of a large file is indexed in the background. The file then stays
 * in the queue and is looked at again until that has ended.
 */
final readonly class WatchedFileReading
{
    private const BUSY_MILLISECONDS = 30000;
    /** Nothing was wrong with the file itself, so another try can help. */
    private const WORTH_ANOTHER_TRY = [FileFailure::INTERRUPTED, FileFailure::NOT_SAVED];

    public function __construct(
        private CloudWatchItemRepository $items,
        private CloudWatchRepository $watches,
        private FileRepository $files,
        private FileUploadService $uploads,
        private VectorStorageFacade $vectors,
        private CloudFileStatusCache $states,
        private EntityManagerInterface $entityManager,
        private WatchLocks $locks,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function read(int $itemId, int $now, int $attempt = 1): void
    {
        $fileId = $this->items->find($itemId)?->getFileId();
        if (null === $fileId) {
            $item = $this->items->take($itemId, $now, $attempt);
            $item?->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_GONE);
            $this->entityManager->flush();

            return;
        }
        $lock = $this->locks->ofFile($fileId);
        if (!$lock->acquire()) {
            if ($this->items->keepInQueue($itemId, $attempt)) {
                $this->bus->dispatch(new ReadWatchedFile($itemId, $attempt), [new DelayStamp(self::BUSY_MILLISECONDS)]);
            }

            return;
        }
        try {
            $next = $this->readLocked($itemId, $fileId, $now, $attempt);
        } catch (\Throwable $error) {
            $this->logger->warning('A watched file could not be read', ['item_id' => $itemId, 'attempt' => $attempt, 'error' => $error->getMessage()]);
            $next = $attempt + 1;
        } finally {
            $lock->release();
        }
        if (null !== $next && $next <= WatchTry::GIVE_UP && $this->items->putBack($itemId, new WatchTry($next))) {
            $pause = $next === $attempt ? self::BUSY_MILLISECONDS : 1000 * WatchTry::pauseAfter($attempt);
            $this->bus->dispatch(new ReadWatchedFile($itemId, $next), [new DelayStamp($pause)]);
        }
    }

    /** @return int|null the try that comes next, the same one to look again, or null when the file is through */
    private function readLocked(int $itemId, int $fileId, int $now, int $attempt): ?int
    {
        $item = $this->items->take($itemId, $now, $attempt);
        if (!$item instanceof CloudWatchItem) {
            return null;
        }
        $watch = $this->watches->find($item->getWatchId());
        $file = $this->files->find($fileId);
        $user = $watch instanceof CloudWatch ? $this->entityManager->find(User::class, $watch->getOwnerId()) : null;
        if (!$watch instanceof CloudWatch || !$user instanceof User || !$file instanceof File) {
            $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_GONE);
            $this->entityManager->flush();

            return null;
        }
        $this->entityManager->refresh($file);
        $next = null;
        if (CloudWatch::STATE_ACTIVE !== $watch->getState()) {
            // Paused since the hand-over: the file waits for its watch.
            $item->mark(CloudWatchItem::STATE_WAITING, null);
        } elseif (!$this->isCurrent($file, $item)) {
            $item->mark(CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_GONE);
        } elseif (FileIndexingRow::STATUS === $file->getStatus()) {
            $next = $attempt;
        } elseif ($attempt > WatchTry::LAST && !$this->isSearchable($file, $item)) {
            $file->setStatus('error');
            $file->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::NOT_SAVED);
            $this->end($watch, $item, CloudWatchItem::REASON_NOT_READ);
        } else {
            $next = $this->index($watch, $item, $file, $user, $attempt) ? $attempt + 1 : null;
        }
        $this->entityManager->flush();
        $this->states->bumpUser($watch->getOwnerId());

        return $next;
    }

    /** @return bool whether the file has to be tried again */
    private function index(CloudWatch $watch, CloudWatchItem $item, File $file, User $user, int $attempt): bool
    {
        // Another watch may have had this version read, or this one before its worker ended.
        if (!$this->isSearchable($file, $item)) {
            // The first try starts from nothing. A later one keeps the text the
            // one before it got, so an outage of the vectors costs no second reading.
            $this->startOver($file, $attempt > 1);
            $result = $this->uploads->processFile($file, $user, null, $item->getVersion());
            $this->entityManager->refresh($file);
            if (!$this->isCurrent($file, $item)) {
                $item->mark(CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_GONE);
                $this->makeWayFor($file, $user);

                return false;
            }
            if (true !== $result['success']) {
                return $this->notRead($watch, $item, $file, UploadRefusal::RATE === ($result['code'] ?? null), true === ($result[ReaderOutage::KEY] ?? false));
            }
            if (FileIndexingRow::STATUS === $file->getStatus()) {
                // The next try finds it done, still at it, or failed.
                return true;
            }
        }
        $this->end($watch, $item, null);

        return false;
    }

    /**
     * A newer version came in while the one before was read. What was read of
     * that one must not stay among its vectors. The newer one is read next;
     * when it was already, nobody would do it again, so it is done here.
     */
    private function makeWayFor(File $newer, User $user): void
    {
        if (in_array($newer->getStatus(), ['extracting', FileIndexingRow::STATUS], true)) {
            // The person has it read right now. Without its first vectors it would have holes.
            return;
        }
        $version = $newer->getSourceEtag() ?? '';
        $wasRead = CloudFileState::SEARCHABLE === CloudFileState::of($newer, $version);
        $this->startOver($newer, false);
        if (!$wasRead) {
            return;
        }
        $result = $this->uploads->processFile($newer, $user, null, $version);
        $this->entityManager->refresh($newer);
        if (true !== $result['success'] && $version === $newer->getSourceEtag() && File::VECTOR_STATE_FAILED !== $newer->getVectorState()) {
            // It shows as failed, and the person can have it read again.
            $newer->setVectorState(File::VECTOR_STATE_FAILED, FileFailure::INTERRUPTED);
        }
    }

    /** Text and vectors of what was read before must not mix with what is read next. */
    private function startOver(File $file, bool $keepText): void
    {
        $hasText = $keepText && '' !== trim($file->getFileText());
        if (!$hasText) {
            $file->setFileText('');
        }
        $file->setStatus($hasText ? 'extracted' : 'uploaded');
        $file->setVectorState(File::VECTOR_STATE_PENDING);
        $this->entityManager->flush();
        $this->vectors->deleteByFile($file->getUserId(), (int) $file->getId());
    }

    /** @return bool whether the file has to be tried again */
    private function notRead(CloudWatch $watch, CloudWatchItem $item, File $file, bool $limitUsedUp, bool $readerDown): bool
    {
        if ($limitUsedUp) {
            // The person's own limit for reading files: tried again later.
            $item->mark(CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING);
            $this->entityManager->flush();
            $this->watches->tally((int) $watch->getId(), 'waiting');

            return false;
        }
        if ($readerDown || File::VECTOR_STATE_FAILED !== $file->getVectorState() || in_array($file->getFailure(), self::WORTH_ANOTHER_TRY, true)) {
            // This says nothing about the file yet, so it does not show as failed.
            $file->setStatus('' === trim($file->getFileText()) ? 'uploaded' : 'extracted');
            $file->setVectorState(File::VECTOR_STATE_PENDING);

            return true;
        }
        $this->end($watch, $item, FileFailure::TOO_MUCH_TEXT === $file->getFailure() ? CloudWatchItem::REASON_NOT_READ : CloudWatchItem::REASON_NO_TEXT);

        return false;
    }

    /** The file is done, or it failed for this reason. */
    private function end(CloudWatch $watch, CloudWatchItem $item, ?string $failure): void
    {
        $item->mark(null === $failure ? CloudWatchItem::STATE_DONE : CloudWatchItem::STATE_FAILED, $failure);
        $this->entityManager->flush();
        $this->watches->tally((int) $watch->getId(), null === $failure ? 'done' : 'failed');
    }

    private function isSearchable(File $file, CloudWatchItem $item): bool
    {
        return CloudFileState::SEARCHABLE === CloudFileState::of($file, $item->getVersion());
    }

    private function isCurrent(File $file, CloudWatchItem $item): bool
    {
        return $file->getSourceEtag() === $item->getVersion();
    }
}
