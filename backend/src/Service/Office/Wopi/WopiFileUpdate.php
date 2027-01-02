<?php

declare(strict_types=1);

namespace App\Service\Office\Wopi;

use App\Entity\File;
use App\Entity\User;
use App\Model\EditedFileMark;
use App\Model\FileIndexingRow;
use App\Service\File\CloudFileVersion;
use App\Service\File\FileBefore;
use App\Service\File\FileFailure;
use App\Service\File\FileHelper;
use App\Service\File\FileStorageService;
use App\Service\File\Office\DocumentExportService;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\File\Office\EditedFileMarks;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;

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
    private const BEING_READ = 'extracting';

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
     * Which version the stored bytes are, so the editor can tell whether
     * somebody else changed them ({@see WopiTimestamp}). The row of the file
     * does not say it: a chat that uses the file, or reading its text, changes
     * that as well.
     */
    public function version(File $file): ?string
    {
        $absolute = $this->absolutePath($file);
        // Opened, not looked up: a node of a cluster may still know the time of the save before.
        $handle = null === $absolute || !is_file($absolute) ? false : @fopen($absolute, 'rb');
        if (false === $handle) {
            return null;
        }
        $stat = fstat($handle);
        $hash = hash_init('xxh64');
        hash_update_stream($hash, $handle);
        fclose($handle);

        return false === $stat ? null : WopiTimestamp::format($stat['mtime'], hash_final($hash));
    }

    /** As {@see version()}, without reading the file: it can be a film. */
    public function stampOf(File $file): ?string
    {
        $absolute = $this->absolutePath($file);

        return null === $absolute ? null : FileHelper::versionStamp($absolute);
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
        self::withoutText($file);
        $this->em->flush();
    }

    /** Its bytes are replaced. What the row says of the text and the index is about the version before. */
    public static function outdate(File $file): void
    {
        $readSince = self::isBeingRead($file) ? $file->getUpdatedAt() : null;
        self::withoutText($file);
        if (null !== $readSince) {
            // Whoever reads the version before stores its text yet. The new one is read after that, or when it has taken too long.
            $file->setStatus(self::BEING_READ)->setUpdatedAt($readSince);
        }
    }

    private static function withoutText(File $file): void
    {
        $hasEntries = self::hasEntries($file) && !self::isBeingIndexed($file);
        if (self::isBeingIndexed($file)) {
            $file->setChunkCount(0);
        }
        $file->setFileText('');
        $file->setStatus(self::SAVED);
        $file->setVectorState($hasEntries ? File::VECTOR_STATE_STALE : File::VECTOR_STATE_NONE);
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
        $path = $file->getFilePath();
        $before = null;
        try {
            // A newer version from a cloud takes only the lock of the row: it comes before this or after it, never in between.
            // A file that follows a cloud since the editor was opened would lose this with the next version from there.
            $mark = CloudFileVersion::locked($this->em, $file, function () use ($file, $path, $bytes, &$before): EditedFileMark|WopiHttpResult {
                return $path === $file->getFilePath() && !CloudFileVersion::isFollowing($file)
                    ? $this->write($file, $bytes, $before)
                    : new WopiHttpResult(Response::HTTP_CONFLICT, ['COOLStatusCode' => WopiDocumentService::CONFLICT_CODE]);
            });
        } catch (EntityNotFoundException) {
            return new WopiHttpResult(Response::HTTP_NOT_FOUND, ['error' => 'File not found']);
        } catch (\Throwable $e) {
            // The row says nothing of the new version, so it must not be there. The editor still has it, and is told.
            $kept = null === $before || $before->restore() ? null : $before->kept;
            $this->logger->log(null === $kept ? LogLevel::ERROR : LogLevel::CRITICAL, 'WOPI PutFile could not record the new version', ['file_id' => $fileId, 'user_id' => $userId, 'kept' => $kept, 'error' => $e->getMessage()]);

            return self::notSaved();
        }
        $before?->drop();
        if ($mark instanceof WopiHttpResult) {
            $this->logger->warning('WOPI PutFile did not write', ['file_id' => $fileId, 'user_id' => $userId, 'status' => $mark->status]);

            return $mark;
        }

        $this->invalidateExportCache($file);
        $this->askForThumbnail($file);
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

    /** @param-out FileBefore|null $previous */
    private function write(File $file, string $bytes, ?FileBefore &$previous): EditedFileMark|WopiHttpResult
    {
        $absolute = $this->absolutePath($file);
        if (null === $absolute) {
            return new WopiHttpResult(Response::HTTP_NOT_FOUND, ['error' => 'File not found']);
        }
        $before = $this->marks->of($file->getFilePath());
        $mark = new EditedFileMark(
            EditedFileMark::newRevision(),
            true === $before?->isSearchable || self::isSearchable($file),
            true === $before?->isAwaited,
        );
        $previous = FileBefore::keep($absolute);
        // The mark comes first: whatever breaks off after it, the file is read again.
        if (!$this->marks->set($file->getFilePath(), $mark) || !FileHelper::replaceFile($absolute, $bytes)) {
            return self::notSaved();
        }

        self::outdate($file);
        $file->setFileSize(strlen($bytes));
        CloudFileVersion::detach($file);
        $this->dropThumbnail($file);

        return $mark;
    }

    private static function notSaved(): WopiHttpResult
    {
        return new WopiHttpResult(Response::HTTP_INTERNAL_SERVER_ERROR, ['error' => 'The file could not be saved.']);
    }

    /** Somebody reads the file at this moment, for a chat or to make it searchable. A process that died says so no longer. */
    public static function isBeingRead(File $file): bool
    {
        return self::BEING_READ === $file->getStatus() && $file->getUpdatedAt() > time() - WopiLockStore::READING_SECONDS;
    }

    /**
     * Whether the search finds the file, or is about to. `stale` alone does not
     * say it: a copy nobody made searchable is that, too, once its source changed.
     * One that was read and is not in the index for a reason should be there: it
     * had no text, or the index did not take it. A document that waits for its
     * first text stays one when a chat it was attached to changed its status.
     */
    public static function isSearchable(File $file): bool
    {
        return self::hasEntries($file) || self::isBeingIndexed($file) || FileFailure::isEmptyDocument($file)
            || ('extracted' === $file->getStatus() && File::VECTOR_STATE_FAILED === $file->getVectorState());
    }

    private static function hasEntries(File $file): bool
    {
        return $file->getChunkCount() > 0 || File::VECTOR_STATE_VECTORIZED === $file->getVectorState();
    }

    /** The document is saved. Without a preview the lists show an icon, and the next save asks again. */
    private function askForThumbnail(File $file): void
    {
        try {
            $this->thumbnails->dispatchIfNeeded($file);
        } catch (MessengerException $e) {
            $this->logger->warning('The queue did not take the preview of a file changed in the office editor', ['file_id' => $file->getId(), 'error' => $e->getMessage()]);
        }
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
