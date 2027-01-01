<?php

declare(strict_types=1);

namespace App\Service\VectorSearch;

use App\Service\RAG\VectorStorage\DTO\SearchQuery;

/**
 * Interface for Qdrant Vector Database Client.
 *
 * Abstracts Qdrant operations for both user memories and RAG document vectors.
 * Implementations talk directly to the Qdrant REST API.
 */
interface QdrantClientInterface
{
    // --- Memory Operations ---

    /**
     * Add or update a memory point in Qdrant collection.
     *
     * @param string      $pointId   Point ID (e.g., "mem_{userId}_{memoryId}")
     * @param float[]     $vector    Embedding vector (1024 floats)
     * @param array       $payload   Metadata (user_id, category, key, value, created)
     * @param string|null $namespace Optional namespace for collection separation
     */
    public function upsertMemory(string $pointId, array $vector, array $payload, ?string $namespace = null): void;

    /**
     * Get a specific memory by point ID.
     *
     * @return array|null Payload data or null if not found
     */
    public function getMemory(string $pointId, ?string $namespace = null): ?array;

    /**
     * Search for similar memories using vector similarity.
     *
     * @param float[]     $queryVector Query embedding vector
     * @param int         $userId      User ID (for filtering)
     * @param string|null $category    Optional category filter
     * @param int         $limit       Max results (default: 5)
     * @param float       $minScore    Minimum similarity score (default: 0.7)
     *
     * @return array Array of results: [['id' => string, 'score' => float, 'payload' => array], ...]
     */
    public function searchMemories(
        array $queryVector,
        int $userId,
        ?string $category = null,
        int $limit = 5,
        float $minScore = 0.7,
        ?string $namespace = null,
    ): array;

    /**
     * List (scroll) all memories for a user without vector search.
     *
     * @return array Array of memories: [['id' => string, 'payload' => array], ...]
     */
    public function scrollMemories(
        int $userId,
        ?string $category = null,
        int $limit = 1000,
        ?string $namespace = null,
    ): array;

    /**
     * Scroll ALL active memories across ALL users without vector search.
     *
     * Used exclusively by the SafeModelChange re-vectorize pipeline so a
     * VECTORIZE model switch actually re-embeds the entire memories
     * collection (the per-user `scrollMemories(int $userId)` filters by
     * `user_id` and is therefore unusable for system-wide reindex).
     *
     * Deliberately exposed as a separate method (not `scrollMemories(?int)`)
     * so the privacy-relevant "across all users" mode cannot be triggered
     * accidentally by callers that forget to pass a user id.
     *
     * @return array Array of memories: [['id' => string, 'payload' => array], ...]
     */
    public function scrollAllMemoriesForReindex(int $limit = 5000, ?string $namespace = null): array;

    /**
     * Delete a memory point from Qdrant collection.
     */
    public function deleteMemory(string $pointId, ?string $namespace = null): void;

    /**
     * Delete all memory points for a user.
     *
     * @return int Number of deleted points
     */
    public function deleteAllMemoriesForUser(int $userId): int;

    // --- Document Operations ---

    /**
     * Add or update a document chunk point in Qdrant.
     *
     * @param string  $pointId Point ID
     * @param float[] $vector  Embedding vector (1024 floats)
     * @param array   $payload Metadata (user_id, file_id, group_key, text, etc.)
     */
    public function upsertDocument(string $pointId, array $vector, array $payload): void;

    /**
     * Batch upsert document chunks.
     *
     * @param array $documents Array of ['point_id' => string, 'vector' => float[], 'payload' => array]
     *
     * @return array{success_count?: int, failed_count?: int, errors?: array}
     */
    public function batchUpsertDocuments(array $documents): array;

    /**
     * Search for similar document chunks using vector similarity.
     *
     * @param float[]          $vector   Query embedding vector
     * @param int              $userId   User ID (for filtering)
     * @param string|null      $groupKey Optional group key filter
     * @param int              $limit    Max results
     * @param float            $minScore Minimum similarity score
     * @param SearchQuery|null $query    When set and not own-only, filter uses RagScope `should`
     *
     * @return array Array of results: [['id' => string, 'score' => float, 'payload' => array], ...]
     */
    public function searchDocuments(
        array $vector,
        int $userId,
        ?string $groupKey = null,
        int $limit = 10,
        float $minScore = 0.3,
        ?SearchQuery $query = null,
    ): array;

    /**
     * Keyword match on chunk text. Same owner filter as {@see searchDocuments()}.
     * An empty list on MariaDB and on the mock.
     *
     * @return array<int, array{id: string, score: float, payload: array<string, mixed>}>
     */
    public function searchDocumentKeywords(
        string $text,
        int $userId,
        ?string $groupKey = null,
        int $limit = 10,
        ?SearchQuery $query = null,
    ): array;

