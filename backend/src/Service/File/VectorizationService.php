<?php

namespace App\Service\File;

use App\AI\Provider\Concerns\PutsTimeLimitBack;
use App\AI\Service\AiFacade;
use App\Entity\User;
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
     * @param string      $fileText         Extracted text from file
     * @param int         $userId           User ID
     * @param int         $messageId        Message ID
     * @param string      $groupKey         Custom grouping key (e.g., 'PRODUCTHELP', 'DOWNLOADS')
     * @param int         $fileType         File type (0=text, 1=image, 2=audio/video, 3=pdf, 4=doc, etc.)
     * @param string|null $markdown         When set, chunks with {@see TextChunker::chunkifyMarkdown()}
     * @param int|null    $embeddingModelId Catalog-resolved BID; null uses account VECTORIZE. Ignored for DESKTOP: folders.
     *
     * @return array ['success' => bool, 'chunks_created' => int, 'error' => string|null, 'provider' => string]
     */
    public function vectorizeAndStore(
        string $fileText,
        int $userId,
        int $messageId,
        string $groupKey = 'DEFAULT',
        int $fileType = 0,
        ?string $markdown = null,
        ?int $embeddingModelId = null,
    ): array {
        if (empty($fileText)) {
            $this->logger->warning('VectorizationService: Empty text, skipping', [
                'user_id' => $userId,
                'message_id' => $messageId,
            ]);

            return [
                'success' => false,
                'chunks_created' => 0,
                'error' => 'Empty text',
                'provider' => $this->vectorStorage->getProviderName(),
            ];
        }

        $persistedAny = false;
        $timeLimitBefore = (int) ini_get('max_execution_time');
        try {
            $this->extendExecutionTime();

            $embeddingModelId = $this->resolveEmbeddingModelId($embeddingModelId, $groupKey, $userId);

            if (!$embeddingModelId) {
                $this->logger->error('VectorizationService: No embedding model configured');

                return [
                    'success' => false,
                    'chunks_created' => 0,
                    'error' => 'No embedding model configured',
                    'provider' => $this->vectorStorage->getProviderName(),
                ];
            }

            // Get model details (name, provider)
            $model = $this->em->getRepository('App\Entity\Model')->find($embeddingModelId);
            if (!$model) {
                $this->logger->error('VectorizationService: Model not found', ['model_id' => $embeddingModelId]);

                return [
                    'success' => false,
                    'chunks_created' => 0,
                    'error' => 'Model not found',
                    'provider' => $this->vectorStorage->getProviderName(),
                ];
            }

            $modelName = $model->getProviderId(); // BPROVID contains the actual model name (e.g., 'bge-m3')
            $provider = strtolower($model->getService()); // BSERVICE contains provider name, normalize to lowercase (e.g., 'ollama')

            $this->logger->info('VectorizationService: Starting vectorization', [
                'user_id' => $userId,
                'message_id' => $messageId,
                'model_id' => $embeddingModelId,
                'model_name' => $modelName,
                'provider' => $provider,
                'group_key' => $groupKey,
                'text_length' => strlen($fileText),
                'storage_provider' => $this->vectorStorage->getProviderName(),
            ]);

            // Chunk the text (markdown path when an extractor returned md)
            $chunks = [];
            if (null !== $markdown && '' !== trim($markdown)) {
                $chunks = $this->textChunker->chunkifyMarkdown($markdown);
            }
            if ([] === $chunks) {
                $chunks = $this->textChunker->chunkify($fileText);
            }

            if (empty($chunks)) {
                $this->logger->warning('VectorizationService: No chunks created');

                return [
                    'success' => false,
                    'chunks_created' => 0,
                    'error' => 'No chunks created',
                    'provider' => $this->vectorStorage->getProviderName(),
                ];
            }

            // Embed and store one window at a time. Holding every chunk's
            // vector at once is what exhausts the 512 MB limit on a large CSV,
            // Each window is embedded and stored before the next one starts.
            $usage = ['prompt_tokens' => 0, 'total_tokens' => 0];
            $failedEmbeddings = 0;
            $inputBytes = 0;
            $pending = [];
            $chunksCreated = 0;
            $chunkCount = count($chunks);

            foreach (array_chunk($chunks, self::EMBED_BATCH_SIZE, true) as $window) {
                $this->extendExecutionTime();
                if (function_exists('connection_aborted') && connection_aborted()) {
                    throw new \RuntimeException('Indexing was cancelled');
                }
                $windowTexts = [];
                foreach ($window as $index => $chunk) {
                    $windowTexts[$index] = $chunk['content'];
                    $inputBytes += strlen($chunk['content']);
                }
                $part = $this->embedChunksResilient($windowTexts, $userId, $provider, $modelName);
                $usage['prompt_tokens'] += $part['usage']['prompt_tokens'];
                $usage['total_tokens'] += $part['usage']['total_tokens'];
                $failedEmbeddings += $part['failed'];
                unset($windowTexts);

                foreach ($window as $index => $chunk) {
                    $embedding = $part['embeddings'][$index] ?? [];
                    if (empty($embedding)) {
                        $this->logger->warning('VectorizationService: Empty embedding returned', [
                            'chunk_start' => $chunk['start_line'],
                        ]);
                        continue;
                    }

                    $pending[] = new VectorChunk(
                        userId: $userId,
                        fileId: $messageId,
                        groupKey: $groupKey,
                        fileType: $fileType,
                        chunkIndex: $index,
                        startLine: $chunk['start_line'],
                        endLine: $chunk['end_line'],
                        text: $chunk['content'],
                        vector: array_map('floatval', $this->fitDimension($embedding, $provider, $modelName)),
                        embeddingModelId: $embeddingModelId,
                        embeddingProvider: $provider,
                        embeddingModelName: $modelName,
                        vectorDim: self::VECTOR_DIMENSION,
                    );
                    ++$chunksCreated;
                    if (\count($pending) >= self::EMBED_BATCH_SIZE) {
                        $this->vectorStorage->storeChunkBatch($pending);
                        $persistedAny = true;
                        $pending = [];
                    }
                }
                unset($part);
            }

            if ([] !== $pending) {
                $this->extendExecutionTime();
                $this->vectorStorage->storeChunkBatch($pending);
                $persistedAny = true;
            }

            if ($failedEmbeddings > 0) {
                $this->logger->warning('VectorizationService: some chunks could not be embedded and were skipped', [
                    'user_id' => $userId,
                    'message_id' => $messageId,
                    'failed' => $failedEmbeddings,
                    'total' => $chunkCount,
                ]);
            }

            $user = $this->em->getRepository(User::class)->find($userId);
            if ($user) {
                \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, 'EMBEDDINGS', [
                    'usage' => $usage,
                    'provider' => $provider,
                    'model' => $modelName,
                    'model_id' => $embeddingModelId,
                    'input_bytes' => $inputBytes,
                    'source' => 'VECTORIZATION',
                ]);
            }

            // #1344: every chunk embedding can fail (continue above) while we still
            // reach this return. Reporting success:true with chunks_created:0 lets
            // describeVectorizeAndSort set BSTATUS=vectorized for a file with zero
            // BRAG/Qdrant rows — UI shows a success toast while the brain icon stays.
            // Treat "had chunks to embed but stored none" as failure so callers do
            // not mark the file vectorized.
            if (0 === $chunksCreated) {
                $this->logger->error('VectorizationService: no chunks embedded', [
                    'user_id' => $userId,
                    'message_id' => $messageId,
                    'chunk_count' => count($chunks),
                    'failed_embeddings' => $failedEmbeddings,
                ]);

                return [
                    'success' => false,
                    'chunks_created' => 0,
                    'error' => 'No chunks could be embedded (all embeddings empty or failed)',
                    'provider' => $this->vectorStorage->getProviderName(),
                ];
            }

            $this->logger->info('VectorizationService: Vectorization complete', [
                'user_id' => $userId,
                'message_id' => $messageId,
                'chunks_created' => $chunksCreated,
                'provider' => $this->vectorStorage->getProviderName(),
            ]);

            return [
                'success' => true,
                'chunks_created' => $chunksCreated,
                'error' => null,
                'provider' => $this->vectorStorage->getProviderName(),
            ];
        } catch (\Throwable $e) {
            if ($persistedAny) {
                try {
                    $this->vectorStorage->deleteByFile($userId, $messageId);
                } catch (\Throwable $cleanup) {
                    $this->logger->error('VectorizationService: failed to roll back partial index', [
                        'user_id' => $userId,
                        'message_id' => $messageId,
                        'error' => $cleanup->getMessage(),
                    ]);
                }
            }
            $this->logger->error('VectorizationService: Vectorization failed', [
                'user_id' => $userId,
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'chunks_created' => 0,
                'error' => $e->getMessage(),
                'provider' => $this->vectorStorage->getProviderName(),
            ];
        } finally {
            $this->putTimeLimitBack($timeLimitBefore);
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
        $options = ['model' => $modelName, 'provider' => $provider, 'usage_action' => 'EMBEDDINGS', 'usage_source' => 'VECTORIZATION'];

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
    private function resolveEmbeddingModelId(?int $requested, string $groupKey, int $userId): ?int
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
