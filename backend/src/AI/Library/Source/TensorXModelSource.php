<?php

declare(strict_types=1);

namespace App\AI\Library\Source;

use App\AI\Credential\ProviderKeyStore;
use App\AI\Library\ListedCapabilities;
use App\AI\Library\ListedFacts;
use App\AI\Library\ListedModel;
use App\AI\Library\ListedPrices;
use App\AI\Library\ListingFetcher;
use App\AI\Library\ListingValues;
use App\AI\Library\ModelLabs;
use App\AI\Library\ModelSource;
use App\AI\Library\ModelSourceUnavailableException;
use App\AI\Library\ProviderConnection;
use App\AI\Library\SourceListing;
use App\AI\Library\SourceListingCache;

/**
 * TensorX's model list (01 §3.2, W2): `GET /v1/models` with the key. Prices
 * are in the row, in USD per million. Every model runs in the EU and TensorX
 * says it keeps no prompt data.
 *
 * Chat models are listed as `chat`, embedding models as `vectorize`. Speech
 * models and anything without a price are not listed.
 */
final readonly class TensorXModelSource implements ModelSource
{
    public const ID = 'tensorx';
    private const MODELS_URL = 'https://api.tensorx.ai/v1/models';

    /** Words a model id spells in lower case that are written in capitals. */
    private const ACRONYMS = ['glm', 'vl', 'ocr', 'tts'];

    /** TensorX `mode` → the task a row would carry. */
    private const TASKS = ['chat' => 'chat', 'embedding' => 'vectorize'];

    public function __construct(
        private ListingFetcher $fetcher,
        private SourceListingCache $cache,
        private ProviderConnection $connection,
        private ProviderKeyStore $keys,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function service(): string
    {
        return self::ID;
    }

    public function isUsable(): bool
    {
        return $this->connection->isConnected(self::ID);
    }

    public function listing(): SourceListing
    {
        return $this->cache->listing(self::ID, fn (): array => $this->read());
    }

    /** TensorX is the only host of its models. */
    public function hosts(string $providerId): ?array
    {
        return null;
    }

    /**
     * @return list<ListedModel>
     */
    private function read(): array
    {
        $key = $this->keys->getKey(self::ID);
        if (null === $key || '' === $key) {
            throw new ModelSourceUnavailableException('TensorX has no key; its model list needs one');
        }

        $items = $this->fetcher->getList(self::MODELS_URL, $key);
        $listed = [];
        foreach ($items as $item) {
            $model = self::model($item);
            if (null !== $model) {
                $listed[] = $model;
            }
        }
        if ([] === $listed && [] !== $items) {
            throw ModelSourceUnavailableException::noUsableRows('api.tensorx.ai', count($items));
        }

        return $listed;
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function model(array $item): ?ListedModel
    {
        $id = ListingValues::text($item['id'] ?? null);
        $mode = ListingValues::text($item['mode'] ?? null);
        $task = null === $mode ? null : (self::TASKS[$mode] ?? null);
        $pricing = ListingValues::map($item['pricing'] ?? null);
        $in = ListingValues::price($pricing['input_usd_per_million'] ?? null);
        $out = ListingValues::price($pricing['output_usd_per_million'] ?? null);
        if (null === $id || null === $task || null === $in || null === $out) {
            return null;
        }

        $readsImages = true === ($item['supports_vision'] ?? null);
        $features = [];
        if (true === ($item['supports_function_calling'] ?? null)) {
            $features[] = 'tool_use';
        }
        if ($readsImages) {
            $features[] = 'vision';
        }
        if (true === ($item['supports_reasoning'] ?? null)) {
            $features[] = 'reasoning';
        }

        return new ListedModel(
            source: self::ID,
            providerId: $id,
            name: self::nameFromId($id),
            lab: ModelLabs::lab($id),
            groupKey: ModelLabs::groupKey($id),
            capabilities: new ListedCapabilities(
                tasks: 'chat' === $task && $readsImages ? ['chat', 'pic2text'] : [$task],
                features: $features,
                contextWindow: ListingValues::positiveInt($item['context_window'] ?? null),
                maxOutput: ListingValues::positiveInt($item['max_output_tokens'] ?? null),
            ),
            prices: new ListedPrices(
                in: $in,
                out: $out,
                cacheRead: ListingValues::price($pricing['cached_input_usd_per_million'] ?? null),
            ),
            facts: new ListedFacts(
                zeroRetention: true,
                jurisdiction: 'EU',
                quantization: ListingValues::quantization($item['quantization'] ?? null),
            ),
        );
    }

    /**
     * `z-ai/glm-5.3-flash` → `GLM 5.3 Flash`, `qwen/qwen4-35b-a3b` →
     * `Qwen4 35B A3B`. TensorX lists no display name.
     */
    private static function nameFromId(string $id): string
    {
        $slash = strrpos($id, '/');
        $words = array_filter(explode(' ', str_replace(['-', '_'], ' ', false === $slash ? $id : substr($id, $slash + 1))));
        $words = array_map(static function (string $word): string {
            if (in_array($word, self::ACRONYMS, true) || 1 === preg_match('/^[a-z]?\d+(\.\d+)?[bkm]$/', $word)) {
                return strtoupper($word);
            }

            return ucfirst($word);
        }, $words);

        return implode(' ', $words);
    }
}