    /**
     * Get a specific document chunk by point ID.
     *
     * @return array|null Document data including vector, or null if not found
     */
    public function getDocument(string $pointId): ?array;

    /**
     * Delete a document chunk by point ID.
     */
    public function deleteDocument(string $pointId): void;

    /**
     * Delete all document chunks for a specific file.
     *
     * @param bool $orFail throws when that did not work, instead of saying it in the log only
     *
     * @return int Number of deleted chunks
     */
    public function deleteDocumentsByFile(int $userId, int $fileId, bool $orFail = false): int;

    /**
     * Delete all document chunks of several files in one call.
     *
     * @param list<int> $fileIds
     *
     * @return int Number of deleted chunks
     */
    public function deleteDocumentsByFiles(int $userId, array $fileIds): int;

    /**
     * Delete all document chunks for a specific group key.
     *
     * @return int Number of deleted chunks
     */
    public function deleteDocumentsByGroupKey(int $userId, string $groupKey): int;

    /**
     * Delete all document chunks for a user.
     *
     * @return int Number of deleted chunks
     */
    public function deleteAllDocumentsForUser(int $userId): int;

    /**
     * Update group key for all chunks of a specific file.
     *
     * @return int Number of updated chunks
     */
    public function updateDocumentGroupKey(int $userId, int $fileId, string $newGroupKey): int;

    /**
     * Get document statistics for a user.
     *
     * @return array{total_chunks?: int, total_files?: int, total_groups?: int, chunks_by_file?: array, chunks_by_group?: array}
     */
    public function getDocumentStats(int $userId): array;

    /**
     * Get distinct group keys for a user's documents.
     *
     * @return string[]
     */
    public function getDocumentGroupKeys(int $userId): array;

    /**
     * Get chunk info for a specific file.
     *
     * @return array{chunks: int, groupKey: string|null}
     */
    public function getDocumentFileInfo(int $userId, int $fileId): array;

    /**
     * Get file IDs that have chunks in a specific group key.
     *
     * @return int[]
     */
    public function getFileIdsByGroupKey(int $userId, string $groupKey): array;

    /**
     * Get files with chunk counts for a specific group key.
     *
     * @return array<int, array{chunks: int, groupKey: string}>
     */
    public function getFilesWithChunksByGroupKey(int $userId, string $groupKey): array;

    /**
     * Get all files with chunks for a user.
     *
     * @return array<int, array{chunks: int, groupKey: string|null}>
     *
     * @throws \Throwable when the store does not answer: that is not the same as no files
     */
    public function getFilesWithChunks(int $userId): array;

    /**
     * Get global document statistics across ALL users (admin only).
     *
     * Scrolls the entire documents collection and aggregates per user. Use
     * with care — this is an admin-only inventory call, not a hot path.
     *
     * @param int $topLimit Max number of top users to return
     *
     * @return array{totalUsers: int, totalFiles: int, totalChunks: int, topUsers: array<int, array{userId: int, files: int, chunks: int}>}
     */
    public function getGlobalDocumentStats(int $topLimit = 10): array;

    // --- Message Digest Operations ---

    /**
     * Add or update a message-digest point in the digests collection.
     *
     * The collection is created lazily on first upsert, like memories.
     *
     * @param string  $pointId Logical point ID (e.g., "dig_{userId}_{digestId}")
     * @param float[] $vector  Embedding vector of the digest title
     * @param array   $payload Metadata (user_id, message_id, chat_id, title, channel, source_date, active)
     */
    public function upsertDigest(string $pointId, array $vector, array $payload): void;

    /**
     * Search message digests by vector similarity for one user.
     *
     * @param float[] $queryVector Query embedding vector
     *
     * @return array Array of results: [['id' => string, 'score' => float, 'payload' => array], ...]
     */
    public function searchDigests(
        array $queryVector,
        int $userId,
        int $limit = 5,
        float $minScore = 0.5,
    ): array;

    /**
     * Delete a single digest point.
     */
    public function deleteDigest(string $pointId): void;

    /**
     * Delete digest points by logical id (`dig_{userId}_{digestId}`).
     *
     * Matched on the `_point_id` payload so a legacy integer-keyed point is
     * deleted with the current UUID-keyed one. Implementations send the ids
     * in batches rather than one request per point.
     *
     * @param list<string> $pointIds
     */
    public function deleteDigests(array $pointIds): void;

    /**
     * Delete all digest points for a user.
     *
     * @return int Number of deleted points
     */
    public function deleteAllDigestsForUser(int $userId): int;

