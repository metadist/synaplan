<?php

declare(strict_types=1);

namespace App\Service\RAG\VectorStorage;

use App\Service\RAG\VectorStorage\DTO\SearchQuery;
use App\Service\RAG\VectorStorage\DTO\SearchResult;
use App\Service\RAG\VectorStorage\DTO\StorageStats;
use App\Service\RAG\VectorStorage\DTO\VectorChunk;

interface VectorStorageInterface
{
    /**
     * Store a single chunk with its vector embedding.
     *
     * @param VectorChunk $chunk The chunk data including vector
     *
     * @return string The stored chunk ID
     */
    public function storeChunk(VectorChunk $chunk): string;

    /**
     * Store multiple chunks in a single batch operation.
     *
     * @param VectorChunk[] $chunks Array of chunks to store
     *
     * @return int Number of chunks successfully stored
     */
    public function storeChunkBatch(array $chunks): int;

    /**
     * Delete all chunks for a specific file.
     *
     * @param int  $userId User ID (required for isolation)
     * @param int  $fileId File/Message ID
     * @param bool $orFail for a caller that stores newer chunks next: the old ones must not stay beside them
     *
     * @return int Number of chunks deleted
     *
     * @throws \Throwable when asked to, and the store did not delete them
     */
    public function deleteByFile(int $userId, int $fileId, bool $orFail = false): int;

    /**
     * Drop what was stored for a file after its first `$keep` chunks, so a
     * window whose place in the file was never saved can be stored again.
     *
     * @return int Number of chunks deleted
     */
    public function keepFirstChunks(int $userId, int $fileId, int $keep): int;

    /**
     * Delete all chunks of several files in one call.
     *
     * @param int       $userId  User ID (required for isolation)
     * @param list<int> $fileIds
     *
     * @return int Number of chunks deleted
     */
    public function deleteByFiles(int $userId, array $fileIds): int;

    /**
     * Delete all chunks for a specific group key.
     *
     * @param int    $userId   User ID (required for isolation)
     * @param string $groupKey Group key (e.g., "WIDGET:xxx")
     *
     * @return int Number of chunks deleted
     */
    public function deleteByGroupKey(int $userId, string $groupKey): int;

    /**
     * Delete all chunks for a user (for account deletion).
     *
     * @param int $userId User ID
     *
     * @return int Number of chunks deleted
     */
    public function deleteAllForUser(int $userId): int;

    /**
     * Perform semantic search.
     *
     * @param SearchQuery $query Search parameters including vector
     *
     * @return SearchResult[] Array of matching results
     */
    public function search(SearchQuery $query): array;

    /**
     * Find chunks similar to a source chunk.
     *
     * @param int        $userId        User ID
     * @param int|string $sourceChunkId ID of the source chunk (int for MariaDB, string for Qdrant)
     * @param int        $limit         Max results
     * @param float      $minScore      Minimum similarity score
     *
     * @return SearchResult[]
     */
    public function findSimilar(int $userId, int|string $sourceChunkId, int $limit = 10, float $minScore = 0.3): array;

    /**
     * Get storage statistics for a user.
     *
     * @param int $userId User ID
     */
    public function getStats(int $userId): StorageStats;

    /**
     * Get distinct group keys for a user.
     *
     * @param int $userId User ID
     *
     * @return string[] Array of group keys
     */
    public function getGroupKeys(int $userId): array;

    /**
     * Update group key for all chunks of a file.
     *
     * @param int    $userId      User ID
     * @param int    $fileId      File ID
     * @param string $newGroupKey New group key
     *
     * @return int Number of chunks updated
     */
    public function updateGroupKey(int $userId, int $fileId, string $newGroupKey): int;

    /**
     * Get chunk info for a specific file (count + group key).
     *
     * @param int $userId User ID (required for isolation)
     * @param int $fileId File ID
     *
     * @return array{chunks: int, groupKey: string|null} Chunk count and group key
     */
    public function getFileChunkInfo(int $userId, int $fileId): array;

    /**
     * Get file IDs that have chunks in a specific group.
     *
     * @param int    $userId   User ID
     * @param string $groupKey Group key to filter by
     *
     * @return int[] Array of file IDs
     */
    public function getFileIdsByGroupKey(int $userId, string $groupKey): array;

    /**
     * Get files with chunk counts for a specific group key.
     * More efficient than getFilesWithChunks + filtering.
     *
     * @param int    $userId   User ID
     * @param string $groupKey Group key to filter by
     *
     * @return array<int, array{chunks: int, groupKey: string}> Map of fileId => info
     */
    public function getFilesWithChunksByGroupKey(int $userId, string $groupKey): array;

    /**
     * Get all file IDs that have vectorized chunks.
     *
     * @param int $userId User ID
     *
     * @return array<int, array{chunks: int, groupKey: string|null}> Map of fileId => info
     *
     * @throws \Throwable when the store does not answer: that is not the same as no files
     */
    public function getFilesWithChunks(int $userId): array;

    /**
     * Get global vector storage stats across ALL users (admin only).
     *
     * @param int $topLimit Max number of top users (by chunk count) to return
     *
     * @return array{totalUsers: int, totalFiles: int, totalChunks: int, topUsers: array<int, array{userId: int, files: int, chunks: int}>}
     */
    public function getGlobalStats(int $topLimit = 10): array;

    /**
     * Check if the storage backend is available.
     *
     * @return bool True if backend is operational
     */
    public function isAvailable(): bool;

    /**
     * Get the provider name (for logging/debugging).
     *
     * @return string Provider identifier (e.g., 'mariadb', 'qdrant')
     */
    public function getProviderName(): string;

    /**
     * Load one chunk the user is allowed to read. Null when it is missing
     * or belongs to someone else. The text is returned only for this call.
     */
    public function findChunk(int $userId, int|string $chunkId): ?SearchResult;
}
