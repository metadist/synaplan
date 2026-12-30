<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\File;
use App\Entity\User;
use App\Message\ReadWatchedFile;
use App\Repository\CloudWatchItemRepository;
use App\Repository\CloudWatchRepository;
use App\Repository\FileRepository;
use App\Repository\UserRepository;
use App\Service\File\CloudFileState;
use App\Service\File\CloudFileStatusCache;
use App\Service\File\FileUploadService;
use App\Service\File\UploadRefusal;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Makes one file of a "Keep searchable" watch searchable: its text is read and
 * its vectors are made, and only then the file counts as done.
 *
 * One cloud file is one file in Synaplan, whatever version it has. Two
 * versions are therefore read one after the other, and the one that is no
 * longer the current version is left out.
 */
final readonly class WatchedFileReading
{
    private const LOCK_PREFIX = 'watched-file-read-';
    private const LOCK_SECONDS = 1800;
    private const RETRY_MILLISECONDS = 30000;

    public function __construct(
        private CloudWatchItemRepository $items,
        private CloudWatchRepository $watches,
        private FileRepository $files,
        private UserRepository $users,
        private FileUploadService $uploads,
        private VectorStorageFacade $vectors,
        private CloudFileStatusCache $states,
        private EntityManagerInterface $entityManager,
        private LockFactory $locks,
        private MessageBusInterface $bus,
    ) {
    }

    public function read(int $itemId, int $now): void
    {
        $fileId = $this->items->find($itemId)?->getFileId();
        if (null === $fileId) {
            $this->finish($itemId, $now, CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_GONE);

            return;
        }
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$fileId, self::LOCK_SECONDS);
        if (!$lock->acquire()) {
            $this->bus->dispatch(new ReadWatchedFile($itemId), [new DelayStamp(self::RETRY_MILLISECONDS)]);

            return;
        }
        try {
            $this->readLocked($itemId, $fileId, $now);
        } finally {
            $lock->release();
        }
    }

    private function readLocked(int $itemId, int $fileId, int $now): void
    {
        $item = $this->items->take($itemId, $now);
        if (!$item instanceof CloudWatchItem) {
            return;
        }
        $watch = $this->watches->find($item->getWatchId());
        $file = $this->files->find($fileId);
        $user = $watch instanceof CloudWatch ? $this->users->find($watch->getOwnerId()) : null;
        if (!$watch instanceof CloudWatch || !$user instanceof User || !$file instanceof File) {
            $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_GONE);
            $this->entityManager->flush();

            return;
        }
        $this->entityManager->refresh($file);
        if (CloudWatch::STATE_ACTIVE !== $watch->getState()) {
            // Paused since the hand-over: the file waits for its watch.
            $item->mark(CloudWatchItem::STATE_WAITING, null);
        } elseif (!$this->isCurrent($file, $item)) {
            $item->mark(CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_GONE);
        } else {
            $this->index($watch, $item, $file, $user);
        }
        $this->entityManager->flush();
        $this->states->bumpUser($watch->getOwnerId());
    }

    private function index(CloudWatch $watch, CloudWatchItem $item, File $file, User $user): void
    {
        if (CloudFileState::SEARCHABLE !== CloudFileState::of($file, $item->getVersion())) {
            // Text and vectors of the version before must not mix with this one.
            $this->vectors->deleteByFile($file->getUserId(), (int) $file->getId());
            $file->setStatus('uploaded');
            $file->setFileText('');
            $this->entityManager->flush();

            $result = $this->uploads->processFile($file, $user);
            $this->entityManager->refresh($file);
            if (!$this->isCurrent($file, $item)) {
                // A newer version came in while this one was read. It is read next.
                $item->mark(CloudWatchItem::STATE_SKIPPED, CloudWatchItem::REASON_GONE);

                return;
            }
            if (true !== $result['success']) {
                $this->notRead($watch, $item, UploadRefusal::RATE === ($result['code'] ?? null));

                return;
            }
        }
        $item->mark(CloudWatchItem::STATE_DONE, null);
        $watch->addCount('done');
    }

    private function notRead(CloudWatch $watch, CloudWatchItem $item, bool $limitUsedUp): void
    {
        if ($limitUsedUp) {
            // The person's own limit for reading files: tried again later.
            $item->mark(CloudWatchItem::STATE_WAITING, CloudWatchItem::REASON_LIMIT_WAITING);
            $watch->addCount('waiting');

            return;
        }
        $item->mark(CloudWatchItem::STATE_FAILED, CloudWatchItem::REASON_NO_TEXT);
        $watch->addCount('failed');
    }

    private function finish(int $itemId, int $now, string $state, string $reason): void
    {
        $item = $this->items->take($itemId, $now);
        if ($item instanceof CloudWatchItem) {
            $item->mark($state, $reason);
            $this->entityManager->flush();
        }
    }

    private function isCurrent(File $file, CloudWatchItem $item): bool
    {
        return $file->getSourceEtag() === $item->getVersion();
    }
}
