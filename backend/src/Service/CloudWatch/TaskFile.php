<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\File;
use App\Entity\User;
use App\Repository\CloudWatchItemRepository;
use App\Repository\FileRepository;
use App\Service\File\FileProcessor;
use App\Service\File\FileStorageService;
use App\Service\File\ReaderOutage;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The working copy a task runs on: whether it can be used, its text, and how
 * long it stays.
 */
final readonly class TaskFile
{
    /**
     * As long as the copy may still be needed: while it waits for its run, and
     * while the run waits for an approval, which can take 30 days.
     */
    public const HOLD_SECONDS = 5184000;
    /** After its run, so its chat can still open it. */
    public const KEEP_SECONDS = 604800;

    public function __construct(
        private FileRepository $files,
        private FileStorageService $storage,
        private ReadingSlots $slots,
        private EntityManagerInterface $entityManager,
        private CloudWatchItemRepository $items,
        private FileProcessor $reader,
        private LoggerInterface $logger,
        private RateLimitService $rates,
    ) {
    }

    /** The copy, or null when nothing of its content is left. */
    public function of(CloudWatchItem $item): ?File
    {
        $file = null !== $item->getFileId() ? $this->files->find($item->getFileId()) : null;

        return $file instanceof File && ($this->hasText($file) || $this->storage->fileExists($file->getFilePath())) ? $file : null;
    }

    /** The run reads the file, so it takes a place in its owner's limit for reading files. */
    public function mayBeRead(File $file, CloudWatch $watch): bool
    {
        $owner = $this->entityManager->find(User::class, $watch->getOwnerId());

        return $this->hasText($file) || !$owner instanceof User || $this->slots->take($owner, (int) $file->getId(), null);
    }

    /** Its run has counted the file, or there was none: the place is free. */
    public function readingEnded(CloudWatchItem $item, CloudWatch $watch): void
    {
        $owner = $this->entityManager->find(User::class, $watch->getOwnerId());
        if ($owner instanceof User && null !== $item->getFileId()) {
            $this->slots->release($owner, $item->getFileId(), null);
        }
    }

    /**
     * Reads the file for its run. The steps then find the text, or that there
     * is none, and nothing is read a second time.
     */
    public function read(File $file): TaskReading
    {
        if ($this->hasText($file)) {
            return TaskReading::Read;
        }
        try {
            [$text, $details] = $this->reader->extractText($file->getFilePath(), $file->getFileType(), $file->getUserId());
        } catch (\Throwable $error) {
            $this->logger->warning('The file of a watched task could not be read', ['file_id' => $file->getId(), 'error' => $error->getMessage()]);

            return TaskReading::NoReader;
        }
        if ('' === trim($text) && ReaderOutage::in($details)) {
            return TaskReading::NoReader;
        }
        if ('' === trim($text) && ReaderOutage::refused($details)) {
            return TaskReading::Unreadable;
        }
        $file->setFileText($text);
        $file->setStatus('extracted');
        $this->entityManager->flush();
        $this->count($file);

        return TaskReading::Read;
    }

    /** Counted once it is read, also when its run then fails. The run counts the same file only once with this. */
    private function count(File $file): void
    {
        $owner = $this->hasText($file) ? $this->entityManager->find(User::class, $file->getUserId()) : null;
        if (!$owner instanceof User) {
            return;
        }
        try {
            $this->rates->recordFileAnalysisOnce($owner, (int) $file->getId(), ['filename' => $file->getFileName(), 'source' => 'WEB', 'stage' => 'watched_task']);
        } catch (\Throwable $error) {
            $this->logger->warning('Reading a watched file was not counted', ['file_id' => $file->getId(), 'error' => $error->getMessage()]);
        }
    }

    /** Files still wait for their run, for example because their watch is paused: their copies stay. */
    public function holdForWaiting(int $now): void
    {
        $this->items->holdWorkingCopies($now + intdiv(self::HOLD_SECONDS, 2), $now + self::HOLD_SECONDS);
    }

    /** The file has had its run. It goes after a while, unless the run still waits for somebody. */
    public function release(File $file, bool $stillNeeded, int $now): void
    {
        if ($file->isEphemeral()) {
            $file->setExpiresAt($now + ($stillNeeded ? self::HOLD_SECONDS : self::KEEP_SECONDS));
        }
    }

    private function hasText(File $file): bool
    {
        return '' !== trim($file->getFileText());
    }
}
