<?php

declare(strict_types=1);

namespace App\AI\Library\Source;

use App\AI\Library\ListedCapabilities;
use App\AI\Library\ListedFacts;
use App\AI\Library\ListedHost;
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
 * The Hugging Face router's model list (01 §4.2, W3): `GET /v1/models`,
 * public, each model with its inference providers. A person picks a model
 * and one host, so every live, priced host is one listed model whose
 * `providerId` is `<model>:<host>`, the pin the provider already sends. Its
 * price is that host's and does not move between calls.
 *
 * Not listed: hosts whose `status` is not `live`, hosts without a price, and
 * models whose output is not text only.
 */
final readonly class HuggingFaceModelSource implements ModelSource
{
    public const ID = 'huggingface';
    private const MODELS_URL = 'https://router.huggingface.co/v1/models';

    public function __construct(
        private ListingFetcher $fetcher,
        private SourceListingCache $cache,
        private ProviderConnection $connection,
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

    /**
     * The live hosts of one model, read from the listing. Takes the model id
     * or a pinned `<model>:<host>` id.
     */
    public function hosts(string $providerId): ?array
    {
        $listing = $this->listing();
        if (!$listing->ok && [] === $listing->models) {
            return null;
        }

        $modelId = self::modelId($providerId);
        $hosts = [];
        foreach ($listing->models as $model) {
            if (self::modelId($model->providerId) === $modelId) {
                array_push($hosts, ...$model->hosts);
            }
        }

        return $hosts;
    }

    /**
     * @return list<ListedModel>
     */
    private function read(): array
    {
        $items = $this->fetcher->getList(self::MODELS_URL);
        $listed = [];
        foreach ($items as $item) {
            array_push($listed, ...self::models($item));
        }
        if ([] === $listed && [] !== $items) {
            throw ModelSourceUnavailableException::noUsableRows('router.huggingface.co', count($items));
        }

        return $listed;
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return list<ListedModel>
     */
    private static function models(array $item): array
    {
        $id = ListingValues::text($item['id'] ?? null);
        $architecture = ListingValues::map($item['architecture'] ?? null);
        $outputs = ListingValues::strings($architecture['output_modalities'] ?? null);
        if (null === $id || [] === $outputs || [] !== array_diff($outputs, ['text'])) {
            return [];
        }

        $readsImages = in_array('image', ListingValues::strings($architecture['input_modalities'] ?? null), true);
        $reasoning = is_array($item['reasoning'] ?? null) ? $item['reasoning'] : null;

        $models = [];
        foreach (is_array($item['providers'] ?? null) ? $item['providers'] : [] as $provider) {
            $host = is_array($provider) ? self::host($provider) : null;
            if (null === $host) {
                continue;
            }

            $features = [];
            if (in_array('tool_use', $host->features, true)) {
                $features[] = 'tool_use';
            }
            if ($readsImages) {
                $features[] = 'vision';
            }
            if (null !== $reasoning) {
                $features[] = 'reasoning';
            }
            if (in_array('structured_output', $host->features, true)) {
                $features[] = 'structured_output';
            }

            $models[] = new ListedModel(
                source: self::ID,
                providerId: $id.':'.$host->id,
                name: self::nameFromId($id),
                lab: ModelLabs::lab($id),
                groupKey: ModelLabs::groupKey($id),
                capabilities: new ListedCapabilities(
                    tasks: $readsImages ? ['chat', 'pic2text'] : ['chat'],
                    features: $features,
                    contextWindow: $host->contextWindow,
                    maxOutput: $host->maxOutput,
                    reasoningLevels: ListedCapabilities::orderEfforts(ListingValues::strings($reasoning['supported_efforts'] ?? null)),
                    reasoningDefault: ListingValues::text($reasoning['default_effort'] ?? null),
                ),
                prices: $host->prices,
                facts: new ListedFacts(quantization: $host->quantization),
                hosts: [$host],
            );
        }

        return $models;
    }

    /**
     * @param array<string, mixed> $provider one entry of a model's `providers`
     */
    private static function host(array $provider): ?ListedHost
    {
        $slug = ListingValues::text($provider['provider'] ?? null);
        $pricing = ListingValues::map($provider['pricing'] ?? null);
        $in = ListingValues::price($pricing['input'] ?? null);
        $out = ListingValues::price($pricing['output'] ?? null);
        if (null === $slug || 'live' !== ($provider['status'] ?? null) || null === $in || null === $out
            || 1 !== preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug)) {
            return null;
        }

        $features = [];
        if (true === ($provider['supports_tools'] ?? null)) {
            $features[] = 'tool_use';
        }
        if (true === ($provider['supports_structured_output'] ?? null)) {
            $features[] = 'structured_output';
        }

        return new ListedHost(
            id: $slug,
            name: ListingValues::text($provider['provider_name'] ?? null) ?? $slug,
            prices: new ListedPrices(
                in: $in,
                out: $out,
                cacheRead: ListingValues::price($pricing['input_cache_read'] ?? null),
                cacheWriteMultiplier: ListedPrices::writeMultiplier(ListingValues::price($pricing['input_cache_write'] ?? null), $in),
            ),
            quantization: ListingValues::quantization($provider['quantization'] ?? null),
            contextWindow: ListingValues::positiveInt($provider['context_length'] ?? null),
            maxOutput: ListingValues::positiveInt($provider['max_completion_tokens'] ?? null),
            uptimeDay: ListingValues::percent($provider['uptime_last_day_percent'] ?? null),
            live: true,
            zeroRetention: null,
            features: $features,
        );
    }

    /** `Qwen/Qwen4-35B-A3B:featherless-ai` → `Qwen/Qwen4-35B-A3B`. */
    private static function modelId(string $providerId): string
    {
        $colon = strrpos($providerId, ':');

        return false === $colon ? $providerId : substr($providerId, 0, $colon);
    }

    /** `zai-org/GLM-5.3` → `GLM 5.3`. */
    private static function nameFromId(string $id): string
    {
        $slash = strrpos($id, '/');

        return str_replace(['-', '_'], ' ', false === $slash ? $id : substr($id, $slash + 1));
    }
}
