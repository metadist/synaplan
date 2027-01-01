<?php

namespace App\Service\RAG;

use App\AI\Service\AiFacade;
use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Plug\Rerank\RerankStage;
use App\Repository\UserRepository;
use App\Service\ModelConfigService;
use App\Service\RAG\VectorStorage\DTO\SearchQuery;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class VectorSearchService
{
    /**
     * Target dimension for query vectors handed to {@see VectorStorageFacade::search()}.
     *
     * Mirrors `App\Service\File\VectorizationService::VECTOR_DIMENSION` and
     * `App\Service\Embedding\EmbeddingReindexService::DOC_VECTOR_DIMENSION`.
     * The documents collection is created with this fixed dimension at
     * install time, so any provider whose native embedding width is wider
     * (e.g. OpenAI `text-embedding-3-small` at 1536 dims, `-large` at 3072)
     * or narrower must be coerced to this size on both ingest *and* query.
     *
     * Without this normalisation the query vector dimension does not match
     * the stored vector dimension, which is exactly what produced the
     * "RAG returns 0 results with OpenAI embeddings" symptom in #346 / #755:
     * MariaDB `VEC_DISTANCE_COSINE` returns NULL for mismatched widths and
     * Qdrant rejects the query outright. The previous query path was the
     * only one in the codebase that did *not* normalise.
     */
    private const QUERY_VECTOR_DIMENSION = 1024;

    public function __construct(
        private EntityManagerInterface $em,
        private AiFacade $aiFacade,
        private ModelConfigService $modelConfigService,
        private VectorStorageFacade $vectorStorage,
        private RateLimitService $rateLimitService,
        private RagScopeResolver $ragScopeResolver,
        private UserRepository $userRepository,
        private LoggerInterface $logger,
        private RerankStage $rerankStage,
    ) {
    }

    /**
     * Semantic search using a precomputed vector.
     *
     * Phase 1a: ChatHandler computes one embedding for the user query and
     * fans it out across memories + RAG + feedback searches. Skipping the
     * embedding round-trip here is the dominant TTFT win.
     *
     * @param int               $userId    User ID for filtering
     * @param array<int, float> $vector    Already-embedded query vector
     * @param string|null       $groupKey  Optional group filter
     * @param int               $limit     Number of results (default: 10)
     * @param float             $minScore  Minimum similarity score (0-1, default: 0.3)
     * @param string|null       $queryText Original query; required for rerank. When
     *                                     omitted, storage limit stays $limit (C5).
     *
     * @return array Top-K similar documents
     */
    public function semanticSearchByVector(
        int $userId,
        array $vector,
        ?string $groupKey = null,
        int $limit = 10,
        float $minScore = 0.3,
        ?string $queryText = null,
        ?array $explicitScopes = null,
    ): array {
        if (empty($vector)) {
            return [];
        }

        // An assistant with no knowledge scopes (own folder off, no folders,
        // own files not included) searches nothing. Return early rather than
        // build an empty-scope query, which would raise EmptyRagScopeException
        // and log a warning on every turn.
        if (null !== $explicitScopes && [] === $explicitScopes) {
            return [];
        }

        try {
            // An assistant chat passes the exact scopes its runtime resolved
            // (owner folders it may still use); otherwise expand the viewer's
            // own IAM grants. The two are never mixed.
            $scopes = $explicitScopes ?? $this->ragScopeResolver->resolve($userId, $groupKey);
            if ([] === $scopes) {
                // A shared project without a file this person sees.
                return [];
            }
            $storageLimit = $this->rerankStage->storageLimit($limit, $queryText);
            $searchQuery = new SearchQuery(
                userId: $userId,
                vector: $this->normalizeQueryVector(array_map('floatval', $vector)),
                groupKey: null !== $explicitScopes ? null : $groupKey,
                limit: $storageLimit,
                minScore: $minScore,
                scopes: $scopes,
            );

            $storageStarted = hrtime(true);
            $results = $this->vectorStorage->search($searchQuery);
            $storageMs = (int) ((hrtime(true) - $storageStarted) / 1_000_000);
            $names = $this->ownerNames($results, $userId);
            $fileNames = $this->fileNames($results);

            $mapped = array_map(static function ($result) use ($userId, $names, $fileNames): array {
                $ownerId = $result->ownerId ?? $userId;
                $shared = $result->shared || $ownerId !== $userId;

                return [
                    'chunk_id' => $result->chunkId,
                    'file_id' => $result->fileId,
                    'message_id' => $result->fileId,
                    'chunk_text' => $result->text,
                    'start_line' => $result->startLine,
                    'end_line' => $result->endLine,
                    'group_key' => $result->groupKey,
                    'distance' => $result->score,
                    'score' => $result->score,
                    'file_name' => $result->fileName ?? $fileNames[$result->fileId] ?? null,
                    'mime_type' => $result->mimeType,
                    'owner_id' => $ownerId,
                    'owner_name' => $shared ? ($names[$ownerId] ?? null) : null,
                    'shared' => $shared,
                ];
            }, $results);

            $this->logger->info('VectorSearchService::semanticSearchByVector completed', [
                'user_id' => $userId,
                'storage' => $this->vectorStorage->getProviderName(),
                'storage_ms' => $storageMs,
                'storage_limit' => $storageLimit,
                'hits' => count($mapped),
            ]);

            if (null !== $queryText && '' !== trim($queryText)) {
                $user = $this->userRepository->find($userId);

                return $this->rerankStage->apply($queryText, $mapped, $limit, $user instanceof User ? $user : null);
            }

            return $mapped;
        } catch (\Throwable $e) {
            $this->logger->warning('VectorSearchService::semanticSearchByVector failed', [
                'user_id' => $userId,
                'group_key' => $groupKey,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Semantic search using vector embeddings.
     *
     * Embeds the query string via the user's configured embedding model
     * and delegates to {@see semanticSearchByVector()}. Pair the latter
     * with {@see UserMemoryService::embedUserQuery()} when fanning the
     * same embedding out across multiple searches.
     *
     * @param string      $query    Search query (will be embedded)
     * @param int         $userId   User ID for filtering
     * @param string|null $groupKey Optional group filter
     * @param int         $limit    Number of results (default: 10)
     * @param float       $minScore Minimum similarity score (0-1, default: 0.3)
     *
     * @return array Top-K similar documents
     */
    public function semanticSearch(
        string $query,
        int $userId,
        ?string $groupKey = null,
        int $limit = 10,
        float $minScore = 0.3,
        ?array $explicitScopes = null,
    ): array {
        $searchStarted = hrtime(true);

        // 1. Get embedding model from DB
        $embeddingModelId = $this->modelConfigService->getDefaultModel('VECTORIZE', $userId);

        if (!$embeddingModelId) {
            $this->logger->error('VectorSearchService: No embedding model configured');

            return [];
        }

        // Get model details (name, provider)
        $model = $this->em->getRepository('App\Entity\Model')->find($embeddingModelId);
        if (!$model) {
            $this->logger->error('VectorSearchService: Model not found', ['model_id' => $embeddingModelId]);

            return [];
        }

        $modelName = $model->getProviderId(); // BPROVID contains the actual model name (e.g., 'bge-m3')
        $provider = strtolower($model->getService()); // BSERVICE contains provider name, normalize to lowercase (e.g., 'ollama')

        $this->logger->info('VectorSearchService: Starting semantic search', [
            'user_id' => $userId,
            'query_length' => strlen($query),
            'model_id' => $embeddingModelId,
            'model_name' => $modelName,
            'provider' => $provider,
            'storage_provider' => $this->vectorStorage->getProviderName(),
        ]);

        // 2. Embed the query with model details
        $embedResult = $this->aiFacade->embed($query, $userId, [
            'model' => $modelName,
            'provider' => $provider,
        ]);
        $embedMs = (int) ((hrtime(true) - $searchStarted) / 1_000_000);
        $queryEmbedding = $embedResult['embedding'];

        $user = $this->em->getRepository(User::class)->find($userId);
        if ($user) {
            \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, 'EMBEDDINGS', [
                'usage' => $embedResult['usage'],
                'provider' => $provider,
                'model' => $modelName,
                'model_id' => $embeddingModelId,
                'input_text' => $query,
                'source' => 'RAG_SEARCH',
            ]);
        }

        if (empty($queryEmbedding)) {
            $this->logger->error('VectorSearchService: Failed to embed query');

            return [];
        }

        $results = $this->semanticSearchByVector(
            $userId,
            $queryEmbedding,
            $groupKey,
            $limit,
            $minScore,
            $query,
            $explicitScopes,
        );

        $this->logger->info('VectorSearchService: semantic search completed', [
            'user_id' => $userId,
            'model_name' => $modelName,
            'provider' => $provider,
            'limit' => $limit,
            'embed_ms' => $embedMs,
            'total_ms' => (int) ((hrtime(true) - $searchStarted) / 1_000_000),
            'results' => count($results),
        ]);

        return $results;
    }

    /**
     * Get user RAG statistics.
     */
    public function getUserStats(int $userId): array
    {
        try {
            $stats = $this->vectorStorage->getStats($userId);
            try {
                $shared = $this->countSharedSearchable($userId);
            } catch (\Exception $e) {
                $this->logger->error('VectorSearchService: shared stats failed', [
                    'error' => $e->getMessage(),
                    'user_id' => $userId,
                ]);
                $shared = ['files' => 0, 'chunks' => 0, 'groups' => 0];
            }

            return [
                'total_documents' => $stats->totalFiles + $shared['files'],
                'total_chunks' => $stats->totalChunks + $shared['chunks'],
                'total_groups' => $stats->totalGroups + $shared['groups'],
                'avg_chunk_size' => 0, // Not supported by facade yet
                'chunks_by_group' => $stats->chunksByGroup,
            ];
        } catch (\Exception $e) {
            $this->logger->error('VectorSearchService: getUserStats failed', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
            ]);

            return [
                'total_documents' => 0,
                'total_chunks' => 0,
                'total_groups' => 0,
                'avg_chunk_size' => 0,
            ];
        }
    }

    /**
     * Indexed files the person can search that live under someone else's id.
     *
     * Own files are already in {@see VectorStorageFacade::getStats()}. A shared
     * folder is counted only for that folder, never the owner's other files.
     *
     * @return array{files: int, chunks: int, groups: int}
     */
    private function countSharedSearchable(int $userId): array
    {
        $files = 0;
        $chunks = 0;
        $groups = 0;
        /** @var array<string, true> $seenFiles */
        $seenFiles = [];
        /** @var array<string, true> $seenFolders */
        $seenFolders = [];
        /** @var array<int, array<int, array{chunks: int, groupKey: string|null}>> $filesByOwner */
        $filesByOwner = [];

        foreach ($this->ragScopeResolver->resolve($userId, null) as $scope) {
            if ($scope->ownerId === $userId) {
                continue;
            }

            if ([] !== $scope->fileIds) {
                $catalog = $this->indexedFilesForOwner($filesByOwner, $scope->ownerId);
                $added = false;
                foreach ($scope->fileIds as $fileId) {
                    $fileKey = $scope->ownerId.':'.$fileId;
                    if (isset($seenFiles[$fileKey])) {
                        continue;
                    }
                    $info = $catalog[$fileId] ?? null;
                    if (null === $info || $info['chunks'] < 1) {
                        continue;
                    }
                    if (
                        null !== $scope->groupKey
                        && '' !== $scope->groupKey
                        && $info['groupKey'] !== $scope->groupKey
                    ) {
                        continue;
                    }
                    $seenFiles[$fileKey] = true;
                    ++$files;
                    $chunks += $info['chunks'];
                    $added = true;
                }
                if ($added && null !== $scope->groupKey && '' !== $scope->groupKey) {
                    $this->countSharedFolder($seenFolders, $groups, $scope->ownerId, $scope->groupKey);
                }

                continue;
            }

            if (null === $scope->groupKey || '' === $scope->groupKey) {
                continue;
            }

            $rows = $this->vectorStorage->getFilesWithChunksByGroupKey($scope->ownerId, $scope->groupKey);
            $added = false;
            foreach ($rows as $fileId => $row) {
                $fileChunks = $row['chunks'];
                if ($fileChunks < 1) {
                    continue;
                }
                $added = true;
                $fileKey = $scope->ownerId.':'.$fileId;
                if (isset($seenFiles[$fileKey])) {
                    continue;
                }
                $seenFiles[$fileKey] = true;
                ++$files;
                $chunks += $fileChunks;
            }
            if ($added) {
                $this->countSharedFolder($seenFolders, $groups, $scope->ownerId, $scope->groupKey);
            }
        }

        return ['files' => $files, 'chunks' => $chunks, 'groups' => $groups];
    }

    /**
     * One scan per owner. Shared attachments must not each scroll the collection.
     *
     * @param array<int, array<int, array{chunks: int, groupKey: string|null}>> $filesByOwner
     *
     * @return array<int, array{chunks: int, groupKey: string|null}>
     */
    private function indexedFilesForOwner(array &$filesByOwner, int $ownerId): array
    {
        if (!isset($filesByOwner[$ownerId])) {
            try {
                $filesByOwner[$ownerId] = $this->vectorStorage->getFilesWithChunks($ownerId);
            } catch (\Throwable $e) {
                $this->logger->warning('VectorSearchService: the shared files could not be counted', ['owner_id' => $ownerId, 'error' => $e->getMessage()]);
                $filesByOwner[$ownerId] = [];
            }
        }

        return $filesByOwner[$ownerId];
    }

    /**
     * @param array<string, true> $seenFolders
     */
    private function countSharedFolder(array &$seenFolders, int &$groups, int $ownerId, string $groupKey): void
    {
        $folderKey = $ownerId.':'.$groupKey;
        if (isset($seenFolders[$folderKey])) {
            return;
        }
        $seenFolders[$folderKey] = true;
        ++$groups;
    }

    /**
     * Find similar documents based on a source chunk ID.
     *
     * @param int|string $sourceChunkId Source chunk to find similar documents for (int for MariaDB, string for Qdrant)
     * @param int        $userId        User ID for filtering
     * @param int        $limit         Number of results
     *
     * @return array Similar documents
     */
    public function findSimilar(
        int|string $sourceChunkId,
        int $userId,
        int $limit = 10,
        float $minScore = 0.3,
    ): array {
        try {
            // The source chunk becomes the query vector, so it has to be one
            // this user may read. Otherwise the scores tell how close their
            // own documents are to somebody else's text.
            $source = $this->vectorStorage->findChunk($userId, $sourceChunkId);
            if (null === $source || !$this->mayReadChunk($userId, $source)) {
                return [];
            }

            $results = $this->vectorStorage->findSimilar($userId, $sourceChunkId, $limit, $minScore);

            return array_map(function ($result) {
                return [
                    'chunk_id' => $result->chunkId,
                    'message_id' => $result->fileId,
                    'chunk_text' => $result->text,
                    'distance' => $result->score, // Legacy: 'distance' key contained similarity score
                    'score' => $result->score,
                ];
            }, $results);
        } catch (\Throwable $e) {
            $this->logger->error('VectorSearchService: Find similar failed', [
                'error' => $e->getMessage(),
                'source_chunk_id' => $sourceChunkId,
                'user_id' => $userId,
            ]);

            return [];
        }
    }

    /**
     * Get distinct group keys for a user.
     */
    public function getGroupKeys(int $userId): array
    {
        return $this->vectorStorage->getGroupKeys($userId);
    }

    public function getProviderName(): string
    {
        return $this->vectorStorage->getProviderName();
    }

    /**
     * Coerce a query embedding to the documents collection's fixed width.
     *
     * Truncates wider vectors and zero-pads narrower ones, matching the same
     * stop-gap normalisation that `VectorizationService::vectorizeAndStore()`
     * applies on the ingest side. Both sides MUST agree on the width or the
     * vector store returns no matches at all (issues #346 and #755).
     *
     * Logs at DEBUG so production operators can opt in to seeing the
     * coercion (e.g. when investigating "why does my RAG suddenly retrieve
     * less specific chunks?") without paying the per-query log volume that
     * INFO would impose for OpenAI deployments — `text-embedding-3-small`
     * (1536) and `-large` (3072) trigger this path on every chat / RAG
     * request, including the hot `semanticSearchByVector()` fan-out from
     * `ChatHandler`. The already-existing per-chunk WARN in
     * `VectorizationService` still covers the ingest side at higher level.
     *
     * @param list<float> $vector
     *
     * @return list<float>
     */
    private function normalizeQueryVector(array $vector): array
    {
        $actual = count($vector);

        if (self::QUERY_VECTOR_DIMENSION === $actual) {
            return $vector;
        }

        $this->logger->debug('VectorSearchService: Coercing query embedding to collection dimension', [
            'expected' => self::QUERY_VECTOR_DIMENSION,
            'actual' => $actual,
            'storage_provider' => $this->vectorStorage->getProviderName(),
        ]);

        if ($actual > self::QUERY_VECTOR_DIMENSION) {
            return array_slice($vector, 0, self::QUERY_VECTOR_DIMENSION);
        }

        return array_pad($vector, self::QUERY_VECTOR_DIMENSION, 0.0);
    }

    /**
     * The matched passage for one source chip. Null when the chunk is missing
     * or the caller cannot read it.
     *
     * @param int|null $viewerId who gets to see it when that is not this account, such as the
     *                           reader of its shared chat; 0 for anybody with a link
     *
     * @return array{chunkId: string, fileId: int, fileName: string|null, groupKey: string, text: string, startLine: int, endLine: int}|null
     */
    public function passage(int $userId, string $chunkId, ?int $viewerId = null): ?array
    {
        $chunkId = trim($chunkId);
        if ('' === $chunkId) {
            return null;
        }
        $result = $this->vectorStorage->findChunk($userId, $chunkId);
        if (null === $result || '' === trim($result->text) || !$this->mayReadChunk($userId, $result)
            || (null !== $viewerId && !$this->mayBeShown($viewerId, $userId, $result))) {
            return null;
        }

        return [
            'chunkId' => (string) $result->chunkId,
            'fileId' => $result->fileId,
            'fileName' => $result->fileName,
            'groupKey' => $result->groupKey,
            'text' => $result->text,
            'startLine' => $result->startLine,
            'endLine' => $result->endLine,
        ];
    }

    /**
     * Own chunks are readable. A foreign chunk is readable only while a live
     * share still grants this user that owner, folder, and file.
     */
    private function mayReadChunk(int $userId, VectorStorage\DTO\SearchResult $chunk): bool
    {
        $ownerId = $chunk->ownerId ?? 0;

        return $ownerId === $userId
            || ($ownerId > 0 && $this->ragScopeResolver->reaches($userId, $ownerId, $chunk->groupKey, $chunk->fileId));
    }

    /**
     * A chat may be passed on by its author. The file somebody else keeps in a
     * project is for the people of that project, wherever it was cited.
     */
    private function mayBeShown(int $viewerId, int $authorId, VectorStorage\DTO\SearchResult $chunk): bool
    {
        $ownerId = $chunk->ownerId ?? 0;

        return $ownerId === $authorId
            || !Project::isGroupKey((string) $chunk->groupKey)
            || ($viewerId > 0 && $this->mayReadChunk($viewerId, $chunk));
    }

    /**
     * Qdrant keeps no file name in the chunk payload. Without one the model
     * cannot tell which document a passage comes from, and a question that
     * names the document gets "no such document".
     *
     * @param list<VectorStorage\DTO\SearchResult> $results
     *
     * @return array<int, string>
     */
    private function fileNames(array $results): array
    {
        $ids = [];
        foreach ($results as $result) {
            if (null === $result->fileName && $result->fileId > 0) {
                $ids[$result->fileId] = $result->fileId;
            }
        }
        if ([] === $ids) {
            return [];
        }

        $names = [];
        foreach ($this->em->getRepository(File::class)->findBy(['id' => array_values($ids)]) as $file) {
            $name = $file->getOriginalName() ?: $file->getFileName();
            if ('' !== $name) {
                $names[(int) $file->getId()] = $name;
            }
        }

        return $names;
    }

    /**
     * @param list<VectorStorage\DTO\SearchResult> $results
     *
     * @return array<int, string>
     */
    private function ownerNames(array $results, int $searcherId): array
    {
        $ids = [];
        foreach ($results as $result) {
            $ownerId = $result->ownerId ?? $searcherId;
            if ($ownerId !== $searcherId) {
                $ids[$ownerId] = $ownerId;
            }
        }
        if ([] === $ids) {
            return [];
        }

        $names = [];
        foreach ($this->userRepository->findBy(['id' => array_values($ids)]) as $user) {
            $details = $user->getUserDetails();
            $name = null;
            foreach (['full_name', 'first_name'] as $key) {
                $value = $details[$key] ?? null;
                if (is_string($value) && '' !== trim($value)) {
                    $name = trim($value);
                    break;
                }
            }
            $names[(int) $user->getId()] = $name ?? (string) $user->getMail();
        }

        return $names;
    }
}
