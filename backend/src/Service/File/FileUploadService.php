<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Entity\User;
use App\Model\FileCategory;
use App\Model\FileIndexingRow;
use App\Repository\FileRepository;
use App\Service\File\Index\FileIndexer;
use App\Service\File\Index\IndexRequest;
use App\Service\File\Mail\MailFileIntake;
use App\Service\File\Mail\MailFilesConfig;
use App\Service\File\Office\DocumentThumbnailDispatcher;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use App\Service\Usage\StorageQuotaService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class FileUploadService
{
    /** Level for callers whose worker reads the file and keeps to the reading limit then. No request can name it. */
    public const string STORE_FOR_WORKER = 'store_for_worker';

    public function __construct(
        private FileStorageService $storageService,
        private FileProcessor $fileProcessor,
        private FileIndexer $indexer,
        private VectorStorageFacade $vectorStorageFacade,
        private StorageQuotaService $storageQuotaService,
        private RateLimitService $rateLimitService,
        private FileGroupSorter $groupSorter,
        private FileRepository $fileRepository,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private ?MailFileIntake $mailFiles = null,
        private ?DocumentThumbnailDispatcher $documentThumbnailDispatcher = null,
    ) {
    }

    /**
     * Process a batch of uploaded files through the pipeline.
     *
     * @param UploadedFile[] $uploadedFiles
     *
     * @return array{success: bool, files: array<mixed>, errors: list<array{filename: string, error: string, code: string, resetAt?: int}>, total_time_ms: int, process_level: string}
     */
    public function uploadBatch(array $uploadedFiles, User $user, ?string $groupKey, string $processLevel, ?UploadOptions $options = null): array
    {
        $options = ($options ?? new UploadOptions())->indexedBy(FileIndexer::deadline());
        $startTime = microtime(true);
        $results = [];
        $errors = [];

        foreach ($uploadedFiles as $uploadedFile) {
            $fileStartTime = microtime(true);

            try {
                $result = $this->processSingleUpload($uploadedFile, $user, $groupKey, $processLevel, $options);

                if ($result['success']) {
                    $result['processing_time_ms'] = (int) ((microtime(true) - $fileStartTime) * 1000);
                    $results[] = $result;
                } else {
                    $errors[] = $this->refused($uploadedFile, (string) $result['error'], $result['code'] ?? null, $result['resetAt'] ?? null);
                }
            } catch (\Throwable $e) {
                $this->logger->error('FileUploadService: File upload failed', [
                    'filename' => $uploadedFile->getClientOriginalName(),
                    'user_id' => $user->getId(),
                    'error' => $e->getMessage(),
                ]);

                // The exception can name a path or a query: only an administrator reads it.
                $errors[] = $this->refused($uploadedFile, FileHelper::withAdminDiagnostics('Upload failed', $user->isAdmin(), $e->getMessage()));
            }
        }

        return [
            'success' => 0 === count($errors),
            'files' => $results,
            'errors' => $errors,
            'total_time_ms' => (int) ((microtime(true) - $startTime) * 1000),
            'process_level' => $processLevel,
        ];
    }

    /**
     * A file the upload did not take, with the code that says why. The code
     * comes from where the file was refused, never from the sentence.
     *
     * @return array{filename: string, error: string, code: string, resetAt?: int}
     */
    private function refused(UploadedFile $uploadedFile, string $error, ?string $code = null, ?int $resetAt = null): array
    {
        $refused = ['filename' => $uploadedFile->getClientOriginalName(), 'error' => $error, 'code' => $code ?? UploadRefusal::FAILED];

        return null === $resetAt ? $refused : [...$refused, 'resetAt' => $resetAt];
    }

    /**
     * Pre-flight upload check.
     *
     * Validates rate limit, per-file size, file extension, and storage quota
     * BEFORE the client uploads the file body. Lets the UI show a deterministic
     * error instead of waiting for a slow/timing-out upload near quota.
     *
     * @return array{
     *   allowed: bool,
     *   reason?: 'rate_limit_exceeded'|'file_too_large'|'file_empty'|'extension_not_allowed'|'storage_exceeded',
     *   code?: string,
     *   message?: string,
     *   resetAt?: int,
     *   max_file_size: int,
     *   allowed_extensions: list<string>,
     *   remaining: int,
     *   used?: int,
     *   limit?: int
     * }
     */
    public function checkUpload(User $user, string $filename, int $fileSize): array
    {
        $maxFileSize = FileStorageService::getMaxFileSize();
        $allowedExtensions = $this->storageService->allowedExtensions();
        $remaining = $this->storageQuotaService->getRemainingStorage($user);

        $base = [
            'max_file_size' => $maxFileSize,
            'allowed_extensions' => $allowedExtensions,
            'remaining' => $remaining,
        ];

        $refusal = FileReadingLimit::refusal($this->rateLimitService, $user);
        if (null !== $refusal) {
            return array_merge($base, [
                'allowed' => false,
                'reason' => 'rate_limit_exceeded',
                'message' => $refusal['error'],
            ], array_intersect_key($refusal, ['used' => 1, 'limit' => 1, 'code' => 1, 'resetAt' => 1]));
        }

        if ($fileSize <= 0) {
            // Distinct reason from `file_too_large` so the frontend can
            // render an "empty file" copy that actually matches the
            // situation. The shared message hint about
            // Dropbox/iCloud/OneDrive lazy-loading covers the most
            // common cause for a zero-byte upload (the user picked a
            // cloud placeholder instead of the actual file).
            return array_merge($base, [
                'allowed' => false,
                'reason' => 'file_empty',
                'code' => UploadRefusal::EMPTY,
                'message' => 'File appears to be empty. If using Dropbox, iCloud, or OneDrive, please download the file locally first before uploading.',
            ]);
        }

        if ($fileSize > $maxFileSize) {
            return array_merge($base, [
                'allowed' => false,
                'reason' => 'file_too_large',
                'code' => UploadRefusal::TOO_LARGE,
                'message' => sprintf('File too large. Maximum size is %d MB.', (int) ($maxFileSize / 1024 / 1024)),
            ]);
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ('' === $extension || !in_array($extension, $allowedExtensions, true)) {
            return array_merge($base, [
                'allowed' => false,
                'reason' => 'extension_not_allowed',
                'code' => UploadRefusal::TYPE,
                'message' => 'File type not allowed. Allowed: '.implode(', ', $allowedExtensions),
            ]);
        }

        if ($fileSize > $remaining) {
            return array_merge($base, [
                'allowed' => false,
                'reason' => 'storage_exceeded',
                'code' => UploadRefusal::STORAGE_FULL,
                'message' => sprintf(
                    'Storage limit exceeded. You have %s remaining, but the file is %s. Upgrade your plan for more storage.',
                    $this->formatBytes($remaining),
                    $this->formatBytes($fileSize)
                ),
            ]);
        }

        return array_merge($base, ['allowed' => true]);
    }

    /**
     * Format bytes to human-readable text. Kept private and minimal.
     */
    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 2).' KB';
        }
        if ($bytes < 1024 * 1024 * 1024) {
            return round($bytes / (1024 * 1024), 2).' MB';
        }

        return round($bytes / (1024 * 1024 * 1024), 2).' GB';
    }

    /**
     * Process a single uploaded file: store, extract text, vectorize.
     *
     * @return array<string, mixed>
     */
    private function processSingleUpload(
        UploadedFile $uploadedFile,
        User $user,
        ?string $groupKey,
        string $processLevel,
        UploadOptions $options,
    ): array {
        $refusal = self::STORE_FOR_WORKER === $processLevel ? null : FileReadingLimit::refusal($this->rateLimitService, $user);
        if (null !== $refusal) {
            return ['success' => false, ...$refusal];
        }

        // Overwrite-in-place (CORE-4): when the caller asks to overwrite and the
        // same logical file already exists (matched by source identity, else by
        // group + original name), replace that row's content and keep its id so
        // the KB never accumulates duplicates of a synced source file.
        $existing = $options->overwrite
            ? $this->fileRepository->findForOverwrite($user->getId(), $options->source, $options->sourceId, $groupKey, $options->originalName, $options->sourceInstance)
            : null;

        // A file PHP did not take has no size to ask about: the checks of the file say why.
        $refusal = UPLOAD_ERR_OK === $uploadedFile->getError() ? $this->noRoom($user, $uploadedFile->getSize(), $existing?->getFileSize() ?? 0) : null;
        if (null !== $refusal) {
            return $refusal;
        }

        $storageResult = $this->storageService->storeUploadedFile($uploadedFile, $user->getId());
        if (!$storageResult['success']) {
            return [
                'success' => false,
                'error' => FileHelper::withAdminDiagnostics((string) $storageResult['error'], $user->isAdmin(), $storageResult['error_detail'] ?? null),
                'code' => $storageResult['code'] ?? UploadRefusal::FAILED,
            ];
        }

        // After a HEIC->JPEG transcode the stored file is a JPEG, so route
        // extraction/vectorization on the final stored extension, not the
        // client's original ".heic".
        $fileExtension = strtolower($storageResult['extension'] ?? $uploadedFile->getClientOriginalExtension());

        $replaced = null === $existing ? null : $this->overwriteFileEntity($existing, $uploadedFile, $storageResult, $groupKey, $options);
        $refusal = null !== $existing && null === $replaced ? $this->noRoom($user, (int) $storageResult['size'], 0, $storageResult['path']) : null;
        if (null !== $refusal) {
            return $refusal;
        }
        $file = $replaced ?? $this->createFileEntity($uploadedFile, $user, $storageResult, $groupKey, $options);

        $result = [
            'success' => true,
            'id' => $file->getId(),
            'filename' => $file->getFileName(),
            'size' => $storageResult['size'],
            'mime' => $storageResult['mime'],
            'path' => $storageResult['path'],
            'group_key' => $groupKey,
            'overwritten' => null !== $replaced,
            'source_id' => $file->getSourceId(),
        ];

        if (in_array($processLevel, ['store', self::STORE_FOR_WORKER], true)) {
            return $result;
        }

        // Media (image/audio/video) is NOT auto-extracted/vectorized on upload.
        // The user opts in per file via the file manager's "Describe, vectorize
        // & sort" action (FileController::describe), which produces a rich
        // description and files it into a knowledge group. Documents keep the
        // automatic extract+vectorize pipeline below.
        if ($file->isMedia()) {
            $result['media_pending_describe'] = true;

            return $result;
        }

        // Archives such as .jar may be stored and attached to a chat, but
        // Tika would unzip them. Never extract or vectorize. Mark extracted
        // so the file picker's post-upload poll treats the upload as finished.
        if (FileStorageService::skipsExtraction($fileExtension)) {
            return array_merge($result, $this->completeStoreOnly($file));
        }

        $result = $this->extractText($file, $fileExtension, $user, $processLevel, $result, $options);
        if (!$result['success'] || 'extract' === $processLevel) {
            return $result;
        }

        $extractedText = $file->getFileText();
        if (in_array($processLevel, ['vectorize', 'full'], true) && '' !== trim($extractedText)) {
            $markdown = $result['extraction_markdown'] ?? null;
            $result = $this->vectorize($file, $user, $groupKey ?? '', $fileExtension, $result, is_string($markdown) ? $markdown : null, $options);
        }

        if ('full' === $processLevel) {
            $result = [...$result, 'ai_processed' => false, 'ai_processing_note' => 'AI processing not yet implemented'];
        }

        // recordFileAnalysisOnce dedups on (user_id, file_id) so a later
        // `processFile()` retry against the same File entity cannot create
        // a second BUSELOG row (issue #887: RAG double-count on retry).
        $this->rateLimitService->recordFileAnalysisOnce($user, (int) $file->getId(), [
            'filename' => $uploadedFile->getClientOriginalName(),
            'source' => 'WEB',
        ]);

        return $result;
    }

    /**
     * @param int         $freed  what the upload gives back, because it replaces a file
     * @param string|null $stored where the upload is stored by now; it goes when there is no room
     *
     * @return array{success: false, error: string, code: string, storage_exceeded: true}|null
     */
    private function noRoom(User $user, int $size, int $freed, ?string $stored = null): ?array
    {
        try {
            $this->storageQuotaService->checkStorageLimit($user, $size, $freed);
        } catch (\RuntimeException $e) {
            null === $stored || $this->storageService->deleteFile($stored);

            return ['success' => false, 'error' => $e->getMessage(), 'code' => UploadRefusal::STORAGE_FULL, 'storage_exceeded' => true];
        }

        return null;
    }

    private const EMPTY_DOCUMENT_EXTRACT = 'Unable to extract information from this file.';
    private const NOT_INDEXED = 'The text of the file could not be made searchable.';
    /** @var array{success: false, error: string, errorType: string, code: string} */
    private const ALREADY_READING = ['success' => false, 'error' => 'The file is still being read.', 'errorType' => 'already_reading', 'code' => 'already_reading'];
    private const NOT_EXTRACTABLE = ['success' => false, 'error' => 'This file type is stored as-is and cannot be extracted.', 'errorType' => 'not_extractable'];
    private const FILE_MISSING = ['success' => false, 'error' => 'File not found on disk', 'errorType' => 'not_found', 'code' => FileFailure::FILE_MISSING];

    /**
     * Empty extract is a terminal failure: never mark the file vectorized with
     * 0 chunks (that showed as "Ready for chat" with nothing to find).
     *
     * @return array{success: false, status: 'error', error: string, code: string}
     */
    private function failEmptyExtract(File $file, string $fileExtension, ?string $reason = null): array
    {
        $media = FileProcessor::isTranscribableMediaExtension($fileExtension);
        $code = FileFailure::of($reason, $media);
        $file->markReadFailed($code);
        $this->em->flush();

        $error = $reason ?? ($media
            ? 'Transcription produced no text — the file may be silent or in an unsupported codec.'
            : self::EMPTY_DOCUMENT_EXTRACT);

        return ['success' => false, 'status' => 'error', 'error' => $error, 'code' => $code];
    }

    /**
     * Store-only types never get text or vectors. Persist a terminal status so
     * FileSelectionModal's poll (vectorized / processed / extracted / error)
     * can stop instead of spinning on `uploaded`.
     *
     * @return array{success: true, status: 'extracted', extraction_skipped: true}
     */
    private function completeStoreOnly(File $file): array
    {
        if ('extracted' !== $file->getStatus()) {
            $file->setStatus('extracted');
            $this->em->flush();
        }

        return [
            'success' => true,
            'status' => 'extracted',
            'extraction_skipped' => true,
        ];
    }

    private function createFileEntity(
        UploadedFile $uploadedFile,
        User $user,
        array $storageResult,
        ?string $groupKey,
        UploadOptions $options,
    ): File {
        $convertedFrom = $storageResult['converted_from'] ?? null;

        $file = new File();
        $file->setUserId($user->getId());
        $file->setFilePath($storageResult['path']);
        $file->setFileType(strtolower($storageResult['extension'] ?? $uploadedFile->getClientOriginalExtension()));
        $file->setFileName($storageResult['display_name'] ?? $uploadedFile->getClientOriginalName());
        $file->setFileSize($storageResult['size']);
        $file->setFileMime($storageResult['mime']);
        $file->setGroupKey($groupKey);
        $file->setStatus('uploaded');
        $file->setSource($options->source);
        $file->setSourceInstance($options->sourceInstance)->setKeepSynced($options->keepSynced ?? false);
        // A cloud upload that names a knowledge folder skips Incoming. Web uploads never land there.
        $file->setIncoming(File::arrivesIncoming($options->source, $groupKey));
        // Preserve the original ".heic" filename for provenance when we
        // transcoded the upload and the caller didn't supply its own.
        $file->setOriginalName($options->originalName ?? (null !== $convertedFrom ? $uploadedFile->getClientOriginalName() : null));
        $file->setSourceId($options->sourceId);
        $file->setSourceEtag($options->sourceEtag);
        $file->setEphemeral(true === $options->mail?->ephemeral);

        $this->em->persist($file);
        $this->em->flush();
        $this->documentThumbnailDispatcher?->dispatchIfNeeded($file);

        return $file;
    }

    /**
     * Replace an existing file's content in place for CORE-4 overwrite: swap the
     * stored binary, drop the old vectors, refresh provenance/identity and clear
     * the stale marker. The BID is preserved; extraction/vectorization then runs
     * on the new content through the normal pipeline.
     *
     * @return File|null null when the file was changed here meanwhile, and is none of the source any more
     */
    private function overwriteFileEntity(
        File $file,
        UploadedFile $uploadedFile,
        array $storageResult,
        ?string $groupKey,
        UploadOptions $options,
    ): ?File {
        $convertedFrom = $storageResult['converted_from'] ?? null;
        $newPath = $storageResult['path'];
        $oldPath = '';

        $isReplaced = CloudFileVersion::replace($this->em, $file, static function () use ($file, $uploadedFile, $storageResult, $groupKey, $options, $convertedFrom, $newPath, &$oldPath): void {
            $oldPath = $file->getFilePath();
            $file->setFilePath($newPath);
            $file->setFileType(strtolower($storageResult['extension'] ?? $uploadedFile->getClientOriginalExtension()));
            $file->setFileName($storageResult['display_name'] ?? $uploadedFile->getClientOriginalName());
            $file->setFileSize($storageResult['size']);
            $file->setFileMime($storageResult['mime']);
            if (null !== $groupKey) {
                $file->setGroupKey($groupKey);
            }
            $file->setIncoming($file->isIncoming() && !File::namesKnowledgeFolder($options->source, $groupKey));
            $file->setStatus('uploaded');
            $file->setFileText('');
            $file->setSource($options->source);
            $file->setSourceInstance($options->sourceInstance ?? $file->getSourceInstance())->setKeepSynced($options->keepSynced ?? $file->isKeepSynced())->setSourceDeletedAt(null);
            $file->setOriginalName($options->originalName ?? (null !== $convertedFrom ? $uploadedFile->getClientOriginalName() : $file->getOriginalName()));
            $file->setSourceId($options->sourceId ?? $file->getSourceId());
            $file->setSourceEtag($options->sourceEtag);
            // Fresh content supersedes any prior "source changed" marker.
            $file->setStale(false);
            $file->setVectorState(File::VECTOR_STATE_PENDING);
            $file->setThumbPath(null);
        }, fn (): bool => $this->storageService->deleteFile($newPath));
        if (!$isReplaced) {
            return null;
        }
        // After the row: when that is not written, the version before is all there is.
        if ('' !== $oldPath && $oldPath !== $newPath) {
            $this->storageService->deleteFile($oldPath);
        }
        $this->vectorStorageFacade->deleteByFile($file->getUserId(), (int) $file->getId());
        $this->documentThumbnailDispatcher?->dispatchIfNeeded($file);

        return $file;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractText(
        File $file,
        string $fileExtension,
        User $user,
        string $processLevel,
        array $result,
        UploadOptions $options,
    ): array {
        try {
            // Said before the work: a process that dies in it leaves a file the reaper ends.
            $file->setStatus('extracting');
            $this->em->flush();
            [$extractedText, $extractMeta] = $this->read($file, $user, $fileExtension, $processLevel, $options);
            $file->setFileText($extractedText);

            // Empty extract is never "ready". Audio/video: STT produced nothing.
            // Documents (including scanned PDFs): Tika + vision produced nothing.
            // Keep success=true so the stored row (and its id) is returned to
            // the client — desktop can remember the local source and show the
            // failure on the file instead of treating the upload as rejected.
            if ('' === trim($extractedText)) {
                $failed = $this->failEmptyExtract($file, $fileExtension, $extractMeta['failure'] ?? null);

                return array_merge($result, $failed, [
                    'success' => true,
                    'status' => 'error',
                    'extracted_text_length' => 0,
                ]);
            }

            $file->setStatus('extracted');
            $this->em->flush();

            $result['extracted_text_length'] = strlen($extractedText);
            $result['extraction_strategy'] = $extractMeta['strategy'] ?? 'unknown';
            $result['extraction_markdown'] = $this->markdownFromMeta($extractMeta);

            if ('extract' === $processLevel) {
                return $result;
            }
        } catch (\Throwable $e) {
            $this->logger->error('FileUploadService: Text extraction failed', [
                'file_id' => $file->getId(),
                'error' => $e->getMessage(),
            ]);

            $this->failRead($file, $e);

            // The row is stored: it is answered with the failure on it, in the sentence
            // of an empty extract, never as a refused upload. What broke is in the log.
            return array_merge($result, ['success' => true, 'status' => 'error', 'extracted_text_length' => 0, 'error' => self::EMPTY_DOCUMENT_EXTRACT, 'code' => FileFailure::ofError($e)]);
        }

        return $result;
    }

    /** @return array{0: string, 1: array<string, mixed>} a mail through the mail intake (it stores the attachments), the rest through the file processor */
    private function read(File $file, User $user, string $extension, string $processLevel, ?UploadOptions $options = null, bool $describe = false): array
    {
        return true === $this->mailFiles?->handles($extension)
            ? $this->mailFiles->extract($file, $user, $processLevel, $options ?? new UploadOptions())
            : $this->fileProcessor->extractText($file->getFilePath(), $extension, $user->getId(), $describe);
    }

    private function failRead(File $file, \Throwable $e): void
    {
        $file->markReadFailed(FileFailure::ofError($e));
        $this->em->flush();
    }

    /**
     * Delete-after-embed (CORE-4, `retainSource` false): the binary goes once
     * the text is in the index. The row, the text and the index entries stay,
     * so search and indexing again still work.
     *
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function vectorize(File $file, User $user, string $groupKey, string $fileExtension, array $result, ?string $markdown, UploadOptions $options): array
    {
        $indexed = $this->indexer->index($file, new IndexRequest(
            $file->getFileText(),
            (int) $user->getId(),
            $groupKey,
            FileHelper::getFileTypeCode($fileExtension),
            $markdown,
            $options->vectorizeModelId,
            $options->indexUntil,
            $options->retainSource,
        ));
        $result['vectorized'] = $indexed->success && !$indexed->pending;
        if (!$indexed->success) {
            return [...$result, 'vectorization_error' => self::NOT_INDEXED, 'code' => FileFailure::NOT_SAVED];
        }
        $result['chunks_created'] = $indexed->chunks;
        if ($indexed->pending) {
            // The rest is indexed in the background; the file's own status says when it is done.
            $result['status'] = $file->getStatus();
        } elseif (!$options->retainSource) {
            $result['source_retained'] = false;
        }

        return $result;
    }

    /**
     * Run extraction + vectorization for a stored file (used for async processing after fast upload). A `$version` is metered once for each version of the file.
     *
     * @return array{success: bool, status: string, error?: string, code?: string, resetAt?: int, extracted_text_length?: int, chunks_created?: int, extraction_skipped?: bool, message?: string, reader_down?: bool}
     */
    public function processFile(File $file, User $user, ?ProcessModelHints $hints = null, ?string $version = null): array
    {
        if (in_array($file->getStatus(), ['extracting', 'vectorizing'], true)) {
            return ['success' => true, 'status' => $file->getStatus(), 'message' => 'File is already being processed'];
        }

        if ('error' === $file->getStatus()) {
            return array_filter(['success' => false, 'status' => 'error', 'error' => 'File is in error state', 'code' => $file->getFailure()], static fn (mixed $value): bool => null !== $value);
        }

        $fileExtension = strtolower($file->getFileType() ?: (string) pathinfo($file->getFilePath(), PATHINFO_EXTENSION));
        if (FileStorageService::skipsExtraction($fileExtension)) {
            return $this->completeStoreOnly($file);
        }

        $refusal = FileReadingLimit::refusal($this->rateLimitService, $user);
        if (null !== $refusal) {
            return ['success' => false, 'status' => $file->getStatus(), ...$refusal];
        }

        $extractMeta = [];

        // Re-extract when there is no text yet — includes the empty
        // "extracted" rows the old pipeline left behind (image-only PDFs).
        $needsExtract = 'uploaded' === $file->getStatus()
            || ('' === trim($file->getFileText()) && in_array($file->getStatus(), ['extracted', 'error'], true));

        if ($needsExtract) {
            $file->setStatus('extracting');
            $this->em->flush();

            try {
                [$extractedText, $extractMeta] = $this->read($file, $user, $fileExtension, 'vectorize');

                $file->setFileText($extractedText);
                $file->setStatus('extracted');
                $this->em->flush();
            } catch (\Throwable $e) {
                $this->failRead($file, $e);
                $this->logger->error('FileUploadService: Async extraction failed', [
                    'file_id' => $file->getId(),
                    'error' => $e->getMessage(),
                ]);

                return ['success' => false, 'status' => 'error', 'error' => self::EMPTY_DOCUMENT_EXTRACT, 'code' => FileFailure::ofError($e)];
            }
        }

        $extractedText = $file->getFileText();
        if ('' === trim($extractedText)) {
            return $this->failEmptyExtract($file, $fileExtension, $extractMeta['failure'] ?? null) + [ReaderOutage::KEY => ReaderOutage::in($extractMeta)];
        }

        $indexed = $this->indexer->index($file, new IndexRequest(
            $extractedText,
            (int) $user->getId(),
            $file->getGroupKey() ?? '',
            FileHelper::getFileTypeCode($fileExtension),
            $this->markdownFromMeta($extractMeta),
            $hints?->vectorizeModelId,
            usageSource: 'WEB_ASYNC',
            readerId: $user->getId(),
        ), $version);
        if (!$indexed->success) {
            return ['success' => false, 'status' => $file->getStatus(), 'error' => self::NOT_INDEXED, 'code' => FileFailure::NOT_SAVED];
        }

        return [
            'success' => true,
            'status' => $file->getStatus(),
            'extracted_text_length' => strlen($extractedText),
            'chunks_created' => $indexed->chunks,
        ];
    }

    /**
     * Delete existing vectors, re-extract text if needed, and re-vectorize.
     *
     * @return array{success: bool, pending?: bool, status?: string, error?: string, errorType?: string, code?: string, chunksCreated?: int, extractedTextLength?: int, groupKey?: string, provider?: string}
     */
    public function reVectorize(File $file, User $user, string $groupKey): array
    {
        if ('' !== $groupKey && 'DEFAULT' !== $groupKey) {
            $file->setGroupKey($groupKey);
            $this->em->flush();
        }
        if (FileIndexingRow::STATUS === $file->getStatus()) {
            // The run that indexes it takes the new folder over.
            return ['success' => true, 'pending' => true, 'status' => $file->getStatus(), 'groupKey' => $groupKey, 'chunksCreated' => $file->getChunkCount()];
        }
        if ('extracting' === $file->getStatus()) {
            return self::ALREADY_READING;
        }

        $this->vectorStorageFacade->deleteByFile($file->getUserId(), (int) $file->getId());

        $extractedText = $file->getFileText();
        $fileExtension = FileTypeResolver::resolveExtension($file->getFileType(), $file->getFileName(), $file->getFilePath());
        if (FileStorageService::skipsExtraction($fileExtension)) {
            return self::NOT_EXTRACTABLE;
        }

        $extractMeta = [];

        if ('' === trim($extractedText)) {
            if (!FileHelper::fileExistsNfs($this->storageService->getAbsolutePath($file->getFilePath()))) {
                return self::FILE_MISSING;
            }

            try {
                // Whoever reads a file after it was changed in the editor waits for this.
                $file->setStatus('extracting');
                $this->em->flush();
                [$extractedText, $extractMeta] = $this->read($file, $user, $fileExtension, 'vectorize');
                $file->setFileText($extractedText);
                $file->setStatus('extracted');
                $this->em->flush();
            } catch (\Throwable $e) {
                return $this->readBroke($file, $e);
            }
        }

        if ('' === trim($extractedText)) {
            return ['errorType' => 'empty_content'] + $this->failEmptyExtract($file, $fileExtension, $extractMeta['failure'] ?? null);
        }

        // A new index clears any prior "source changed" marker (CORE-4).
        $file->setStale(false);
        $indexed = $this->indexer->index($file, new IndexRequest(
            $extractedText,
            $file->getUserId(),
            $groupKey,
            FileHelper::getFileTypeCode($fileExtension),
            $this->markdownFromMeta($extractMeta),
        ));
        if (!$indexed->success) {
            return self::notIndexed();
        }

        return [
            'success' => true,
            'pending' => $indexed->pending,
            'status' => $file->getStatus(),
            'chunksCreated' => $indexed->chunks,
            'extractedTextLength' => strlen($extractedText),
            'groupKey' => $indexed->groupKey,
            'provider' => $indexed->provider,
        ];
    }

    /** @return array{success: false, error: string, errorType: string, code: string} */
    private function readBroke(File $file, \Throwable $e): array
    {
        $this->logger->error('FileUploadService: Reading the file failed', ['file_id' => $file->getId(), 'error' => $e->getMessage()]);
        $this->failRead($file, $e);

        return ['success' => false, 'error' => self::EMPTY_DOCUMENT_EXTRACT, 'errorType' => 'extraction_failed', 'code' => FileFailure::ofError($e)];
    }

    /** @return array{success: false, error: string, errorType: string, code: string} */
    private static function notIndexed(): array
    {
        return ['success' => false, 'error' => self::NOT_INDEXED, 'errorType' => 'vectorization_failed', 'code' => FileFailure::NOT_SAVED];
    }

    /**
     * The file manager's "Describe, vectorize & sort" action: (re)extract a
     * RAG-ready description (rich scene description for images, transcript +
     * visual for audio/video, normal text for documents), vectorize it, and
     * file the result into an AI-chosen knowledge group when the user has not
     * already picked one. Idempotent — existing vectors are cleared first.
     * `$user` asks and pays; the index entries belong to the file's account.
     *
     * @return array{success: bool, pending?: bool, status?: string, error?: string, errorType?: string, code?: string, resetAt?: int, chunksCreated?: int, extractedTextLength?: int, groupKey?: string}
     */
    public function describeVectorizeAndSort(File $file, User $user): array
    {
        if (in_array($file->getStatus(), ['extracting', FileIndexingRow::STATUS], true)) {
            return self::ALREADY_READING;
        }
        $refusal = FileReadingLimit::refusal($this->rateLimitService, $user);
        if (null !== $refusal) {
            return ['success' => false, 'errorType' => 'rate_limited', ...$refusal];
        }

        if (!FileHelper::fileExistsNfs($this->storageService->getAbsolutePath($file->getFilePath()))) {
            return self::FILE_MISSING;
        }

        // #1251: generated TTS/media stores BFILETYPE as a GENERIC kind ("audio"),
        // which isTranscribableMedia() rejects — extractText then falls through to
        // Tika and stores the MP3 duration ("41.856") as BFILETEXT. Always resolve
        // via FileTypeResolver (same as MessageClassifier / FileAnalysisHandler).
        $fileExtension = FileTypeResolver::resolveExtension($file->getFileType(), $file->getFileName(), $file->getFilePath());
        if (FileStorageService::skipsExtraction($fileExtension)) {
            return self::NOT_EXTRACTABLE;
        }

        $category = FileTypeResolver::resolveCategory($file->getFileType(), $file->getFileName(), $file->getFilePath());

        $file->setStatus('extracting');
        $this->em->flush();

        // Prefer pre-stored text for generated audio (TTS stores the script;
        // Whisper/Tika would overwrite it with duration metadata) and for a mail
        // (reading it again would store its attachments twice).
        $existingText = trim($file->getFileText());
        $markdown = null;
        $failure = null;
        if ((FileCategory::Audio === $category || MailFilesConfig::isMailExtension($fileExtension)) && '' !== $existingText) {
            $extractedText = $file->getFileText();
        } else {
            try {
                [$extractedText, $extractMeta] = $this->read($file, $user, $fileExtension, 'vectorize', null, $file->isMedia());
                $markdown = $this->markdownFromMeta($extractMeta);
                $failure = $extractMeta['failure'] ?? null;
            } catch (\Throwable $e) {
                return $this->readBroke($file, $e);
            }
        }

        if ('' === trim($extractedText)) {
            $code = FileFailure::of($failure, FileProcessor::isTranscribableMediaExtension($fileExtension));
            $file->markReadFailed($code);
            $this->em->flush();

            return ['success' => false, 'error' => $failure ?? 'Could not derive any searchable content from this file.', 'errorType' => 'empty_content', 'code' => $code];
        }

        $file->setFileText($extractedText);
        $file->setStatus('extracted');
        $this->em->flush();

        // Clear any prior vectors so a re-run cannot double-count chunks.
        $this->vectorStorageFacade->deleteByFile($file->getUserId(), (int) $file->getId());

        // Sort: keep a user-chosen group, otherwise let the AI pick one.
        $groupKey = $file->getGroupKey() ?? '';
        if ('' === trim($groupKey) || 'DEFAULT' === $groupKey) {
            $existingGroups = array_keys($this->fileRepository->getGroupCountsByUser($user->getId()));
            $suggested = $this->groupSorter->suggestGroup($extractedText, $existingGroups, $user->getId());
            if (null !== $suggested) {
                $groupKey = $suggested;
            }
        }

        $indexed = $this->indexer->index($file, new IndexRequest(
            $extractedText,
            $file->getUserId(),
            $groupKey,
            FileHelper::getFileTypeCode($fileExtension),
            $markdown,
            usageSource: 'WEB_DESCRIBE',
            readerId: $user->getId(),
        ));
        if (!$indexed->success) {
            return self::notIndexed();
        }

        return [
            'success' => true,
            'pending' => $indexed->pending,
            'status' => $file->getStatus(),
            'chunksCreated' => $indexed->chunks,
            'extractedTextLength' => strlen($extractedText),
            'groupKey' => $indexed->groupKey,
        ];
    }

    /**
     * "Add prompt to knowledge base" for an AI-generated file: vectorize the
     * supplied generation prompt so the artefact becomes findable by what the
     * user asked for. Idempotent — existing vectors are cleared first.
     *
     * @return array{success: bool, pending?: bool, status?: string, error?: string, errorType?: string, code?: string, chunksCreated?: int, groupKey?: string}
     */
    public function indexGenerationPrompt(File $file, User $user, string $prompt): array
    {
        $prompt = trim($prompt);
        if ('' === $prompt) {
            return ['success' => false, 'error' => 'No generation prompt available for this file.', 'errorType' => 'empty_content'];
        }

        $file->setFileText($prompt);
        $this->em->flush();

        $this->vectorStorageFacade->deleteByFile($user->getId(), $file->getId());

        $groupKey = $file->getGroupKey() ?? '';
        if ('' === trim($groupKey) || 'DEFAULT' === $groupKey) {
            $existingGroups = array_keys($this->fileRepository->getGroupCountsByUser($user->getId()));
            $suggested = $this->groupSorter->suggestGroup($prompt, $existingGroups, $user->getId());
            if (null !== $suggested) {
                $groupKey = $suggested;
            }
        }

        $fileExtension = strtolower($file->getFileType() ?: (string) pathinfo($file->getFilePath(), PATHINFO_EXTENSION));

        $indexed = $this->indexer->index($file, new IndexRequest($prompt, (int) $user->getId(), $groupKey, FileHelper::getFileTypeCode($fileExtension)));
        if (!$indexed->success) {
            return self::notIndexed();
        }

        return ['success' => true, 'pending' => $indexed->pending, 'status' => $file->getStatus(), 'chunksCreated' => $indexed->chunks, 'groupKey' => $indexed->groupKey];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function markdownFromMeta(array $meta): ?string
    {
        $markdown = $meta['markdown'] ?? null;

        return \is_string($markdown) && '' !== $markdown ? $markdown : null;
    }
}
