<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\File;
use App\Entity\PlatformInstance;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\UploadOptions;
use App\Service\File\UploadRefusal;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Where the content of a watched file goes: into the knowledge folder of the
 * watch, or into a working copy for its task.
 */
final readonly class WatchedFileStore
{
    public function __construct(
        private FileUploadService $uploads,
        private FileStorageService $storage,
        private FileRepository $files,
        private StorageQuotaService $quota,
        private WatchLocks $locks,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** The file this cloud file already is in Synaplan. */
    public function current(User $user, PlatformInstance $instance, string $sourceId): ?File
    {
        return $this->files->findForOverwrite((int) $user->getId(), $instance->getClient(), $sourceId, null, null, $instance->getInstanceId());
    }

    /** A new version takes the place of the one before, so only what it adds needs room. */
    public function requireRoom(User $user, int $size, ?File $replaced): void
    {
        try {
            $this->quota->checkStorageLimit($user, $size, $replaced?->getFileSize() ?? 0);
        } catch (\RuntimeException $e) {
            throw new CloudWatchException(409, $e->getMessage(), 'storage_quota');
        }
    }

    /**
     * One cloud file is one file in Synaplan: a new version takes the place of
     * the one before, also when the person made that one searchable by hand.
     * The worker reads it once it has settled, and waits there when the
     * person's limit for reading files is used up.
     */
    public function searchable(CloudWatch $watch, User $user, PlatformInstance $instance, UploadedFile $upload, string $sourceId, string $version, string $name, string $path): int
    {
        $lock = $this->locks->ofCloudFile((int) $user->getId(), $instance->getInstanceId(), $sourceId);
        $lock->acquire(true);
        try {
            $answer = $this->uploads->uploadBatch([$upload], $user, $watch->getGroupKey(), FileUploadService::STORE_FOR_WORKER, new UploadOptions(
                source: $instance->getClient(),
                originalName: mb_substr('' !== $path ? $path : $name, 0, 255),
                sourceId: $sourceId,
                sourceEtag: $version,
                overwrite: true,
                sourceInstance: $instance->getInstanceId(),
                keepSynced: true,
            ));
        } finally {
            $lock->release();
        }
        $refused = $answer['errors'][0] ?? null;
        if (null !== $refused) {
            throw match ($refused['code']) {
                UploadRefusal::STORAGE_FULL => new CloudWatchException(409, $refused['error'], 'storage_quota'),
                default => new CloudWatchException(400, $refused['error']),
            };
        }
        $file = $this->files->find((int) $answer['files'][0]['id']);
        if (!$file instanceof File) {
            throw new CloudWatchException(400, 'The file could not be stored.');
        }
        $file->setFileName($name);
        $file->setVectorState(File::VECTOR_STATE_PENDING);
        $this->entityManager->flush();

        return (int) $file->getId();
    }

    /** The copy a task works on. It is in no list, and goes some time after its run. */
    public function workingCopy(User $user, PlatformInstance $instance, UploadedFile $upload, string $sourceId, string $version, string $name): int
    {
        $stored = $this->storage->storeUploadedFile($upload, (int) $user->getId());
        if (true !== $stored['success']) {
            throw new CloudWatchException(400, is_string($stored['error']) ? $stored['error'] : 'The file could not be stored.');
        }
        $file = new File();
        $file->setUserId((int) $user->getId());
        $file->setFilePath($stored['path']);
        $file->setFileName($name);
        $file->setFileSize($stored['size']);
        $file->setFileMime($stored['mime']);
        $file->setFileType((string) ($stored['extension'] ?? pathinfo($name, PATHINFO_EXTENSION)));
        $file->setStatus('uploaded');
        $file->setSource($instance->getClient());
        $file->setSourceId($sourceId);
        $file->setSourceInstance($instance->getInstanceId());
        $file->setSourceEtag($version);
        $file->setEphemeral(true);
        $file->setExpiresAt(time() + TaskFile::HOLD_SECONDS);
        $file->setVectorState(File::VECTOR_STATE_NOT_APPLICABLE);
        $this->entityManager->persist($file);
        $this->entityManager->flush();

        return (int) $file->getId();
    }

    /** A newer version came before this one was handed on: its working copy is not needed any more. */
    public function dropWorkingCopy(?int $fileId): void
    {
        $file = null !== $fileId ? $this->files->find($fileId) : null;
        if ($file instanceof File && $file->isEphemeral()) {
            $file->setExpiresAt(time());
        }
    }
}
