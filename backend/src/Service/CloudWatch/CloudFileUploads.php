<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Entity\User;
use App\Service\File\FileUploadService;
use App\Service\File\UploadOptions;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Uploads by a person or by an app. One that names a cloud file and takes the
 * place of the version before waits for a watch that stores the same file,
 * and a watch waits for it: otherwise both find no file yet, and one cloud
 * file becomes two in Synaplan.
 */
final readonly class CloudFileUploads
{
    public function __construct(private FileUploadService $uploads, private WatchLocks $locks)
    {
    }

    /**
     * @param UploadedFile[] $files
     *
     * @return array{success: bool, files: array<mixed>, errors: list<array{filename: string, error: string, code: string, resetAt?: int}>, total_time_ms: int, process_level: string}
     */
    public function upload(array $files, User $user, ?string $groupKey, string $processLevel, UploadOptions $options): array
    {
        if (!$options->overwrite || null === $options->sourceId || null === $options->sourceInstance) {
            return $this->uploads->uploadBatch($files, $user, $groupKey, $processLevel, $options);
        }
        $lock = $this->locks->ofCloudFile((int) $user->getId(), $options->sourceInstance, $options->sourceId);
        $lock->acquire(true);
        try {
            return $this->uploads->uploadBatch($files, $user, $groupKey, $processLevel, $options);
        } finally {
            $lock->release();
        }
    }
}
