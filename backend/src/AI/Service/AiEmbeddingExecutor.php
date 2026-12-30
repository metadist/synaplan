<?php

declare(strict_types=1);

namespace App\AI\Service;

use App\AI\Interface\EmbeddingProviderInterface;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\AiCallRefusedException;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\Service\Email\InternalEmailService;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Single and batch text embeddings behind {@see AiFacade}: two-layer cache
 * (in-process + shared Redis), pipeline execution per provider call, and
 * primary → fallback provider failover with throttled notifications.
 */
final class AiEmbeddingExecutor
{
    /**
     * 7 days. The vector for a given (text, provider, model, options) tuple is
     * deterministic, so once a successful primary-path embedding is cached we
     * can reuse it across requests AND across web nodes (cache.app is Redis).
     */
    private const EMBEDDING_SHARED_CACHE_TTL_SECONDS = 604800;

    private const EMBEDDING_SHARED_CACHE_KEY_PREFIX = 'embed.v1.';

    /**
     * How many vectors one process keeps. A process serves many requests, so
     * without an end this grew with every text it ever embedded. One turn asks
     * for the same few texts again; that is what it is for.
     */
    private const IN_PROCESS_ENTRIES = 64;

    /**
     * Option for texts that are embedded once and stored in the index, such as
     * the chunks of a file: `false` keeps their vectors out of both caches.
     */
    public const OPTION_CACHE = 'cache';

