<?php

declare(strict_types=1);

namespace App\AI\Library\Source;

use App\AI\Import\ListedModelPrice;
use App\AI\Library\ListedCapabilities;
use App\AI\Library\ListedFacts;
use App\AI\Library\ListedHost;
use App\AI\Library\ListedModel;
use App\AI\Library\ListedPrices;
use App\AI\Library\ListedPriceTier;
use App\AI\Library\ListingFetcher;
use App\AI\Library\ListingValues;
use App\AI\Library\ModelLabs;
use App\AI\Library\ModelSource;
use App\AI\Library\ModelSourceUnavailableException;
use App\AI\Library\ProviderConnection;
use App\AI\Library\SourceListing;
use App\AI\Library\SourceListingCache;

/**
 * OpenRouter's public lists (01 §2.2, W1): `/models` for the models and
 * `/endpoints/zdr` for the hosts that keep no prompt data. Neither needs a
 * key. `/models/{id}/endpoints` gives every host of one model.
 *
 * A host keeps no prompt data only when the zero-retention list says so
 * without `safety_retention`: such a host keeps prompts for a while for
 * abuse checks.
 *
 * Never listed: routers (a price of -1), moving `~` aliases, models whose
 * output is not text only, and models without a price. `:free` variants are
 * listed; whether people may add them is the workspace's limit.
 */
