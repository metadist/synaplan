<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Entity\User;
use App\Model\EditedFileMark;
use App\Model\FileIndexingRow;
use App\Service\File\FileHelper;
use App\Service\File\FileStorageService;
use App\Service\File\Office\DocumentExportService;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\Office\EditedFileMarks;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The bytes and the records a WOPI save has to leave behind.
 *
 * The previous document revision is left in place. Its binary hash then no
 * longer matches, so the next chat edit re-imports the file. Collabora saves
 * while people type, so the text is read again when the last one closes the
 * editor ({@see EditedFileReader}). Until then the knowledge search finds the
 * file with what it said before.
 */
final readonly class WopiFileUpdate
{
    private const SAVED = 'uploaded';

    public function __construct(
        private EntityManagerInterface $em,
        private DocumentThumbnailDispatcher $thumbnails,
        private StorageQuotaService $quota,
        private EditedFileMarks $marks,
        private EditedFileQueue $queue,
        private LoggerInterface $logger,
        private string $uploadDir,
    ) {
    }

    /**
     * When the stored bytes were written, so the editor can tell whether
     * somebody else changed them. The row of the file does not say it: a chat
     * that uses the file, or reading its text, changes that as well.
     */
    public function version(File $file): ?int
    {
        $absolute = $this->absolutePath($file);
        // Opened, not looked up: a node of a cluster may still know the time of the save before.
        $handle = null === $absolute || !is_file($absolute) ? false : @fopen($absolute, 'rb');
        $stat = false === $handle ? false : fstat($handle);
        if (false !== $handle) {
            fclose($handle);
        }

        return false === $stat ? null : $stat['mtime'];
    }

    /** The last one has closed the document. */
    public function onClosed(File $file): void
    {
        if (null !== $this->marks->of($file->getFilePath())) {
            $this->queue->now((int) $file->getId());
        }
    }

    /**
     * What was read from the file is about another version now. The knowledge
     * search keeps its entries until those of the new one are there. A run
     * that was still making them ends with this, and takes them along.
     */
    public function forgetText(File $file): void
    {
        $hasEntries = self::hasEntries($file);
        if (self::isBeingIndexed($file)) {
            $file->setChunkCount(0);
        }
        $file->setFileText('');
        $file->setStatus(self::SAVED);
        $file->setVectorState($hasEntries ? File::VECTOR_STATE_STALE : File::VECTOR_STATE_NONE);
        $this->em->flush();
    }

    public function refresh(File $file): bool
    {
        try {
            $this->em->refresh($file);
        } catch (EntityNotFoundException $e) {
            $this->logger->warning('WOPI save could not reload the file', [
                'file_id' => $file->getId(),
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    public function rejection(User $user, int $newSize, int $oldSize): ?WopiHttpResult
    {
        if ($newSize > FileStorageService::getMaxFileSize()) {
            return new WopiHttpResult(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, [
                'error' => 'This file is larger than the 128 MB limit.',
            ]);
        }
        $extra = max(0, $newSize - $oldSize);
        if ($extra > $this->quota->getRemainingStorage($user)) {
            return new WopiHttpResult(Response::HTTP_INSUFFICIENT_STORAGE, [
                'error' => 'There is not enough storage left for this save.',
            ]);
        }

        return null;
    }

    public function store(File $file, string $bytes, int $fileId, int $userId): ?WopiHttpResult
    {
        $absolute = $this->absolutePath($file);
        if (null === $absolute) {
            return new WopiHttpResult(Response::HTTP_NOT_FOUND, ['error' => 'File not found']);
        }
        $before = $this->marks->of($file->getFilePath());
        $mark = new EditedFileMark(
            bin2hex(random_bytes(8)),
            true === $before?->isSearchable || self::hasEntries($file) || self::isBeingIndexed($file),
            true === $before?->isAwaited,
        );
        // Two saves in the same second are two versions.
        $version = max(time(), ($this->version($file) ?? 0) + 1);
        // The mark comes first: whatever breaks off after it, the file is read again.
        if (!$this->marks->set($file->getFilePath(), $mark) || !$this->writeAtomically($absolute, $bytes, $version)) {
            $this->logger->error('WOPI PutFile failed to write', ['file_id' => $fileId, 'user_id' => $userId]);

            return new WopiHttpResult(Response::HTTP_INTERNAL_SERVER_ERROR, [
                'error' => 'The file could not be saved.',
            ]);
        }

        $file->setFileSize(strlen($bytes));
        $this->dropThumbnail($file);
        $this->forgetText($file);
        $this->invalidateExportCache($file);
        $this->thumbnails->dispatchIfNeeded($file);
        if (!$mark->isAwaited && $this->queue->whenAbandoned($fileId)) {
            $this->marks->set($file->getFilePath(), new EditedFileMark($mark->revision, $mark->isSearchable, true));
        }
        $this->logger->info('WOPI PutFile', [
            'file_id' => $fileId,
            'user_id' => $userId,
            'bytes' => strlen($bytes),
        ]);

        return null;
    }

    /** That its source changed says nothing about it: a file nobody made searchable can be outdated, too. */
    private static function hasEntries(File $file): bool
    {
        return !self::isBeingIndexed($file)
            && ($file->getChunkCount() > 0 || in_array($file->getVectorState(), [File::VECTOR_STATE_VECTORIZED, File::VECTOR_STATE_STALE], true));
    }

    private static function isBeingIndexed(File $file): bool
    {
        return FileIndexingRow::STATUS === $file->getStatus() || File::VECTOR_STATE_PENDING === $file->getVectorState();
    }

    private function dropThumbnail(File $file): void
    {
        $relative = $file->getThumbPath();
        if (is_string($relative) && '' !== $relative) {
            $path = $this->uploadDir.'/'.ltrim($relative, '/');
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $file->setThumbPath(null);
    }

    private function absolutePath(File $file): ?string
    {
        $relative = $file->getFilePath();
        if ('' === $relative) {
            return null;
        }

        return $this->uploadDir.'/'.ltrim($relative, '/');
    }

    private function writeAtomically(string $absolute, string $bytes, int $version): bool
    {
        $directory = dirname($absolute);
        if (!is_dir($directory)) {
            return false;
        }
        $temporary = $absolute.'.wopi-'.bin2hex(random_bytes(4));
        $isWritten = strlen($bytes) === FileHelper::writeFile($temporary, $bytes);
        // A storage that does not take the time still has one that changes with the next second.
        @touch($temporary, $version);
        if (!$isWritten || !rename($temporary, $absolute)) {
            @unlink($temporary);

            return false;
        }
        FileHelper::setFilePermissions($absolute);

        return true;
    }

    private function invalidateExportCache(File $file): void
    {
        foreach (DocumentExportService::cachedRelativePaths($file->getFilePath()) as $relative) {
            $export = $this->uploadDir.'/'.ltrim($relative, '/');
            if (is_file($export)) {
                @unlink($export);
            }
        }
    }
}