    /** @var array<string, array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}}> */
    private array $embedCache = [];

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly ModelConfigService $modelConfig,
        private readonly AiCallPipeline $pipeline,
        private readonly CacheInterface $cache,
        private readonly CacheItemPoolInterface $cachePool,
        private readonly DiscordNotificationService $discordNotification,
        private readonly InternalEmailService $emailService,
        private readonly LoggerInterface $logger,
        private readonly string $embeddingFallbackProvider = '',
    ) {
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}}
     */
    public function embed(string $text, ?int $userId = null, array $options = []): array
    {
        $providerName = $options['provider'] ?? null;
        $model = $options['model'] ?? null;

        if (!$providerName && $userId > 0) {
            $providerName = $this->modelConfig->getDefaultProvider($userId, 'embedding');
        }

        $provider = $this->registry->getEmbeddingProvider($providerName);
        $resolvedModel = $model ?? $provider->getDefaultModels()['embedding'] ?? 'default';

        $usageMeta = self::claimUsageMeta($options);
        $useCache = self::claimCache($options);
        $inProcessKey = $this->embeddingInProcessCacheKey($text, $provider->getName(), $resolvedModel, $options);
        if ($useCache && isset($this->embedCache[$inProcessKey])) {
            $this->logger->debug('AI embedding in-process cache hit', [
                'provider' => $provider->getName(),
                'model' => $resolvedModel,
                'text_length' => \strlen($text),
            ]);

            return $this->embedCache[$inProcessKey];
        }

        $compute = function () use ($text, $provider, $options, $usageMeta, $userId, $resolvedModel): array {
            $this->logger->info('AI embedding request', [
                'provider' => $provider->getName(),
                'user_id' => $userId,
                'model' => $resolvedModel,
                'text_length' => \strlen($text),
            ]);

            $call = new AiCall(
                capability: AiCapability::Embed,
                provider: $provider->getName(),
                model: (string) $resolvedModel,
                context: new AiCallContext(
                    userId: $userId,
                    source: 0 === $userId ? AiCallSource::Probe : AiCallSource::Vectorize,
                    billable: null !== $userId && $userId > 0,
                ),
                payload: AiCallPayload::embed($text),
                options: AiCallOptions::fromArray($options + ['_usage_meta' => $usageMeta]),
            );

            /* @var array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}} */
            return $this->pipeline->run(
                $call,
                static fn (AiCall $c): array => $provider->embed($c->payload->texts[0] ?? $text, array_diff_key($c->options->providerOptions, ['_usage_meta' => true])),
            )->value;
        };

        try {
            if (!$useCache) {
                return $compute();
            }

            return $this->remember($inProcessKey, $this->cache->get(
                $this->embeddingSharedCacheKey($text, $provider->getName(), $resolvedModel, $options),
                static function (ItemInterface $item) use ($compute): array {
                    $item->expiresAfter(self::EMBEDDING_SHARED_CACHE_TTL_SECONDS);

                    return $compute();
                }
            ));
        } catch (\Throwable $primaryError) {
            if ($primaryError instanceof AiCallRefusedException) {
                throw $primaryError;
            }
            $fresh = $this->tryEmbeddingFallback(
                function (EmbeddingProviderInterface $fb, array $fbOpts) use ($text, $userId): array {
                    $fbModel = (string) ($fbOpts['model'] ?? $fb->getDefaultModels()['embedding'] ?? 'default');
                    $fbCall = new AiCall(
                        capability: AiCapability::Embed,
                        provider: $fb->getName(),
                        model: $fbModel,
                        context: new AiCallContext(
                            userId: $userId,
                            source: 0 === $userId ? AiCallSource::Probe : AiCallSource::Vectorize,
                            billable: null !== $userId && $userId > 0,
                        ),
                        payload: AiCallPayload::embed($text),
                        options: AiCallOptions::fromArray($fbOpts),
                    );

                    /* @var array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}} */
                    return $this->pipeline->run(
                        $fbCall,
                        static fn (AiCall $c): array => $fb->embed($c->payload->texts[0] ?? $text, $c->options->providerOptions),
                    )->value;
                },
                $provider->getName(),
                $primaryError,
                $options,
            );

            return $useCache ? $this->remember($inProcessKey, $fresh) : $fresh;
        }
    }

    /**
     * @param string[]             $texts
     * @param array<string, mixed> $options
     *
     * @return array{embeddings: array<array<float>>, usage: array{prompt_tokens: int, total_tokens: int}}
     */
    public function embedBatch(array $texts, ?int $userId = null, ?string $providerName = null, array $options = []): array
    {
        if ([] === $texts) {
            return [
                'embeddings' => [],
                'usage' => ['prompt_tokens' => 0, 'total_tokens' => 0],
            ];
        }

        $usageMeta = self::claimUsageMeta($options);
        $useCache = self::claimCache($options);

        if (!$providerName && $userId > 0) {
            $providerName = $this->modelConfig->getDefaultProvider($userId, 'embedding');
        }

        $provider = $this->registry->getEmbeddingProvider($providerName);
        $resolvedModel = (string) ($options['model'] ?? $provider->getDefaultModels()['embedding'] ?? 'default');

        [$resolved, $missingByIndex, $sharedKeyByIndex, $inProcessKeyByIndex] = $useCache
            ? $this->resolveBatchCache($texts, $provider->getName(), $resolvedModel, $options)
            : [[], $texts, [], []];

        $this->logger->info('AI batch embedding request', [
            'provider' => $provider->getName(),
            'user_id' => $userId,
            'count' => \count($texts),
            'cache_hits' => \count($texts) - \count($missingByIndex),
            'cache_misses' => \count($missingByIndex),
        ]);

        if ([] === $missingByIndex) {
            return [
                'embeddings' => array_map(static fn (array $r): array => $r['embedding'], $resolved),
                'usage' => ['prompt_tokens' => 0, 'total_tokens' => 0],
            ];
        }

        $missingTexts = array_values($missingByIndex);

        try {
            $call = new AiCall(
                capability: AiCapability::EmbedBatch,
                provider: $provider->getName(),
                model: $resolvedModel,
                context: new AiCallContext(
                    userId: $userId,
                    source: 0 === $userId ? AiCallSource::Probe : AiCallSource::Vectorize,
                    billable: null !== $userId && $userId > 0,
                ),
                payload: AiCallPayload::embedBatch($missingTexts),
                options: AiCallOptions::fromArray($options + ['_usage_meta' => $usageMeta]),
            );

            /** @var array{embeddings: array<array<float>>, usage: array{prompt_tokens: int, total_tokens: int}} $batch */
            $batch = $this->pipeline->run(
                $call,
                static fn (AiCall $c): array => $provider->embedBatch($c->payload->texts, array_diff_key($c->options->providerOptions, ['_usage_meta' => true])),
            )->value;
        } catch (\Throwable $primaryError) {
            if ($primaryError instanceof AiCallRefusedException) {
                throw $primaryError;
            }

            return $this->tryEmbeddingFallback(
                fn (EmbeddingProviderInterface $fb, array $fbOpts): array => $this->runFallbackBatch($fb, $texts, $userId, $fbOpts),
                $provider->getName(),
                $primaryError,
                $options,
            );
        }

        if (!$useCache) {
            return ['embeddings' => $batch['embeddings'], 'usage' => $batch['usage']];
        }

        return $this->storeBatchCache(
            $batch,
            $resolved,
            array_keys($missingByIndex),
            $sharedKeyByIndex,
            $inProcessKeyByIndex,
        );
    }

    /**
     * @param string[]             $texts
     * @param array<string, mixed> $fbOpts
     *
     * @return array{embeddings: array<array<float>>, usage: array{prompt_tokens: int, total_tokens: int}}
     */
    private function runFallbackBatch(EmbeddingProviderInterface $fb, array $texts, ?int $userId, array $fbOpts): array
    {
        $fbModel = (string) ($fbOpts['model'] ?? $fb->getDefaultModels()['embedding'] ?? 'default');
        $fbCall = new AiCall(
            capability: AiCapability::EmbedBatch,
            provider: $fb->getName(),
            model: $fbModel,
            context: new AiCallContext(
                userId: $userId,
                source: 0 === $userId ? AiCallSource::Probe : AiCallSource::Vectorize,
                billable: null !== $userId && $userId > 0,
            ),
            payload: AiCallPayload::embedBatch(array_values($texts)),
            options: AiCallOptions::fromArray($fbOpts),
        );

        /* @var array{embeddings: array<array<float>>, usage: array{prompt_tokens: int, total_tokens: int}} */
        return $this->pipeline->run(
            $fbCall,
            static fn (AiCall $c): array => $fb->embedBatch($c->payload->texts, $c->options->providerOptions),
        )->value;
    }

    /**
     * @param string[]             $texts
     * @param array<string, mixed> $options
     *
     * @return array{0: array<int, ?array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}}>, 1: array<int, string>, 2: array<int, string>, 3: array<int, string>}
     */
    private function resolveBatchCache(array $texts, string $providerName, string $resolvedModel, array $options): array
    {
        $resolved = array_fill(0, \count($texts), null);
        $missingByIndex = [];
        $sharedKeyByIndex = [];
        $inProcessKeyByIndex = [];

        foreach ($texts as $i => $text) {
            $inProcessKey = $this->embeddingInProcessCacheKey($text, $providerName, $resolvedModel, $options);
            $inProcessKeyByIndex[$i] = $inProcessKey;

            if (isset($this->embedCache[$inProcessKey])) {
                $resolved[$i] = $this->embedCache[$inProcessKey];
                continue;
            }

            $sharedKey = $this->embeddingSharedCacheKey($text, $providerName, $resolvedModel, $options);
            $sharedKeyByIndex[$i] = $sharedKey;
            $missingByIndex[$i] = $text;
        }

        if ([] === $sharedKeyByIndex) {
            return [$resolved, $missingByIndex, $sharedKeyByIndex, $inProcessKeyByIndex];
        }

        try {
            $items = $this->cachePool->getItems(array_values(array_unique($sharedKeyByIndex)));
        } catch (\Psr\Cache\InvalidArgumentException $e) {
            $this->logger->warning('AI batch embedding shared-cache lookup failed', [
                'error' => $e->getMessage(),
            ]);
            $items = [];
        }

        $itemsByKey = [];
        foreach ($items as $item) {
            $itemsByKey[$item->getKey()] = $item;
        }

        foreach ($sharedKeyByIndex as $i => $sharedKey) {
            $item = $itemsByKey[$sharedKey] ?? null;
            if (null !== $item && $item->isHit()) {
                /** @var array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}} $cached */
                $cached = $item->get();
                $resolved[$i] = $cached;
                $this->remember($inProcessKeyByIndex[$i], $cached);
                unset($missingByIndex[$i]);
            }
        }

        return [$resolved, $missingByIndex, $sharedKeyByIndex, $inProcessKeyByIndex];
    }

    /**
     * @param array{embeddings: array<array<float>>, usage: array{prompt_tokens: int, total_tokens: int}}      $batch
     * @param array<int, ?array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}}> $resolved
     * @param list<int>                                                                                        $missingIndexes
     * @param array<int, string>                                                                               $sharedKeyByIndex
     * @param array<int, string>                                                                               $inProcessKeyByIndex
     *
     * @return array{embeddings: array<array<float>>, usage: array{prompt_tokens: int, total_tokens: int}}
     */
    private function storeBatchCache(
        array $batch,
        array $resolved,
        array $missingIndexes,
        array $sharedKeyByIndex,
        array $inProcessKeyByIndex,
    ): array {
        $providerEmbeddings = $batch['embeddings'];
        $usage = $batch['usage'];

        foreach ($missingIndexes as $position => $originalIndex) {
            $vector = $providerEmbeddings[$position] ?? [];
            $entry = [
                'embedding' => $vector,
                'usage' => 0 === $position
                    ? ['prompt_tokens' => $usage['prompt_tokens'], 'total_tokens' => $usage['total_tokens']]
                    : ['prompt_tokens' => 0, 'total_tokens' => 0],
            ];

            $resolved[$originalIndex] = $entry;
            $this->remember($inProcessKeyByIndex[$originalIndex], $entry);

            if ([] === $vector) {
                continue;
            }

            try {
                $item = $this->cachePool->getItem($sharedKeyByIndex[$originalIndex]);
                $item->set($entry);
                $item->expiresAfter(self::EMBEDDING_SHARED_CACHE_TTL_SECONDS);
                $this->cachePool->save($item);
            } catch (\Psr\Cache\InvalidArgumentException $e) {
                $this->logger->warning('AI batch embedding shared-cache write failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'embeddings' => array_map(static fn (?array $r): array => null === $r ? [] : $r['embedding'], $resolved),
            'usage' => ['prompt_tokens' => $usage['prompt_tokens'], 'total_tokens' => $usage['total_tokens']],
        ];
    }

    /**
     * @template T
     *
     * @param callable(EmbeddingProviderInterface, array<string, mixed>): T $operation
     * @param array<string, mixed>                                          $options
     *
     * @return T
     */
    private function tryEmbeddingFallback(callable $operation, string $primaryName, \Throwable $primaryError, array $options): mixed
    {
        $fallbackName = $this->embeddingFallbackProvider;

        if ('' === $fallbackName || $fallbackName === $primaryName) {
            throw $primaryError;
        }

        $this->logger->error('Embedding primary provider failed; attempting fallback', [
            'primary' => $primaryName,
            'fallback' => $fallbackName,
            'error' => $primaryError->getMessage(),
            'event' => 'embedding.fallback.attempt',
        ]);

        try {
            $fallback = $this->registry->getEmbeddingProvider($fallbackName);
        } catch (\Throwable) {
            throw $primaryError;
        }

        $fallbackOptions = $options;
        $fallbackOptions['provider'] = $fallbackName;
        unset($fallbackOptions['model']);

        $result = $operation($fallback, $fallbackOptions);

        $this->logger->notice('Embedding fallback succeeded', [
            'primary' => $primaryName,
            'fallback' => $fallbackName,
            'event' => 'embedding.fallback.success',
        ]);

        $this->sendFallbackNotification($primaryName, $fallbackName, $primaryError->getMessage());

        return $result;
    }

    private function sendFallbackNotification(string $primaryProvider, string $fallbackProvider, string $error): void
    {
        $throttleKey = 'embedding_fallback_'.md5($primaryProvider.$fallbackProvider);

        try {
            $isNewNotification = false;
            $this->cache->get($throttleKey, static function (ItemInterface $item) use (&$isNewNotification): bool {
                $item->expiresAfter(3600);
                $isNewNotification = true;

                return true;
            });

            if (!$isNewNotification) {
                return;
            }
        } catch (\Throwable $e) {
            $this->logger->debug('Fallback throttle cache error (non-critical)', ['error' => $e->getMessage()]);
        }

        try {
            $this->discordNotification->notifyEmbeddingFallback($primaryProvider, $fallbackProvider, $error);
        } catch (\Throwable $e) {
            $this->logger->debug('Discord fallback notification failed (non-critical)', ['error' => $e->getMessage()]);
        }

        try {
            $this->emailService->sendEmbeddingFallbackWarning($primaryProvider, $fallbackProvider, $error);
        } catch (\Throwable $e) {
            $this->logger->debug('Email fallback notification failed (non-critical)', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Keeps a vector for this process and drops the oldest one over the limit.
     *
     * @param array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}} $entry
     *
     * @return array{embedding: array<float>, usage: array{prompt_tokens: int, total_tokens: int}}
     */
    private function remember(string $key, array $entry): array
    {
        unset($this->embedCache[$key]);
        $this->embedCache[$key] = $entry;
        if (\count($this->embedCache) > self::IN_PROCESS_ENTRIES) {
            unset($this->embedCache[array_key_first($this->embedCache)]);
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function claimCache(array &$options): bool
    {
        $useCache = false !== ($options[self::OPTION_CACHE] ?? true);
        unset($options[self::OPTION_CACHE]);

        return $useCache;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function claimUsageMeta(array &$options): array
    {
        $usageMeta = [];
        foreach (['usage_action', 'usage_source', 'usage_inputs', 'model_id'] as $metaKey) {
            if (array_key_exists($metaKey, $options)) {
                $usageMeta[$metaKey] = $options[$metaKey];
                unset($options[$metaKey]);
            }
        }

        return $usageMeta;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function embeddingOptionsForCacheKey(array $options): array
    {
        $slice = array_intersect_key($options, array_flip(['dimensions', 'encoding_format']));
        ksort($slice);

        return $slice;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function embeddingInProcessCacheKey(string $text, string $providerName, string $resolvedModel, array $options): string
    {
        return md5($text.'|'.$providerName.'|'.$resolvedModel.'|'.$this->embeddingOptionsJson($options));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function embeddingSharedCacheKey(string $text, string $providerName, string $resolvedModel, array $options): string
    {
        return self::EMBEDDING_SHARED_CACHE_KEY_PREFIX.md5(
            $text.'|'.$providerName.'|'.$resolvedModel.'|'.$this->embeddingOptionsJson($options)
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function embeddingOptionsJson(array $options): string
    {
        try {
            return json_encode($this->embeddingOptionsForCacheKey($options), \JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return '';
        }
    }
}
