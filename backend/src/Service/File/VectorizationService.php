<?php

namespace App\Service\File;

use App\AI\Provider\Concerns\PutsTimeLimitBack;
use App\AI\Service\AiEmbeddingExecutor;
use App\AI\Service\AiFacade;
use App\Entity\User;
use App\Service\File\Index\IndexedPart;
use App\Service\ModelConfigService;
use App\Service\RAG\VectorStorage\DTO\VectorChunk;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Vectorization Service.
 *
 * Converts text chunks into vector embeddings and stores them in the configured vector storage.
 * Uses configurable embedding models from BCONFIG/BMODELS tables.
 */
final readonly class VectorizationService
{
    use PutsTimeLimitBack;

    private const VECTOR_DIMENSION = 1024;

    /**
     * One embedBatch / storeChunkBatch window. A 3 MB handbook can produce
     * hundreds of chunks; embedding them all in one request OOMs PHP (HTTP 500).
     * Windows of 8 keep a slow local Ollama embed from sitting on one HTTP
     * call until PHP's max_execution_time kills the upload.
     */
    private const EMBED_BATCH_SIZE = 8;

    /**
     * Per-window PHP budget. FrankenPHP's max_execution_time is wall-clock;
     * a one-time set_time_limit(0) does not disable it. Re-arming each window
     * resets the counter the way the long-running provider poll loops do.
     */
    private const WINDOW_TIME_BUDGET_SECONDS = 120;

    /** Desktop project knowledge folders. Index must use the same VECTORIZE default as search. */
    public const DESKTOP_GROUP_PREFIX = 'DESKTOP:';

    public function __construct(
        private AiFacade $aiFacade,
        private TextChunker $textChunker,
        private ModelConfigService $modelConfigService,
        private VectorStorageFacade $vectorStorage,
        private RateLimitService $rateLimitService,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Vectorize file content and store in RAG database.
     *
     * @param string                             $fileText         Extracted text from file
     * @param int                                $userId           User ID
     * @param int                                $messageId        Message ID
     * @param string                             $groupKey         Custom grouping key (e.g., 'PRODUCTHELP', 'DOWNLOADS')
     * @param int                                $fileType         File type (0=text, 1=image, 2=audio/video, 3=pdf, 4=doc, etc.)
     * @param string|null                        $markdown         When set, chunks with {@see TextChunker::chunkifyMarkdown()}
     * @param int|null                           $embeddingModelId Catalog-resolved BID; null uses account VECTORIZE. Ignored for DESKTOP: folders.
     * @param (\Closure(IndexedPart): bool)|null $pause            asked after every stored window; true stops there and answers with the `rest`
     *
     * @return array ['success' => bool, 'chunks_created' => int, 'error' => string|null, 'provider' => string, 'rest' => \Iterator|null, 'part' => IndexedPart|null]
     */
    public function vectorizeAndStore(
        string $fileText,
        int $userId,
        int $messageId,
        string $groupKey = 'DEFAULT',
        int $fileType = 0,
        ?string $markdown = null,
        ?int $embeddingModelId = null,
        ?\Closure $pause = null,
    ): array {
        if (empty($fileText)) {
            $this->logger->warning('VectorizationService: Empty text, skipping', [
                'user_id' => $userId,
                'message_id' => $messageId,
            ]);

            return $this->failed('Empty text');
        }

        $result = $this->indexChunks(
            $this->chunksOf($fileText, $markdown),
            $userId,
            $messageId,
            $groupKey,
            $fileType,
            $embeddingModelId,
            $pause,
        );
        // A file is searchable as a whole or not at all.
        if (!$result['success'] && ($result['part']->stored ?? 0) > 0) {
            $this->rollBack($userId, $messageId);
        }

        return $result;
    }

    /**
     * Embeds and stores chunks one window at a time, so the memory it takes
     * does not depend on how many there are. The keys of `$chunks` are the
     * positions of the chunks in the file.
     *
     * What was stored before an error stays: the caller either goes on from
     * there or deletes it.
     *
     * @param \Iterator<int, array{content: string, start_line: int, end_line: int}> $chunks started, and not rewound
     * @param (\Closure(IndexedPart): bool)|null                                     $pause  asked after every stored window; true stops there
     * @param string|null                                                            $store  the vector store that has the beginning of the file
     *
     * @return array{success: bool, chunks_created: int, error: string|null, provider: string, rest: \Iterator|null, part: IndexedPart|null}
     */
    public function indexChunks(
        \Iterator $chunks,
        int $userId,
        int $fileId,
        string $groupKey,
        int $fileType,
        ?int $embeddingModelId,
        ?\Closure $pause = null,
        ?string $store = null,
    ): array {
        $timeLimitBefore = (int) ini_get('max_execution_time');
        $part = null;
        try {
            $this->extendExecutionTime();

            $embeddingModelId = $this->resolveEmbeddingModelId($embeddingModelId, $groupKey, $userId);
            if (!$embeddingModelId) {
                $this->logger->error('VectorizationService: No embedding model configured');

                return $this->failed('No embedding model configured');
            }
            $model = $this->em->getRepository('App\Entity\Model')->find($embeddingModelId);
            if (!$model) {
                $this->logger->error('VectorizationService: Model not found', ['model_id' => $embeddingModelId]);

                return $this->failed('Model not found');
            }
            if (!self::hasMore($chunks)) {
                $this->logger->warning('VectorizationService: No chunks created');

                return $this->failed('No chunks created');
            }

            $part = new IndexedPart(
                $embeddingModelId,
                strtolower($model->getService()), // BSERVICE, e.g. 'ollama'
                $model->getProviderId(), // BPROVID holds the name the provider knows, e.g. 'bge-m3'
                $store ?? $this->vectorStorage->getProviderName(),
            );
            $this->logger->info('VectorizationService: Starting vectorization', [
                'user_id' => $userId,
                'message_id' => $fileId,
                'model_id' => $embeddingModelId,
                'model_name' => $part->modelName,
                'provider' => $part->provider,
                'group_key' => $groupKey,
                'storage_provider' => $this->vectorStorage->getProviderName(),
            ]);

            $paused = false;
            while (!$paused && self::hasMore($chunks)) {
                $this->extendExecutionTime();
                if (function_exists('connection_aborted') && connection_aborted()) {
                    if (null === $pause) {
                        throw new \RuntimeException('Indexing was cancelled');
                    }
                    $paused = true;
                    break;
                }
                $this->indexWindow($this->nextWindow($chunks), $part, $userId, $fileId, $groupKey, $fileType);
                $paused = null !== $pause && $pause($part);
            }

            return $this->finished($part, $paused && self::hasMore($chunks) ? $chunks : null, $userId, $fileId);
        } catch (\Throwable $e) {
            $this->logger->error('VectorizationService: Vectorization failed', [
                'user_id' => $userId,
                'message_id' => $fileId,
                'error' => $e->getMessage(),
            ]);

            return ['part' => $part] + $this->failed($e->getMessage());
        } finally {
            $this->putTimeLimitBack($timeLimitBefore);
        }
    }

    /**
     * Markdown path when an extractor returned md. Its chunks come as a list:
     * a short one still joins the one before it.
     *
     * @return \Iterator<int, array{content: string, start_line: int, end_line: int}>
     */
    public function chunksOf(string $text, ?string $markdown): \Iterator
    {
        if (null !== $markdown && '' !== trim($markdown)) {
            $chunks = $this->textChunker->chunkifyMarkdown($markdown);
            if ([] !== $chunks) {
                return new \ArrayIterator($chunks);
            }
        }

        return $this->textChunker->eachChunk($text);
    }

    /**
     * @param \Iterator<int, array{content: string, start_line: int, end_line: int}> $chunks
     *
     * @return array<int, array{content: string, start_line: int, end_line: int}>
     */
    private function nextWindow(\Iterator $chunks): array
    {
        $window = [];
        while (\count($window) < self::EMBED_BATCH_SIZE && self::hasMore($chunks)) {
            $window[$chunks->key()] = $chunks->current();
            $chunks->next();
        }

        return $window;
    }

    /**
     * @param \Iterator<int, mixed> $chunks
     *
     * @phpstan-impure
     */
    private static function hasMore(\Iterator $chunks): bool
    {
        return $chunks->valid();
    }

    /**
     * @param array<int, array{content: string, start_line: int, end_line: int}> $window
     */
    private function indexWindow(array $window, IndexedPart $part, int $userId, int $fileId, string $groupKey, int $fileType): void
    {
        $embedded = $this->embedChunksResilient(array_map(static fn (array $chunk): string => $chunk['content'], $window), $userId, $part->provider, $part->modelName);
        $part->promptTokens += $embedded['usage']['prompt_tokens'];
        $part->totalTokens += $embedded['usage']['total_tokens'];
        $part->failed += $embedded['failed'];

        $points = [];
        foreach ($window as $index => $chunk) {
            ++$part->seen;
            $part->inputBytes += strlen($chunk['content']);
            $embedding = $embedded['embeddings'][$index] ?? [];
            if (empty($embedding)) {
                $this->logger->warning('VectorizationService: Empty embedding returned', [
                    'chunk_start' => $chunk['start_line'],
                ]);
                continue;
            }

            $points[] = new VectorChunk(
                userId: $userId,
                fileId: $fileId,
                groupKey: $groupKey,
                fileType: $fileType,
                chunkIndex: $index,
                startLine: $chunk['start_line'],
                endLine: $chunk['end_line'],
                text: $chunk['content'],
                vector: array_map('floatval', $this->fitDimension($embedding, $part->provider, $part->modelName)),
                embeddingModelId: $part->modelId,
                embeddingProvider: $part->provider,
                embeddingModelName: $part->modelName,
                vectorDim: self::VECTOR_DIMENSION,
            );
        }
        if ([] !== $points) {
            // The facade turns to MariaDB while Qdrant is away. Half of a file there would never be found.
            if ($part->store !== $this->vectorStorage->getProviderName()) {
                throw new \RuntimeException('The vector store that has the beginning of the file is away');
            }
            // Qdrant answers a store that is away with a lower count, not with an exception.
            if ($this->vectorStorage->storeChunkBatch($points) < \count($points)) {
                throw new \RuntimeException('The vector store did not take all chunks');
            }
            $part->stored += \count($points);
        }
    }

    /**
     * @param \Iterator<int, array{content: string, start_line: int, end_line: int}>|null $rest what a pause left
     *
     * @return array{success: bool, chunks_created: int, error: string|null, provider: string, rest: \Iterator|null, part: IndexedPart|null}
     */
    private function finished(IndexedPart $part, ?\Iterator $rest, int $userId, int $fileId): array
    {
        if ($part->failed > 0) {
            $this->logger->warning('VectorizationService: some chunks could not be embedded and were skipped', [
                'user_id' => $userId,
                'message_id' => $fileId,
                'failed' => $part->failed,
                'total' => $part->seen,
            ]);
        }

        $user = $this->em->getRepository(User::class)->find($userId);
        if ($user) {
            \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, 'EMBEDDINGS', [
                'usage' => ['prompt_tokens' => $part->promptTokens, 'total_tokens' => $part->totalTokens],
                'provider' => $part->provider,
                'model' => $part->modelName,
                'model_id' => $part->modelId,
                'input_bytes' => $part->inputBytes,
                'source' => 'VECTORIZATION',
            ]);
        }

        // #1344: "had chunks to embed but stored none" is a failure, so that
        // no caller marks a file searchable that has nothing in the index.
        // With a rest left, the caller decides once all of it is done.
        if (0 === $part->stored && null === $rest) {
            $this->logger->error('VectorizationService: no chunks embedded', [
                'user_id' => $userId,
                'message_id' => $fileId,
                'chunk_count' => $part->seen,
                'failed_embeddings' => $part->failed,
            ]);

            return ['part' => $part] + $this->failed('No chunks could be embedded (all embeddings empty or failed)');
        }

        $this->logger->info('VectorizationService: Vectorization complete', [
            'user_id' => $userId,
            'message_id' => $fileId,
            'chunks_created' => $part->stored,
            'more_to_do' => null !== $rest,
            'provider' => $this->vectorStorage->getProviderName(),
        ]);

        return [
            'success' => true,
            'chunks_created' => $part->stored,
            'error' => null,
            'provider' => $this->vectorStorage->getProviderName(),
            'rest' => $rest,
            'part' => $part,
        ];
    }

    /**
     * @return array{success: bool, chunks_created: int, error: string|null, provider: string, rest: null, part: IndexedPart|null}
     */
    private function failed(string $error): array
    {
        return [
            'success' => false,
            'chunks_created' => 0,
            'error' => $error,
            'provider' => $this->vectorStorage->getProviderName(),
            'rest' => null,
            'part' => null,
        ];
    }

    private function rollBack(int $userId, int $fileId): void
    {
        try {
            $this->vectorStorage->deleteByFile($userId, $fileId);
        } catch (\Throwable $cleanup) {
            $this->logger->error('VectorizationService: failed to roll back partial index', [
                'user_id' => $userId,
                'message_id' => $fileId,
                'error' => $cleanup->getMessage(),
            ]);
        }
    }

    /**
     * Cut or pad a vector to the size the storage expects.
     *
     * @param array<float> $embedding
     *
     * @return array<float>
     */
    private function fitDimension(array $embedding, string $provider, string $modelName): array
    {
        $length = count($embedding);
        if (self::VECTOR_DIMENSION === $length) {
            return $embedding;
        }

        $this->logger->warning('VectorizationService: Embedding dimension mismatch', [
            'expected' => self::VECTOR_DIMENSION,
            'actual' => $length,
            'model' => $modelName,
            'provider' => $provider,
        ]);

        return $length > self::VECTOR_DIMENSION
            ? array_slice($embedding, 0, self::VECTOR_DIMENSION)
            : array_pad($embedding, self::VECTOR_DIMENSION, 0.0);
    }

    /**
     * Embed chunk texts in windows of {@see EMBED_BATCH_SIZE}.
     *
     * @param array<int, string> $chunkTexts
     *
     * @return array{embeddings: array<int, array<float>>, usage: array{prompt_tokens: int, total_tokens: int}, failed: int}
     */
    private function embedChunksResilient(array $chunkTexts, int $userId, string $provider, string $modelName): array
    {
        $embeddings = [];
        $usage = ['prompt_tokens' => 0, 'total_tokens' => 0];
        $failed = 0;

        foreach (array_chunk($chunkTexts, self::EMBED_BATCH_SIZE, true) as $window) {
            $this->extendExecutionTime();
            $part = $this->embedWindowResilient($window, $userId, $provider, $modelName);
            foreach ($part['embeddings'] as $i => $vector) {
                $embeddings[$i] = $vector;
            }
            $usage['prompt_tokens'] += $part['usage']['prompt_tokens'];
            $usage['total_tokens'] += $part['usage']['total_tokens'];
            $failed += $part['failed'];
        }

        return ['embeddings' => $embeddings, 'usage' => $usage, 'failed' => $failed];
    }

    /**
     * @param array<int, string> $chunkTexts
     *
     * @return array{embeddings: array<int, array<float>>, usage: array{prompt_tokens: int, total_tokens: int}, failed: int}
     */
    private function embedWindowResilient(array $chunkTexts, int $userId, string $provider, string $modelName): array
    {
        $options = ['model' => $modelName, 'provider' => $provider, 'usage_action' => 'EMBEDDINGS', 'usage_source' => 'VECTORIZATION', AiEmbeddingExecutor::OPTION_CACHE => false];

        try {
            $batch = $this->aiFacade->embedBatch(array_values($chunkTexts), $userId, $provider, $options);
            $embeddings = $this->reindexWindowEmbeddings($chunkTexts, $batch['embeddings']);

            if (count($embeddings) === count($chunkTexts) && !$this->hasInvalidVector($embeddings)) {
                return [
                    'embeddings' => $embeddings,
                    'usage' => $batch['usage'],
                    'failed' => 0,
                ];
            }

            $this->logger->warning('VectorizationService: batch embedding incomplete/invalid, falling back to per-chunk', [
                'expected' => count($chunkTexts),
                'returned' => count($batch['embeddings']),
                'provider' => $provider,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('VectorizationService: batch embedding failed, falling back to per-chunk', [
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);
        }

        $embeddings = [];
        $usage = ['prompt_tokens' => 0, 'total_tokens' => 0];
        $failed = 0;

        foreach ($chunkTexts as $i => $text) {
            if ('' === trim($text)) {
                $embeddings[$i] = [];
                continue;
            }

            try {
                $result = $this->aiFacade->embed($text, $userId, $options);
                $vector = $result['embedding'];

                if (empty($vector) || $this->vectorHasInvalidValue($vector)) {
                    $embeddings[$i] = [];
                    ++$failed;
                    $this->logger->warning('VectorizationService: skipping chunk with invalid embedding', ['chunk_index' => $i]);
                    continue;
                }

                $embeddings[$i] = $vector;
                $usage['prompt_tokens'] += (int) $result['usage']['prompt_tokens'];
                $usage['total_tokens'] += (int) $result['usage']['total_tokens'];
            } catch (\Throwable $e) {
                $embeddings[$i] = [];
                ++$failed;
                $this->logger->warning('VectorizationService: chunk embedding failed, skipping', [
                    'chunk_index' => $i,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['embeddings' => $embeddings, 'usage' => $usage, 'failed' => $failed];
    }

    /**
     * @param array<int, string>             $chunkTexts
     * @param array<int, array<float>|mixed> $vectors
     *
     * @return array<int, array<float>>
     */
    private function reindexWindowEmbeddings(array $chunkTexts, array $vectors): array
    {
        $out = [];
        $values = array_values($vectors);
        $i = 0;
        foreach (array_keys($chunkTexts) as $key) {
            $vector = $values[$i] ?? [];
            $out[$key] = \is_array($vector) ? $vector : [];
            ++$i;
        }

        return $out;
    }

    /**
     * True if any vector in the list is empty or contains a non-finite (NaN/Inf) value.
     *
     * @param array<int, array<float>> $vectors
     */
    private function hasInvalidVector(array $vectors): bool
    {
        foreach ($vectors as $vector) {
            if (empty($vector) || $this->vectorHasInvalidValue($vector)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True if a single vector contains a non-finite (NaN/Inf) value.
     *
     * @param array<float> $vector
     */
    private function vectorHasInvalidValue(array $vector): bool
    {
        foreach ($vector as $value) {
            if (!is_finite((float) $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Re-arm the PHP execution-time limit for one embed/store window.
     *
     * Under FrankenPHP max_execution_time is wall-clock and a one-time
     * set_time_limit(0) does not disable it. set_time_limit() resets the
     * counter from zero. Guarded because the function can be disabled.
     */
    private function extendExecutionTime(int $seconds = self::WINDOW_TIME_BUDGET_SECONDS): void
    {
        if (\function_exists('set_time_limit')) {
            set_time_limit(max(30, $seconds));
        }
    }

    /**
     * Desktop folders always use DEFAULTMODEL.VECTORIZE — the same model
     * {@see \App\Service\Memory\UserMemoryService::embedUserQuery} uses for search.
     * A project EMBED hint must not open a second vector space.
     */
    public function resolveEmbeddingModelId(?int $requested, string $groupKey, int $userId): ?int
    {
        $desktopFolder = str_starts_with($groupKey, self::DESKTOP_GROUP_PREFIX);
        if ($desktopFolder) {
            if (null !== $requested) {
                $this->logger->info('VectorizationService: ignoring vectorize_model for desktop folder; using VECTORIZE (same as search)', [
                    'user_id' => $userId,
                    'group_key' => $groupKey,
                    'ignored_model_id' => $requested,
                ]);
            }

            return $this->modelConfigService->getDefaultModel('VECTORIZE', $userId);
        }

        return $requested ?? $this->modelConfigService->getDefaultModel('VECTORIZE', $userId);
    }
}
