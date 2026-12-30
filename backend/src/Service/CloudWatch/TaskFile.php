<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\CloudWatchItem;
use App\Entity\File;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Service\File\FileReadingLimit;
use App\Service\File\FileStorageService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The working copy a task runs on: whether it can be used, and how long it stays.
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
        private RateLimitService $rates,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** The copy, or null when nothing of its content is left. */
    public function of(CloudWatchItem $item): ?File
    {
        $file = null !== $item->getFileId() ? $this->files->find($item->getFileId()) : null;

        return $file instanceof File && ($this->hasText($file) || $this->storage->fileExists($file->getFilePath())) ? $file : null;
    }

    /** The run reads the file, so it needs room in its owner's limit for reading files. */
    public function mayBeRead(File $file, CloudWatch $watch): bool
    {
        $owner = $this->entityManager->find(User::class, $watch->getOwnerId());

        return $this->hasText($file) || !$owner instanceof User || null === FileReadingLimit::refusal($this->rates, $owner);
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
