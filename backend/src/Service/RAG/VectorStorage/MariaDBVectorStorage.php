<?php

declare(strict_types=1);

namespace App\Service\RAG\VectorStorage;

use App\Repository\RagDocumentRepository;
use App\Service\RAG\VectorStorage\DTO\SearchQuery;
use App\Service\RAG\VectorStorage\DTO\SearchResult;
use App\Service\RAG\VectorStorage\DTO\StorageStats;
use App\Service\RAG\VectorStorage\DTO\VectorChunk;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class MariaDBVectorStorage implements VectorStorageInterface
{
    private const INSERT_BATCH_SIZE = 100;

    public function __construct(
        private RagDocumentRepository $ragRepository,
        private Connection $connection,
    ) {
    }

    public function storeChunk(VectorChunk $chunk): string
    {
        // Use native SQL for vector storage (Doctrine doesn't handle VECTOR type well)
        $sql = <<<'SQL'
            INSERT INTO BRAG (BUID, BMID, BGROUPKEY, BTYPE, BSTART, BEND, BTEXT, BEMBED, BCREATED)
            VALUES (:userId, :fileId, :groupKey, :fileType, :startLine, :endLine, :text, VEC_FromText(:vector), :created)
        SQL;

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $chunk->userId);
        $stmt->bindValue('fileId', $chunk->fileId);
        $stmt->bindValue('groupKey', $chunk->groupKey);
        $stmt->bindValue('fileType', $chunk->fileType);
        $stmt->bindValue('startLine', $chunk->startLine);
        $stmt->bindValue('endLine', $chunk->endLine);
        $stmt->bindValue('text', $chunk->text);
        $stmt->bindValue('vector', '['.implode(',', $chunk->vector).']');
        $stmt->bindValue('created', $chunk->getCreatedTimestamp());
        $stmt->executeStatement();

        return (string) $this->connection->lastInsertId();
    }

    public function storeChunkBatch(array $chunks): int
    {
        if (empty($chunks)) {
            return 0;
        }

        $stored = 0;
        $this->connection->beginTransaction();

        try {
            foreach (array_chunk($chunks, self::INSERT_BATCH_SIZE) as $batch) {
                $valueRows = [];
                $params = [];

                foreach ($batch as $index => $chunk) {
                    $suffix = '_'.$index;
                    $valueRows[] = '(:userId'.$suffix.', :fileId'.$suffix.', :groupKey'.$suffix
                        .', :fileType'.$suffix.', :startLine'.$suffix.', :endLine'.$suffix
                        .', :text'.$suffix.', VEC_FromText(:vector'.$suffix.'), :created'.$suffix.')';

                    $params['userId'.$suffix] = $chunk->userId;
                    $params['fileId'.$suffix] = $chunk->fileId;
                    $params['groupKey'.$suffix] = $chunk->groupKey;
                    $params['fileType'.$suffix] = $chunk->fileType;
                    $params['startLine'.$suffix] = $chunk->startLine;
                    $params['endLine'.$suffix] = $chunk->endLine;
                    $params['text'.$suffix] = $chunk->text;
                    $params['vector'.$suffix] = '['.implode(',', $chunk->vector).']';
                    $params['created'.$suffix] = $chunk->getCreatedTimestamp();
                }

                $sql = <<<'SQL'
                    INSERT INTO BRAG (BUID, BMID, BGROUPKEY, BTYPE, BSTART, BEND, BTEXT, BEMBED, BCREATED)
                    VALUES
                    SQL;
                $stmt = $this->connection->prepare($sql."\n".implode(",\n", $valueRows));
                foreach ($params as $name => $value) {
                    $stmt->bindValue($name, $value);
                }

                $stored += $stmt->executeStatement();
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        return $stored;
    }

    public function deleteByFile(int $userId, int $fileId, bool $orFail = false): int
    {
        $sql = 'DELETE FROM BRAG WHERE BUID = :userId AND BMID = :fileId';
        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $userId);
        $stmt->bindValue('fileId', $fileId);

        return $stmt->executeStatement();
    }

    public function keepFirstChunks(int $userId, int $fileId, int $keep): int
    {
        $extra = $this->getFileChunkInfo($userId, $fileId)['chunks'] - $keep;
        if ($extra <= 0) {
            return 0;
        }
        $stmt = $this->connection->prepare('DELETE FROM BRAG WHERE BUID = :userId AND BMID = :fileId ORDER BY BID DESC LIMIT :extra');
        $stmt->bindValue('userId', $userId, ParameterType::INTEGER);
        $stmt->bindValue('fileId', $fileId, ParameterType::INTEGER);
        $stmt->bindValue('extra', $extra, ParameterType::INTEGER);

        return $stmt->executeStatement();
    }

    public function deleteByFiles(int $userId, array $fileIds): int
    {
        if ([] === $fileIds) {
            return 0;
        }

        return (int) $this->connection->executeStatement(
            'DELETE FROM BRAG WHERE BUID = :userId AND BMID IN (:fileIds)',
            ['userId' => $userId, 'fileIds' => $fileIds],
            ['userId' => ParameterType::INTEGER, 'fileIds' => ArrayParameterType::INTEGER],
        );
    }

    public function deleteByGroupKey(int $userId, string $groupKey): int
    {
        $sql = 'DELETE FROM BRAG WHERE BUID = :userId AND BGROUPKEY = :groupKey';
        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $userId);
        $stmt->bindValue('groupKey', $groupKey);

        return $stmt->executeStatement();
    }

    public function deleteAllForUser(int $userId): int
    {
        $sql = 'DELETE FROM BRAG WHERE BUID = :userId';
        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $userId);

        return $stmt->executeStatement();
    }

    public function search(SearchQuery $query): array
    {
        $vectorStr = '['.implode(',', $query->vector).']';
        $maxDistance = 1.0 - $query->minScore;
        $legacy = $query->isLegacyOwnFilter();
        $ownerSelect = $legacy ? '' : ",\n                r.BUID as owner_id";

        $sql = <<<SQL
            SELECT
                r.BID as chunk_id,
                r.BMID as file_id,
                r.BGROUPKEY as group_key,
                r.BTEXT as text,
                r.BSTART as start_line,
                r.BEND as end_line,
                VEC_DISTANCE_COSINE(r.BEMBED, VEC_FromText(:vector)) as distance,
                f.BFILENAME as file_name,
                f.BFILEMIME as mime_type{$ownerSelect}
            FROM BRAG r
            LEFT JOIN BFILES f ON r.BMID = f.BID
            WHERE 
        SQL;

        $filter = $legacy ? null : RagScopeFilter::mariaDbWhere($query);
        if (null === $filter) {
            $sql .= 'r.BUID = :userId';
            if (null !== $query->groupKey) {
                $sql .= ' AND r.BGROUPKEY = :groupKey';
            }
        } else {
            $sql .= $filter['sql'];
        }

        $sql .= <<<'SQL'
            HAVING distance <= :maxDistance
            ORDER BY distance ASC
            LIMIT :limit
        SQL;

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('vector', $vectorStr);
        $stmt->bindValue('maxDistance', $maxDistance);
        $stmt->bindValue('limit', $query->limit, ParameterType::INTEGER);

        if (null === $filter) {
            $stmt->bindValue('userId', $query->userId);
            if (null !== $query->groupKey) {
                $stmt->bindValue('groupKey', $query->groupKey);
            }
        } else {
            foreach ($filter['params'] as $name => $value) {
                $stmt->bindValue($name, $value);
            }
        }

        $results = $stmt->executeQuery()->fetchAllAssociative();

        return array_map(
            function (array $row) use ($query, $legacy): SearchResult {
                $ownerId = $legacy ? $query->userId : (int) ($row['owner_id'] ?? $query->userId);

                return new SearchResult(
                    chunkId: (int) $row['chunk_id'],
                    fileId: (int) $row['file_id'],
                    groupKey: $row['group_key'],
                    text: $row['text'],
                    score: 1.0 - (float) $row['distance'],
                    startLine: (int) $row['start_line'],
                    endLine: (int) $row['end_line'],
                    fileName: $row['file_name'],
                    mimeType: $row['mime_type'],
                    ownerId: $ownerId,
                    shared: $ownerId !== $query->userId,
                );
            },
            $results
        );
    }

    public function findSimilar(int $userId, int|string $sourceChunkId, int $limit = 10, float $minScore = 0.3): array
    {
        $intChunkId = (int) $sourceChunkId;

        // Get source chunk's vector first
        $sourceDoc = $this->ragRepository->find($intChunkId);
        if (!$sourceDoc) {
            return [];
        }

        // Use existing search with source vector
        $query = new SearchQuery(
            userId: $userId,
            vector: $sourceDoc->getEmbedding(),
            groupKey: null, // Search across all groups
            limit: $limit + 1, // +1 to exclude self
            minScore: $minScore,
        );

        $results = $this->search($query);

        // Filter out the source chunk itself and re-index so JSON serialization produces an array
        return array_values(array_filter(
            $results,
            fn (SearchResult $r) => $r->chunkId !== $intChunkId
        ));
    }

    public function getStats(int $userId): StorageStats
    {
        $sql = <<<'SQL'
            SELECT
                COUNT(*) as total_chunks,
                COUNT(DISTINCT BMID) as total_files,
                COUNT(DISTINCT BGROUPKEY) as total_groups
            FROM BRAG
            WHERE BUID = :userId
        SQL;

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $userId);
        $result = $stmt->executeQuery()->fetchAssociative();

        // Get chunks by group
        $groupSql = <<<'SQL'
            SELECT BGROUPKEY, COUNT(*) as count
            FROM BRAG
            WHERE BUID = :userId
            GROUP BY BGROUPKEY
        SQL;

        $groupStmt = $this->connection->prepare($groupSql);
        $groupStmt->bindValue('userId', $userId);
        $groupResults = $groupStmt->executeQuery()->fetchAllAssociative();

        $chunksByGroup = [];
        foreach ($groupResults as $row) {
            $chunksByGroup[$row['BGROUPKEY']] = (int) $row['count'];
        }

        return new StorageStats(
            totalChunks: (int) $result['total_chunks'],
            totalFiles: (int) $result['total_files'],
            totalGroups: (int) $result['total_groups'],
            chunksByGroup: $chunksByGroup,
        );
    }

    public function getGroupKeys(int $userId): array
    {
        return $this->ragRepository->findDistinctGroupKeysByUser($userId);
    }

    public function updateGroupKey(int $userId, int $fileId, string $newGroupKey): int
    {
        $sql = <<<'SQL'
            UPDATE BRAG
            SET BGROUPKEY = :groupKey
            WHERE BUID = :userId AND BMID = :fileId
        SQL;

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('groupKey', $newGroupKey);
        $stmt->bindValue('userId', $userId);
        $stmt->bindValue('fileId', $fileId);

        return $stmt->executeStatement();
    }

    public function getFileChunkInfo(int $userId, int $fileId): array
    {
        $sql = <<<'SQL'
            SELECT COUNT(*) as chunks, MIN(BGROUPKEY) as group_key
            FROM BRAG
            WHERE BUID = :userId AND BMID = :fileId
        SQL;

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $userId);
        $stmt->bindValue('fileId', $fileId);
        $result = $stmt->executeQuery()->fetchAssociative();

        return [
            'chunks' => (int) ($result['chunks'] ?? 0),
            'groupKey' => $result['group_key'] ?? null,
        ];
    }

    public function getFileIdsByGroupKey(int $userId, string $groupKey): array
    {
        $sql = <<<'SQL'
            SELECT DISTINCT BMID as file_id
            FROM BRAG
            WHERE BUID = :userId AND BGROUPKEY = :groupKey
        SQL;

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $userId);
        $stmt->bindValue('groupKey', $groupKey);
        $rows = $stmt->executeQuery()->fetchAllAssociative();

        return array_map(fn (array $row) => (int) $row['file_id'], $rows);
    }

    /**
     * Get files with chunk counts for a specific group key.
     * More efficient than getFilesWithChunks + filtering.
     *
     * @return array<int, array{chunks: int, groupKey: string}> Map of fileId => info
     */
    public function getFilesWithChunksByGroupKey(int $userId, string $groupKey): array
    {
        $sql = <<<'SQL'
            SELECT BMID as file_id, COUNT(*) as chunks
            FROM BRAG
            WHERE BUID = :userId AND BGROUPKEY = :groupKey
            GROUP BY BMID
        SQL;

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $userId);
        $stmt->bindValue('groupKey', $groupKey);
        $rows = $stmt->executeQuery()->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['file_id']] = [
                'chunks' => (int) $row['chunks'],
                'groupKey' => $groupKey,
            ];
        }

        return $result;
    }

    public function getFilesWithChunks(int $userId): array
    {
        $sql = <<<'SQL'
            SELECT BMID as file_id, COUNT(*) as chunks, MIN(BGROUPKEY) as group_key
            FROM BRAG
            WHERE BUID = :userId
            GROUP BY BMID
        SQL;

        $stmt = $this->connection->prepare($sql);
        $stmt->bindValue('userId', $userId);
        $rows = $stmt->executeQuery()->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['file_id']] = [
                'chunks' => (int) $row['chunks'],
                'groupKey' => $row['group_key'],
            ];
        }

        return $result;
    }

    public function getGlobalStats(int $topLimit = 10): array
    {
        $totals = $this->connection
            ->executeQuery('SELECT COUNT(*) AS total_chunks, COUNT(DISTINCT BUID) AS total_users, COUNT(DISTINCT BUID, BMID) AS total_files FROM BRAG')
            ->fetchAssociative();

        $stmt = $this->connection->prepare(<<<'SQL'
            SELECT BUID AS user_id, COUNT(*) AS chunks, COUNT(DISTINCT BMID) AS files
            FROM BRAG
            GROUP BY BUID
            ORDER BY chunks DESC
            LIMIT :limit
        SQL);
        $stmt->bindValue('limit', max(0, $topLimit), ParameterType::INTEGER);
        $rows = $stmt->executeQuery()->fetchAllAssociative();

        $topUsers = array_map(fn (array $row) => [
            'userId' => (int) $row['user_id'],
            'chunks' => (int) $row['chunks'],
            'files' => (int) $row['files'],
        ], $rows);

        return [
            'totalUsers' => (int) ($totals['total_users'] ?? 0),
            'totalFiles' => (int) ($totals['total_files'] ?? 0),
            'totalChunks' => (int) ($totals['total_chunks'] ?? 0),
            'topUsers' => $topUsers,
        ];
    }

    public function isAvailable(): bool
    {
        try {
            $this->connection->executeQuery('SELECT 1');

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    public function getProviderName(): string
    {
        return 'mariadb';
    }

    public function findChunk(int $userId, int|string $chunkId): ?SearchResult
    {
        if (!is_numeric($chunkId)) {
            return null;
        }

        $sql = <<<'SQL'
            SELECT
                r.BID as chunk_id,
                r.BMID as file_id,
                r.BGROUPKEY as group_key,
                r.BTEXT as text,
                r.BSTART as start_line,
                r.BEND as end_line,
                r.BUID as owner_id,
                f.BFILENAME as file_name
            FROM BRAG r
            LEFT JOIN BFILES f ON r.BMID = f.BID
            WHERE r.BID = :id
            LIMIT 1
        SQL;

        $row = $this->connection->fetchAssociative($sql, [
            'id' => (int) $chunkId,
        ]);
        if (!is_array($row)) {
            return null;
        }

        $ownerId = (int) $row['owner_id'];

        return new SearchResult(
            chunkId: (int) $row['chunk_id'],
            fileId: (int) $row['file_id'],
            groupKey: (string) $row['group_key'],
            text: (string) $row['text'],
            score: 0.0,
            startLine: (int) $row['start_line'],
            endLine: (int) $row['end_line'],
            fileName: is_string($row['file_name'] ?? null) ? $row['file_name'] : null,
            ownerId: $ownerId,
            shared: $ownerId !== $userId,
        );
    }
}