    /**
     * List every digest point for one user (payload filter on `user_id`).
     *
     * Pages through `POST /collections/{name}/points/scroll` via `next_page_offset`.
     * Does not filter on `active`: reindex uses this to find points whose
     * MariaDB row is inactive or gone, and those points may still say active.
     *
     * @return list<array{id: string, payload: array<string, mixed>}>
     */
    public function scrollDigests(int $userId): array;

    // --- Memory Collection Management ---

    /**
     * Get information about the memories collection (vector size, point count, status).
     *
     * @return array{exists: bool, vector_dim: ?int, points_count: ?int, distance: ?string}
     */
    public function getMemoriesCollectionInfo(): array;

    /**
     * Drop the memories collection (if present) and recreate it with the given
     * vector dimension. Used when the embedding model is swapped to one with
     * a different output dimension (e.g. 1024 ─► 1536).
     *
     * Idempotent — safe to call when the collection does not yet exist.
     */
    public function recreateMemoriesCollection(int $vectorDimension, ?string $namespace = null): void;

    // --- Routing Anchor Operations (Phase 8 embedding-router cascade layer) ---

    /**
     * Add or update a routing-anchor point in Qdrant.
     *
     * Anchors are pre-computed embeddings of the example utterances declared
     * on {@see \App\Service\Message\Capability\SystemCapability}, populated
     * by `app:routing:sync-anchors`. Unlike memories/documents/digests this
     * collection is global (system capabilities, not per-user data), so
     * there is no `$userId` filter anywhere in this section.
     *
     * @param string  $pointId Logical point ID (e.g., "route_{topic}_{hash}")
     * @param float[] $vector  Embedding vector (bge-m3, 1024 floats)
     * @param array   $payload Metadata (topic, intent, utterance)
     */
    public function upsertRoutingAnchor(string $pointId, array $vector, array $payload): void;

    /**
     * Search for the closest routing anchors by vector similarity.
     *
     * Deliberately has no `$minScore` filter with a meaningful default (the
     * threshold decision belongs to {@see \App\Service\Message\Routing\EmbeddingRouterService},
     * which is BCONFIG-driven and calibrated via `app:sort-eval`, not the
     * Qdrant client) — the caller inspects the raw top score itself.
     *
     * @param float[] $queryVector Query embedding vector
     * @param int     $limit       Max results, so the caller can also see
     *                             runner-up topics for `discardedAlternatives`
     *
     * @return array Array of results: [['id' => string, 'score' => float, 'payload' => array], ...], ordered best-first
     */
    public function searchRoutingAnchors(array $queryVector, int $limit = 5): array;

    /**
     * Delete every routing-anchor point.
     *
     * @return int Number of deleted points
     */
    public function deleteAllRoutingAnchors(): int;

    /**
     * Delete every routing-anchor point whose logical id is NOT in
     * `$keepPointIds`.
     *
     * This is how `app:routing:sync-anchors` prunes: it upserts the current
     * anchor set FIRST and only then removes what is left over, so a failed
     * embedding can never leave the collection under-populated (which would
     * degrade routing quietly). Anchor point ids are deterministic
     * (`route_{topic}_{md5(utterance)}`), so re-syncing an unchanged utterance
     * overwrites it in place and it survives the prune.
     *
     * An empty `$keepPointIds` is equivalent to
     * {@see self::deleteAllRoutingAnchors()}.
     *
     * @param list<string> $keepPointIds logical point ids to preserve
     *
     * @return int Number of deleted points
     */
    public function deleteRoutingAnchorsExcept(array $keepPointIds): int;

    // --- Health & Info ---

    /**
     * Check if Qdrant is reachable.
     */
    public function healthCheck(): bool;

    /**
     * Get detailed health information.
     *
     * @return array{status: string, service?: string, version?: string, qdrant?: array, message?: string}
     */
    public function getHealthDetails(): array;

    /**
     * Check if Qdrant is configured and available.
     */
    public function isAvailable(): bool;

    /**
     * Probe Qdrant now and replace the cached health result. For a caller
     * that acts on a negative answer for a long time; the per-request hot
     * path keeps using the cached isAvailable().
     */
    public function refreshHealth(): bool;

    /**
     * Why the last probe says Qdrant cannot be used, when that reason is a
     * missing or rejected API key. Null when Qdrant is up, or simply down.
     */
    public function unavailableReason(): ?string;

    /**
     * Get collection info (point count, status, etc.).
     */
    public function getCollectionInfo(): array;

    /**
     * Get service info (version, stats).
     */
    public function getServiceInfo(): array;
}
