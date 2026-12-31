<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\CloudWatch;
use App\Entity\File;
use App\Entity\PlatformInstance;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\CloudWatchItemRepository;
use App\Repository\FileRepository;
use App\Service\File\CloudFileState;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\UploadOptions;
use App\Service\File\UploadRefusal;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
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
        private CloudWatchItemRepository $items,
        private VectorStorageFacade $vectors,
    ) {
    }

    /**
     * The file, when this version is searchable already. One that is in
     * another knowledge folder moves into the folder of this watch with its
     * vectors: its content did not change, so it is not read again.
     */
    public function searchableAlready(CloudWatch $watch, User $user, PlatformInstance $instance, string $sourceId, string $version): ?File
    {
        $lock = $this->locks->ofCloudFile((int) $user->getId(), $instance->getInstanceId(), $sourceId);
        $lock->acquire(true);
        try {
            $file = $this->current($user, $instance, $sourceId);
            if (CloudFileState::SEARCHABLE !== CloudFileState::of($file, $version) || !$file instanceof File) {
                return null;
            }
            $folder = self::folderFor($watch, $file);
            if (null !== $folder && $folder !== $file->getGroupKey()) {
                $this->vectors->updateGroupKey((int) $user->getId(), (int) $file->getId(), $folder);
                $this->files->updateGroupKey($file, $folder);
            }

            return $file;
        } finally {
            $lock->release();
        }
    }

    /**
     * The folder of the watch, or null when the file stays where it is: into a
     * project, and out of one, a file goes through the project only.
     */
    private static function folderFor(CloudWatch $watch, ?File $current): ?string
    {
        $folder = $watch->getGroupKey();

        return Project::isGroupKey($folder ?? '') || Project::isGroupKey($current?->getGroupKey() ?? '') ? null : $folder;
    }

    /** The file this cloud file already is in Synaplan, as it is stored now. */
    private function current(User $user, PlatformInstance $instance, string $sourceId): ?File
    {
        $file = $this->files->findForOverwrite((int) $user->getId(), $instance->getClient(), $sourceId, null, null, $instance->getInstanceId());
        if ($file instanceof File) {
            $this->entityManager->refresh($file);
        }

        return $file;
    }

    /** A new version takes the place of the one before, so only what it adds needs room. */
    private function requireRoom(User $user, int $size, ?File $replaced): void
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
     *
     * @param list<int> $ownWatchIds the person's watches that keep files of this cloud searchable: they share this file
     *
     * @return int|null null when a newer version came before this one
     */
    public function searchable(CloudWatch $watch, User $user, PlatformInstance $instance, UploadedFile $upload, string $sourceId, string $version, string $name, string $path, array $ownWatchIds): ?int
    {
        $lock = $this->locks->ofCloudFile((int) $user->getId(), $instance->getInstanceId(), $sourceId);
        $lock->acquire(true);
        try {
            // Looked up under the lock: another watch may just have stored a version.
            $current = $this->current($user, $instance, $sourceId);
            if ($current instanceof File && $this->items->cameBefore($ownWatchIds, $sourceId, $version, $current->getSourceEtag() ?? '')) {
                return null;
            }
            $this->requireRoom($user, (int) $upload->getSize(), $current);

            return $this->replace(self::folderFor($watch, $current), $user, $instance, $upload, $sourceId, $version, $name, $path);
        } finally {
            $lock->release();
        }
    }

    private function replace(?string $folder, User $user, PlatformInstance $instance, UploadedFile $upload, string $sourceId, string $version, string $name, string $path): int
    {
        $answer = $this->uploads->uploadBatch([$upload], $user, $folder, FileUploadService::STORE_FOR_WORKER, new UploadOptions(
            source: $instance->getClient(),
            originalName: mb_substr('' !== $path ? $path : $name, 0, 255),
            sourceId: $sourceId,
            sourceEtag: $version,
            overwrite: true,
            sourceInstance: $instance->getInstanceId(),
            keepSynced: true,
        ));
        $refused = $answer['errors'][0] ?? null;
        if (null !== $refused) {
            throw match ($refused['code']) {
                UploadRefusal::STORAGE_FULL => new CloudWatchException(409, $refused['error'], 'storage_quota'),
                // Nothing is wrong with the file: the cloud sends it again.
                UploadRefusal::FAILED => new CloudWatchException(503, $refused['error']),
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
        $this->requireRoom($user, (int) $upload->getSize(), null);
        $stored = $this->storage->storeUploadedFile($upload, (int) $user->getId());
        if (true !== $stored['success']) {
            // Without a reason that is about the file, the cloud sends it again.
            throw new CloudWatchException(UploadRefusal::FAILED === ($stored['code'] ?? UploadRefusal::FAILED) ? 503 : 400, is_string($stored['error']) ? $stored['error'] : 'The file could not be stored.');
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
