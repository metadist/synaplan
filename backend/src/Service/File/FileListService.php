<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Entity\Project;
use App\Model\FileIndexingRow;
use App\Model\FileTextHead;
use App\Repository\FileListRowQuery;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use Psr\Log\LoggerInterface;

/**
 * Business logic for the file manager's listing + incoming triage
 * (03_file-management.md §5, §3.3). Keeps {@see \App\Controller\FileController}
 * thin: it builds the full list-row payload (provenance, vector state, group),
 * maintains BVECTORSTATE/BCHUNKCOUNT fix-on-read, and promotes incoming files.
 */
final readonly class FileListService
{
    /** The folder of an indexed text whose file is in none. */
    private const NO_FOLDER = 'DEFAULT';

    public function __construct(
        private FileRepository $fileRepository,
        private MessageRepository $messageRepository,
        private VectorStorageFacade $vectorStorageFacade,
        private LoggerInterface $logger,
        private KnowledgeFolderLabels $folderLabels,
        private FileListRowQuery $listRows,
    ) {
    }

    /**
     * Build a paginated, fully-serialized file listing for a user.
     *
     * @param array{search?: ?string, file_type?: ?string, date_from?: ?int, date_to?: ?int, source?: ?string, exclude_source?: ?string, vector_state?: ?string, origin_kind?: ?string, incoming?: ?bool, sort?: ?string} $filters
     *
     * @return array{files: array<int, array<string, mixed>>, total: int}
     */
    public function buildListing(int $userId, ?string $groupKey, int $offset, int $limit, array $filters): array
    {
        $vectorFileIds = [];
        // "0" is a legal folder name. A truthy check would drop it and list every file.
        if (null !== $groupKey && '' !== $groupKey) {
            try {
                $vectorFileIds = $this->vectorStorageFacade->getFileIdsByGroupKey($userId, $groupKey);
            } catch (\Throwable $e) {
                $this->logger->warning('FileListService: Vector store group lookup failed', ['error' => $e->getMessage()]);
            }
        }

        $result = $this->fileRepository->findByUserPaginated($userId, $groupKey, $offset, $limit, $vectorFileIds, $filters);
        $files = $result['files'];

        $found = $this->getUserVectorChunks($userId);
        // Without the store the rows say what they held when it answered last.
        $allChunks = $found ?? self::storedChunks($files);
        $vectorChunkMap = $this->resolveVectorGroupKeys($files, $allChunks);

        // Resolve each file's owning chat (via its originating message) in one
        // query so the "open in chat" deep link targets the exact conversation
        // instead of falling back to the latest chat.
        $messageIds = array_values(array_filter(array_map(static fn (File $mf): ?int => $mf->getMessageId(), $files)));
        $chatIdMap = [] !== $messageIds ? $this->messageRepository->findChatIdsByMessageIds($messageIds) : [];

        // Fix-on-read: keep BVECTORSTATE/BCHUNKCOUNT in sync with the authoritative
        // vector store so the list renders truthfully with no per-row Qdrant call.
        if (null !== $found) {
            $this->syncVectorState($files, $found);
        }

        $groupKeys = array_filter(array_map(
            static fn (File $mf): ?string => self::rowGroupKey($mf, $vectorChunkMap),
            $files,
        ), static fn (?string $key): bool => null !== $key);
        $groupLabels = $this->folderLabels->forOwner($userId, array_unique($groupKeys));

        $texts = $this->listRows->heads(array_map(static fn (File $mf): int => (int) $mf->getId(), $files));
        $rows = array_map(
            fn (File $mf): array => $this->serializeFileRow($mf, $texts[(int) $mf->getId()] ?? new FileTextHead(), $allChunks, $vectorChunkMap, $chatIdMap, $groupLabels),
            $files,
        );

        return ['files' => $rows, 'total' => $result['total']];
    }

    /**
     * The owner's knowledge folders with their labels and file counts. Without a
     * filter, folders that only exist in the vector store join in: they have no
     * file row a type, source or date filter could match.
     *
     * @param array{search?: ?string, file_type?: ?string, date_from?: ?int, date_to?: ?int, source?: ?string, exclude_source?: ?string, vector_state?: ?string, origin_kind?: ?string, incoming?: ?bool, sort?: ?string} $filters
     *
     * @return list<array{name: string, label: ?string, count: int}>
     */
    public function buildGroups(int $userId, array $filters): array
    {
        $counts = $this->fileRepository->getGroupCountsByUser($userId, $filters);

        if (!FileListingQuery::isNarrowed($filters)) {
            try {
                $vectorGroups = [];
                foreach ($this->vectorStorageFacade->getFilesWithChunks($userId) as $info) {
                    $groupKey = $info['groupKey'] ?? '';
                    if ('' === $groupKey || self::NO_FOLDER === $groupKey || Project::isGroupKey($groupKey)) {
                        continue;
                    }
                    $vectorGroups[$groupKey] = ($vectorGroups[$groupKey] ?? 0) + 1;
                }
                foreach ($vectorGroups as $groupKey => $count) {
                    $counts[$groupKey] = max($counts[$groupKey] ?? 0, $count);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('FileListService: Vector store group lookup failed', ['error' => $e->getMessage()]);
            }
        }

        ksort($counts);
        $names = array_map('strval', array_keys($counts));
        $labels = $this->folderLabels->forOwner($userId, $names);

        return array_map(
            static fn (string $name): array => ['name' => $name, 'label' => $labels[$name] ?? null, 'count' => (int) $counts[$name]],
            $names,
        );
    }

    /**
     * Promote a single incoming file out of the inbox and flush.
     */
    public function accept(File $file, int $userId, ?string $groupKey): void
    {
        $this->promote($file, $userId, $groupKey);
        $this->fileRepository->flush();
    }

    /**
     * Promote multiple incoming files out of the inbox in one flush.
     *
     * @param File[] $files
     *
     * @return int number of files promoted
     */
    public function acceptMany(array $files, int $userId, ?string $groupKey): int
    {
        $accepted = 0;
        foreach ($files as $file) {
            $this->promote($file, $userId, $groupKey);
            ++$accepted;
        }
        if ($accepted > 0) {
            $this->fileRepository->flush();
        }

        return $accepted;
    }

    /**
     * Optionally file an incoming file in a group, then clear the incoming flag
     * and staging path (03_file-management.md §3.3). Does not flush — callers
     * flush once per request.
     */
    private function promote(File $file, int $userId, ?string $groupKey): void
    {
        if (null !== $groupKey) {
            $file->setGroupKey($groupKey);
            try {
                $this->vectorStorageFacade->updateGroupKey($userId, (int) $file->getId(), $groupKey);
            } catch (\Throwable $e) {
                $this->logger->warning('FileListService: vector group update on accept failed', ['error' => $e->getMessage()]);
            }
        }

        $file->setIncoming(false);
        $file->setStagePath(null);
        $this->fileRepository->save($file, false);
    }

    /**
     * Build the list-row payload for a single file (03_file-management.md §5),
     * including provenance, vector state, group and generated-media fields.
     *
     * @param array<int, array{chunks: int, groupKey: string|null}> $allChunks
     * @param array<int, string>                                    $vectorChunkMap
     * @param array<int, int>                                       $chatIdMap      messageId => chatId
     * @param array<array-key, ?string>                             $groupLabels    group key => label
     *
     * @return array<string, mixed>
     */
    private function serializeFileRow(File $mf, FileTextHead $text, array $allChunks, array $vectorChunkMap, array $chatIdMap = [], array $groupLabels = []): array
    {
        $chunkCount = (int) ($allChunks[$mf->getId()]['chunks'] ?? 0);
        $groupKey = self::rowGroupKey($mf, $vectorChunkMap);
        $messageId = $mf->getMessageId();

        return [
            'id' => $mf->getId(),
            'filename' => $mf->getFileName(),
            'display_name' => $mf->getDisplayName(),
            'original_name' => $mf->getOriginalName(),
            'path' => $mf->getFilePath(),
            'file_type' => $mf->getFileType(),
            'file_size' => $mf->getFileSize(),
            'mime' => $mf->getFileMime(),
            'status' => $mf->getStatus(),
            'source' => $mf->getSource(),
            'origin_kind' => $mf->getOriginKind(),
            'incoming' => $mf->isIncoming(),
            'message_id' => $messageId,
            'chat_id' => null !== $messageId ? ($chatIdMap[$messageId] ?? null) : null,
            'provider' => $mf->getProvider(),
            'generated' => $mf->isGenerated() || 'generated' === $mf->getSource(),
            'generated_model' => $mf->getGeneratedModel(),
            'credentials' => $mf->getCredentials(),
            'thumb_url' => null !== $mf->getThumbPath() ? '/api/v1/files/'.$mf->getId().'/thumb' : null,
            'text_preview' => $text->text,
            'extracted_text_length' => $text->bytes,
            'error' => $this->rowError($mf, $text),
            'uploaded_at' => $mf->getCreatedAt(),
            'uploaded_date' => date('Y-m-d H:i:s', $mf->getCreatedAt()),
            'group_key' => $groupKey,
            'group_label' => null !== $groupKey ? ($groupLabels[$groupKey] ?? null) : null,
            'chunks' => $chunkCount,
            'chunk_count' => $chunkCount,
            'vector_state' => $mf->getVectorState(),
            'failure' => $mf->getFailure(),
            'is_vectorized' => $chunkCount > 0,
        ];
    }

    /**
     * The file's folder: its own column, or for a legacy row the key its vector chunks carry.
     *
     * @param array<int, string> $vectorChunkMap
     */
    private static function rowGroupKey(File $mf, array $vectorChunkMap): ?string
    {
        $groupKey = $mf->getGroupKey();

        return null !== $groupKey && '' !== $groupKey ? $groupKey : ($vectorChunkMap[$mf->getId()] ?? null);
    }

    /**
     * Plain-language reason when the row is failed and the extract is empty.
     * Desktop and the file manager show this instead of a silent "ready" badge.
     */
    private function rowError(File $mf, FileTextHead $text): ?string
    {
        if ('error' !== $mf->getStatus() && File::VECTOR_STATE_FAILED !== $mf->getVectorState()) {
            return null;
        }
        if ($text->isEmpty()) {
            return 'Unable to extract information from this file.';
        }

        return null;
    }

    /**
     * Fetch the vector chunk map for a user (fileId => ['chunks' => int, 'groupKey' => string|null]).
     * Null when the store does not answer: that says nothing about the files.
     *
     * @return array<int, array{chunks: int, groupKey: string|null}>|null
     */
    private function getUserVectorChunks(int $userId): ?array
    {
        try {
            return $this->vectorStorageFacade->getFilesWithChunks($userId);
        } catch (\Throwable $e) {
            $this->logger->warning('FileListService: Vector store chunk lookup failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @param File[] $files
     *
     * @return array<int, array{chunks: int, groupKey: string|null}>
     */
    private static function storedChunks(array $files): array
    {
        $chunks = [];
        foreach ($files as $file) {
            $chunks[(int) $file->getId()] = ['chunks' => $file->getChunkCount(), 'groupKey' => null];
        }

        return $chunks;
    }

    /**
     * Resolve group keys from the vector store for legacy files missing the DB
     * column, and lazily backfill them.
     *
     * @param File[]                                                $files
     * @param array<int, array{chunks: int, groupKey: string|null}> $allChunks
     *
     * @return array<int, string>
     */
    private function resolveVectorGroupKeys(array $files, array $allChunks): array
    {
        $legacyFileIds = array_filter(
            array_map(fn (File $mf) => null === $mf->getGroupKey() ? $mf->getId() : null, $files)
        );

        if (empty($legacyFileIds)) {
            return [];
        }

        $vectorChunkMap = [];
        foreach ($legacyFileIds as $fid) {
            if (isset($allChunks[$fid]) && !empty($allChunks[$fid]['groupKey'])) {
                $vectorChunkMap[$fid] = $allChunks[$fid]['groupKey'];
            }
        }

        $vectorChunkMap = $this->withoutProjects($files, $vectorChunkMap);

        if (!empty($vectorChunkMap)) {
            try {
                foreach ($vectorChunkMap as $fileId => $groupKey) {
                    $this->listRows->storeMissingGroupKey($fileId, $groupKey);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('FileListService: Lazy backfill failed', ['error' => $e->getMessage()]);
            }
        }

        return $vectorChunkMap;
    }

    /**
     * Only its row puts a file into a project. A file in no folder whose
     * indexed text still names one has left that project while the vector
     * store was out of reach: the text follows now, never the file.
     *
     * @param File[]             $files
     * @param array<int, string> $vectorChunkMap
     *
     * @return array<int, string>
     */
    private function withoutProjects(array $files, array $vectorChunkMap): array
    {
        foreach ($files as $file) {
            $fileId = (int) $file->getId();
            if (!Project::isGroupKey($vectorChunkMap[$fileId] ?? '')) {
                continue;
            }
            unset($vectorChunkMap[$fileId]);
            try {
                if ($this->listRows->isInNoFolder($fileId)) {
                    $this->vectorStorageFacade->updateGroupKey($file->getUserId(), $fileId, self::NO_FOLDER);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('FileListService: the indexed text of a file still names a project it left', ['file_id' => $fileId, 'error' => $e->getMessage()]);
            }
        }

        return $vectorChunkMap;
    }

    /**
     * Fix-on-read maintenance of BVECTORSTATE/BCHUNKCOUNT from the authoritative
     * vector store, persisted once so later list reads are cheap.
     *
     * @param File[]                                                $files
     * @param array<int, array{chunks: int, groupKey: string|null}> $allChunks
     */
    private function syncVectorState(array $files, array $allChunks): void
    {
        foreach ($files as $file) {
            $chunkCount = (int) ($allChunks[$file->getId()]['chunks'] ?? 0);
            $derived = $this->deriveVectorState($file, $chunkCount);
            if ($file->getChunkCount() === $chunkCount && $file->getVectorState() === $derived) {
                continue;
            }
            $file->setChunkCount($chunkCount);
            $file->setVectorState($derived);
            try {
                $this->listRows->storeVectorState($file);
            } catch (\Throwable $e) {
                $this->logger->warning('FileListService: vector-state sync failed', ['file_id' => $file->getId(), 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Derive the authoritative vector state for a file from its chunk count and
     * upload/extraction status (03_file-management.md §3.1, §4.2).
     *
     * Media (image/audio/video) is treated exactly like documents: it is only
     * "not searchable" until the user runs "Describe, vectorize & sort", after
     * which it carries real chunks and reads as vectorized. The legacy
     * "not applicable" state is no longer produced.
     */
    private function deriveVectorState(File $file, int $chunkCount): string
    {
        // Entries are there from the first window on; the file is searchable as
        // a whole once its run says so.
        if (FileIndexingRow::STATUS === $file->getStatus()) {
            return File::VECTOR_STATE_PENDING;
        }

        // Staleness is an explicit, persisted marker (CORE-4), or a file was
        // changed in the office editor. Both keep the old, still-searchable
        // vectors, so it must win over the plain "has chunks => vectorized"
        // derivation instead of being reset, also while a chat reads the file.
        if (($file->isStale() || File::VECTOR_STATE_STALE === $file->getVectorState()) && $chunkCount > 0) {
            return File::VECTOR_STATE_STALE;
        }

        if ('extracting' === $file->getStatus()) {
            return File::VECTOR_STATE_PENDING;
        }

        if ($chunkCount > 0) {
            return File::VECTOR_STATE_VECTORIZED;
        }

        return match ($file->getStatus()) {
            'error', 'failed' => File::VECTOR_STATE_FAILED,
            // The text is there, and indexing it failed: it says so until it is tried again.
            'extracted' => File::VECTOR_STATE_FAILED === $file->getVectorState() ? File::VECTOR_STATE_FAILED : File::VECTOR_STATE_NONE,
            'processing', 'pending' => File::VECTOR_STATE_PENDING,
            default => File::VECTOR_STATE_NONE,
        };
    }
}
