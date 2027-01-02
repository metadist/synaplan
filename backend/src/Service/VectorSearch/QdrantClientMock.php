<?php

declare(strict_types=1);

namespace App\Service\VectorSearch;

use Psr\Log\LoggerInterface;

/**
 * Mock implementation of QdrantClientInterface for development/testing without Qdrant.
 */
final class QdrantClientMock implements QdrantClientInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    // --- Memory Operations ---

    public function upsertMemory(string $pointId, array $vector, array $payload, ?string $namespace = null): void
    {
        $this->logger->info('QdrantClientMock: upsertMemory', ['point_id' => $pointId, 'namespace' => $namespace]);
    }

    public function getMemory(string $pointId, ?string $namespace = null): ?array
    {
        $this->logger->info('QdrantClientMock: getMemory', ['point_id' => $pointId]);

        return null;
    }

    public function searchMemories(
        array $queryVector,
        int $userId,
        ?string $category = null,
        int $limit = 5,
        float $minScore = 0.7,
        ?string $namespace = null,
    ): array {
        $this->logger->info('QdrantClientMock: searchMemories', ['user_id' => $userId]);

        return [];
    }

    public function scrollMemories(
        int $userId,
        ?string $category = null,
        int $limit = 1000,
        ?string $namespace = null,
    ): array {
        $this->logger->info('QdrantClientMock: scrollMemories', ['user_id' => $userId]);

        return [];
    }

    public function scrollAllMemoriesForReindex(int $limit = 5000, ?string $namespace = null): array
    {
        $this->logger->info('QdrantClientMock: scrollAllMemoriesForReindex', [
            'limit' => $limit,
            'namespace' => $namespace,
        ]);

        return [];
    }

    public function deleteMemory(string $pointId, ?string $namespace = null): void
    {
        $this->logger->info('QdrantClientMock: deleteMemory', ['point_id' => $pointId]);
    }

    public function deleteAllMemoriesForUser(int $userId): int
    {
        $this->logger->info('QdrantClientMock: deleteAllMemoriesForUser', ['user_id' => $userId]);

        return 0;
    }

    // --- Message Digest Operations ---

    public function upsertDigest(string $pointId, array $vector, array $payload): void
    {
        $this->logger->info('QdrantClientMock: upsertDigest', ['point_id' => $pointId]);
    }

    public function searchDigests(
        array $queryVector,
        int $userId,
        int $limit = 5,
        float $minScore = 0.5,
    ): array {
        $this->logger->info('QdrantClientMock: searchDigests', ['user_id' => $userId]);

        return [];
    }

    public function deleteDigest(string $pointId): void
    {
        $this->logger->info('QdrantClientMock: deleteDigest', ['point_id' => $pointId]);
    }

    public function deleteDigests(array $pointIds): void
    {
        $this->logger->info('QdrantClientMock: deleteDigests', ['count' => count($pointIds)]);
    }

    public function deleteAllDigestsForUser(int $userId): int
    {
        $this->logger->info('QdrantClientMock: deleteAllDigestsForUser', ['user_id' => $userId]);

        return 0;
    }

    public function scrollDigests(int $userId): array
    {
        $this->logger->info('QdrantClientMock: scrollDigests', ['user_id' => $userId]);

        return [];
    }

    // --- Routing Anchor Operations (Phase 8 embedding-router cascade layer) ---

    public function upsertRoutingAnchor(string $pointId, array $vector, array $payload): void
    {
        $this->logger->info('QdrantClientMock: upsertRoutingAnchor', ['point_id' => $pointId]);
    }

    public function searchRoutingAnchors(array $queryVector, int $limit = 5): array
    {
        $this->logger->info('QdrantClientMock: searchRoutingAnchors');

        return [];
    }

    public function deleteAllRoutingAnchors(): int
    {
        $this->logger->info('QdrantClientMock: deleteAllRoutingAnchors');

        return 0;
    }

    public function deleteRoutingAnchorsExcept(array $keepPointIds): int
    {
        $this->logger->info('QdrantClientMock: deleteRoutingAnchorsExcept', ['kept_count' => count($keepPointIds)]);

        return 0;
    }

    // --- Document Operations ---

    public function upsertDocument(string $pointId, array $vector, array $payload): void
    {
        $this->logger->info('QdrantClientMock: upsertDocument', ['point_id' => $pointId]);
    }

    public function batchUpsertDocuments(array $documents): array
    {
        $this->logger->info('QdrantClientMock: batchUpsertDocuments', ['count' => count($documents)]);

        return ['success_count' => 0, 'failed_count' => 0, 'errors' => []];
    }

    public function searchDocuments(
        array $vector,
        int $userId,
        ?string $groupKey = null,
        int $limit = 10,
        float $minScore = 0.3,
        ?\App\Service\RAG\VectorStorage\DTO\SearchQuery $query = null,
    ): array {
        $this->logger->info('QdrantClientMock: searchDocuments', ['user_id' => $userId]);

        return [];
    }

    public function searchDocumentKeywords(
        string $text,
        int $userId,
        ?string $groupKey = null,
        int $limit = 10,
        ?\App\Service\RAG\VectorStorage\DTO\SearchQuery $query = null,
    ): array {
        $this->logger->info('QdrantClientMock: searchDocumentKeywords', ['user_id' => $userId]);

        return [];
    }

    public function getDocument(string $pointId): ?array
    {
        $this->logger->info('QdrantClientMock: getDocument', ['point_id' => $pointId]);

        return null;
    }

    public function deleteDocument(string $pointId): void
    {
        $this->logger->info('QdrantClientMock: deleteDocument', ['point_id' => $pointId]);
    }

    public function deleteDocumentsByFile(int $userId, int $fileId, bool $orFail = false): int
    {
        $this->logger->info('QdrantClientMock: deleteDocumentsByFile', ['user_id' => $userId, 'file_id' => $fileId]);

        return 0;
    }

    public function deleteDocumentsByFiles(int $userId, array $fileIds): int
    {
        $this->logger->info('QdrantClientMock: deleteDocumentsByFiles', ['user_id' => $userId, 'files' => \count($fileIds)]);

        return 0;
    }

    public function deleteDocumentsByGroupKey(int $userId, string $groupKey): int
    {
        $this->logger->info('QdrantClientMock: deleteDocumentsByGroupKey', ['user_id' => $userId]);

        return 0;
    }

    public function deleteAllDocumentsForUser(int $userId): int
    {
        $this->logger->info('QdrantClientMock: deleteAllDocumentsForUser', ['user_id' => $userId]);

        return 0;
    }

    public function updateDocumentGroupKey(int $userId, int $fileId, string $newGroupKey): int
    {
        $this->logger->info('QdrantClientMock: updateDocumentGroupKey', ['user_id' => $userId]);

        return 0;
    }

    public function getDocumentStats(int $userId): array
    {
        return ['total_chunks' => 0, 'total_files' => 0, 'total_groups' => 0, 'chunks_by_file' => [], 'chunks_by_group' => []];
    }

    public function getDocumentGroupKeys(int $userId): array
    {
        return [];
    }

    public function getDocumentFileInfo(int $userId, int $fileId): array
    {
        return ['chunks' => 0, 'groupKey' => null];
    }

    public function getFileIdsByGroupKey(int $userId, string $groupKey): array
    {
        return [];
    }

    public function getFilesWithChunksByGroupKey(int $userId, string $groupKey): array
    {
        return [];
    }

    public function getFilesWithChunks(int $userId): array
    {
        return [];
    }

    public function getGlobalDocumentStats(int $topLimit = 10): array
    {
        return ['totalUsers' => 0, 'totalFiles' => 0, 'totalChunks' => 0, 'topUsers' => []];
    }

    public function getMemoriesCollectionInfo(): array
    {
        return [
            'exists' => true,
            'vector_dim' => 1024,
            'points_count' => 0,
            'distance' => 'Cosine',
        ];
    }

    public function recreateMemoriesCollection(int $vectorDimension, ?string $namespace = null): void
    {
        $this->logger->info('QdrantClientMock: recreateMemoriesCollection', [
            'vector_dim' => $vectorDimension,
            'namespace' => $namespace,
        ]);
    }

    // --- Health & Info ---

    public function healthCheck(): bool
    {
        return false;
    }

    public function getHealthDetails(): array
    {
        return [
            'status' => 'mock',
            'service' => 'qdrant-direct (mock)',
            'version' => '0.0.0-mock',
            'qdrant' => ['status' => 'mock', 'collections_count' => 0],
        ];
    }

    public function isAvailable(): bool
    {
        return false;
    }

    public function refreshHealth(): bool
    {
        return false;
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function getCollectionInfo(): array
    {
        return ['status' => 'mock', 'points_count' => 0, 'vectors_count' => 0];
    }

    public function getServiceInfo(): array
    {
        return ['service' => 'qdrant-direct', 'version' => '0.0.0-mock', 'status' => 'mock', 'collection' => []];
    }
}