final readonly class OpenRouterModelSource implements ModelSource
{
    public const ID = 'openrouter';
    private const BASE_URI = 'https://openrouter.ai/api/v1';

    /** `author/slug`, optionally `:variant`; nothing that could leave the path. */
    private const MODEL_ID_PATTERN = '#^[a-z0-9][a-z0-9._-]*/[a-z0-9][a-z0-9._:-]*$#i';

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

    public function hosts(string $providerId): ?array
    {
        if (1 !== preg_match(self::MODEL_ID_PATTERN, $providerId)) {
            return null;
        }

        $hosts = $this->cache->hosts(self::ID, $providerId, function () use ($providerId): array {
            $body = $this->fetcher->getJson(self::BASE_URI.'/models/'.$providerId.'/endpoints');
            $endpoints = is_array($body['data'] ?? null) ? ($body['data']['endpoints'] ?? null) : null;
            if (!is_array($endpoints) || !array_is_list($endpoints)) {
                throw new ModelSourceUnavailableException('openrouter.ai answered without the hosts of '.$providerId);
            }

            $hosts = [];
            foreach ($endpoints as $endpoint) {
                $host = is_array($endpoint) ? self::host($endpoint, null) : null;
                if (null !== $host) {
                    $hosts[] = $host;
                }
            }
            if ([] === $hosts && [] !== $endpoints) {
                throw ModelSourceUnavailableException::noUsableRows('openrouter.ai (hosts of '.$providerId.')', count($endpoints));
            }

            return $hosts;
        });
        if (null === $hosts) {
            return null;
        }

        // Zero retention comes from the current listing on every call, so a
        // refreshed listing is never contradicted by hosts cached earlier.
        // Without a listing, whether a host keeps prompt data is unknown.
        $listing = $this->listing();
        $zeroRetentionTags = $listing->ok || [] !== $listing->models
            ? array_map(static fn (ListedHost $host): string => $host->id, $listing->find($providerId)->hosts ?? [])
            : null;

        return array_map(static fn (ListedHost $host): ListedHost => new ListedHost(
            $host->id,
            $host->name,
            $host->prices,
            $host->quantization,
            $host->contextWindow,
            $host->maxOutput,
            $host->uptimeDay,
            $host->live,
            null === $zeroRetentionTags ? null : in_array($host->id, $zeroRetentionTags, true),
            $host->features,
        ), $hosts);
    }

    /**
     * @return list<ListedModel>
     */
    private function read(): array
    {
        $models = $this->fetcher->getList(self::BASE_URI.'/models');
        $zeroRetentionHosts = self::zeroRetentionHosts($this->fetcher->getList(self::BASE_URI.'/endpoints/zdr'));

        $listed = [];
        foreach ($models as $item) {
            $model = self::model($item, $zeroRetentionHosts);
            if (null !== $model) {
                $listed[] = $model;
            }
        }
        if ([] === $listed) {
            throw ModelSourceUnavailableException::noUsableRows('openrouter.ai', count($models));
        }

        return $listed;
    }

    /**
     * Only endpoints that keep nothing count. An endpoint with
     * `safety_retention` keeps prompts for a while for abuse checks, and one
     * without the flag is not known to keep nothing.
     *
     * @param list<array<string, mixed>> $endpoints
     *
     * @return array<string, list<ListedHost>> model id => its zero-retention hosts
     */
    private static function zeroRetentionHosts(array $endpoints): array
    {
        $byModel = [];
        $readable = 0;
        foreach ($endpoints as $endpoint) {
            $modelId = $endpoint['model_id'] ?? null;
            $host = self::host($endpoint, true);
            if (!is_string($modelId) || null === $host) {
                continue;
            }
            ++$readable;
            if (false === ($endpoint['safety_retention'] ?? null)) {
                $byModel[$modelId][] = $host;
            }
        }
        if (0 === $readable) {
            throw ModelSourceUnavailableException::noUsableRows('openrouter.ai (zero-retention list)', count($endpoints));
        }

        return $byModel;
    }

    /**
     * @param array<string, mixed>            $item
     * @param array<string, list<ListedHost>> $zeroRetentionHosts
     */
    private static function model(array $item, array $zeroRetentionHosts): ?ListedModel
    {
        $id = $item['id'] ?? null;
        if (!is_string($id) || '' === $id || str_starts_with($id, '~')) {
            return null;
        }

        $architecture = ListingValues::map($item['architecture'] ?? null);
        if (!self::outputsTextOnly($architecture)) {
            return null;
        }

        $prices = self::prices(ListingValues::map($item['pricing'] ?? null));
        if (null === $prices) {
            return null;
        }

        $readsImages = in_array('image', ListingValues::strings($architecture['input_modalities'] ?? null), true);
        $topProvider = ListingValues::map($item['top_provider'] ?? null);
        $reasoning = ListingValues::map($item['reasoning'] ?? null);
        $huggingFaceId = ListingValues::text($item['hugging_face_id'] ?? null) ?? $id;
        $hosts = $zeroRetentionHosts[$id] ?? [];

        return new ListedModel(
            source: self::ID,
            providerId: $id,
            name: self::displayName($item['name'] ?? null, $id),
            lab: ModelLabs::lab($id),
            groupKey: ModelLabs::groupKey($huggingFaceId),
            capabilities: new ListedCapabilities(
                tasks: $readsImages ? ['chat', 'pic2text'] : ['chat'],
                features: self::features(ListingValues::strings($item['supported_parameters'] ?? null), $readsImages),
                contextWindow: ListingValues::positiveInt($item['context_length'] ?? null),
                maxOutput: ListingValues::positiveInt($topProvider['max_completion_tokens'] ?? null),
                reasoningLevels: ListedCapabilities::orderEfforts(ListingValues::strings($reasoning['supported_efforts'] ?? null)),
                reasoningDefault: ListingValues::text($reasoning['default_effort'] ?? null),
            ),
            prices: $prices,
            facts: new ListedFacts(
                openWeights: ListingValues::bool($item['is_open_weight'] ?? null),
                zeroRetention: [] !== $hosts,
                expiresOn: ListingValues::date($item['expiration_date'] ?? null),
                canonicalSlug: ListingValues::text($item['canonical_slug'] ?? null),
                knowledgeCutoff: ListingValues::text($item['knowledge_cutoff'] ?? null),
            ),
            description: ListingValues::text($item['description'] ?? null),
            hosts: $hosts,
        );
    }

    /**
     * @param array<string, mixed> $endpoint one entry of `/endpoints/zdr` or `/models/{id}/endpoints`
     */
    private static function host(array $endpoint, ?bool $zeroRetention): ?ListedHost
    {
        $tag = ListingValues::text($endpoint['tag'] ?? null);
        $prices = self::prices(ListingValues::map($endpoint['pricing'] ?? null));
        if (null === $tag || null === $prices) {
            return null;
        }

        $parameters = ListingValues::strings($endpoint['supported_parameters'] ?? null);
        $status = $endpoint['status'] ?? null;

        return new ListedHost(
            id: $tag,
            name: ListingValues::text($endpoint['provider_name'] ?? null) ?? $tag,
            prices: $prices,
            quantization: ListingValues::quantization($endpoint['quantization'] ?? null),
            contextWindow: ListingValues::positiveInt($endpoint['context_length'] ?? null),
            maxOutput: ListingValues::positiveInt($endpoint['max_completion_tokens'] ?? null),
            uptimeDay: ListingValues::percent($endpoint['uptime_last_1d'] ?? null),
            // OpenRouter reports 0 for a host that is up.
            live: null === $status || 0 === $status,
            zeroRetention: $zeroRetention,
            features: array_values(array_intersect(self::features($parameters, false), ['tool_use', 'structured_output'])),
        );
    }

    /**
     * Per-token strings to USD per million. Null when input or output is
     * missing or negative: a router (-1) or an unpriced model.
     *
     * @param array<string, mixed> $pricing
     */
    private static function prices(array $pricing): ?ListedPrices
    {
        $in = self::perMillion($pricing['prompt'] ?? null);
        $out = self::perMillion($pricing['completion'] ?? null);
        if (null === $in || null === $out) {
            return null;
        }

        return new ListedPrices(
            in: $in,
            out: $out,
            cacheRead: self::perMillion($pricing['input_cache_read'] ?? null),
            cacheWriteMultiplier: ListedPrices::writeMultiplier(self::perMillion($pricing['input_cache_write'] ?? null), $in),
            tier: self::tier($pricing['overrides'] ?? null),
        );
    }

    private static function tier(mixed $overrides): ?ListedPriceTier
    {
        $first = is_array($overrides) ? ($overrides[0] ?? null) : null;
        if (!is_array($first)) {
            return null;
        }

        $threshold = ListingValues::positiveInt($first['min_prompt_tokens'] ?? null);
        $in = self::perMillion($first['prompt'] ?? null);
        $out = self::perMillion($first['completion'] ?? null);
        if (null === $threshold || null === $in || null === $out) {
            return null;
        }

        return new ListedPriceTier($threshold, $in, $out, self::perMillion($first['input_cache_read'] ?? null));
    }

    /**
     * @param list<string> $parameters `supported_parameters`
     *
     * @return list<string>
     */
    private static function features(array $parameters, bool $readsImages): array
    {
        $features = [];
        if (in_array('tools', $parameters, true)) {
            $features[] = 'tool_use';
        }
        if ($readsImages) {
            $features[] = 'vision';
        }
        if (in_array('reasoning', $parameters, true)) {
            $features[] = 'reasoning';
        }
        if (in_array('structured_outputs', $parameters, true) || in_array('response_format', $parameters, true)) {
            $features[] = 'structured_output';
        }

        return $features;
    }

    /**
     * @param array<string, mixed> $architecture
     */
    private static function outputsTextOnly(array $architecture): bool
    {
        $outputs = ListingValues::strings($architecture['output_modalities'] ?? null);

        return [] !== $outputs && [] === array_diff($outputs, ['text']);
    }

    /** USD per token to USD per million, without float noise (2.4e-8 → 0.024). */
    private static function perMillion(mixed $perToken): ?float
    {
        $value = ListedModelPrice::perMillion($perToken);

        return null === $value ? null : round($value, 6);
    }

    /** "Qwen: Qwen4 35B A3B" → "Qwen4 35B A3B"; the lab is its own field. */
    private static function displayName(mixed $name, string $id): string
    {
        if (!is_string($name) || '' === trim($name)) {
            return $id;
        }

        $colon = strpos($name, ': ');

        return trim(false === $colon ? $name : substr($name, $colon + 2));
    }
}
