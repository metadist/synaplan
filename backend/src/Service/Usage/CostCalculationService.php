<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\DTO\CostResult;
use App\Entity\Model;
use App\Model\FeeOnProviderCost;
use App\Model\ImageTokenUsage;
use App\Model\ModelCatalog;
use App\Model\ScheduledPriceSteps;
use App\Model\SpeechTokenUsage;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\ProviderFee;
use App\Service\Voice\VoiceLiveMeter;
use Psr\Log\LoggerInterface;

final readonly class CostCalculationService
{
    public function __construct(
        private ModelRepository $modelRepository,
        private ModelPriceHistoryRepository $priceHistoryRepository,
        private LoggerInterface $logger,
        private CachePriceResolver $cachePriceResolver = new CachePriceResolver(),
        private ?ProviderFee $providerFee = null,
    ) {
    }

    /**
     * @param int $cacheCreationTokens   total tokens written to the cache (both TTLs combined) —
     *                                   Anthropic's `cache_creation_input_tokens`
     * @param int $cacheCreation1hTokens Subset of $cacheCreationTokens written with a 1-hour TTL —
     *                                   Anthropic's `cache_creation.ephemeral_1h_input_tokens`. The
     *                                   remainder is billed at the default 5-minute-TTL rate.
     *                                   Non-Anthropic providers never populate this (always 0).
     */
    public function calculateCost(
        int $promptTokens,
        int $completionTokens,
        int $cachedTokens,
        int $cacheCreationTokens,
        ?int $modelId,
        ?int $timestamp = null,
        int $cacheCreation1hTokens = 0,
    ): CostResult {
        if (!$modelId) {
            return $this->zeroCostResult();
        }

        $model = $this->modelRepository->find($modelId);
        if (!$model) {
            $this->logger->warning('CostCalculation: Model not found', ['model_id' => $modelId]);

            return $this->zeroCostResult();
        }

        $priceSnapshot = $this->getPriceSnapshot($model, $timestamp);
        $priceIn = (float) $priceSnapshot['price_in'];
        $priceOut = (float) $priceSnapshot['price_out'];
        $cachePriceIn = $priceSnapshot['cache_price_in'];
        $priceSnapshot['price_known'] = $model->isPriceKnown() || $priceIn > 0.0 || $priceOut > 0.0;

        if ($priceIn <= 0 && $priceOut <= 0) {
            return $this->withFee($model, new CostResult(
                totalCost: '0.000000',
                inputCost: '0.000000',
                outputCost: '0.000000',
                cacheSavings: '0.000000',
                priceSnapshot: $priceSnapshot,
                billedInputTokens: $promptTokens,
            ));
        }

        // Per-search rows (Cohere rerank) must never go through convertToPerToken —
        // a $2.00/1K-searches price would be read as $0.002/token (#1778).
        if ('per_request' === ($model->getJson()['pricing_mode'] ?? 'per_token')) {
            return $this->calculateMediaCost($modelId, 1.0, 0.0, $timestamp);
        }

        // Long-context tier: several providers bill the WHOLE request at a
        // higher per-token rate once the prompt crosses a token threshold
        // (Gemini/Claude >200k, GPT-5.x / GPT-6 >272k). Switch both input and output to
        // the above-threshold rate — matching how the provider (and LiteLLM)
        // meter it — so we don't under-bill large-context requests (#1319). The
        // tier is read from the current catalog (not the historical snapshot):
        // tiers are stable and rare, so this keeps the lookup simple without
        // meaningfully affecting reproducibility.
        $contextTier = ModelCatalog::contextPricing($model->getProviderId());
        if (null !== $contextTier && $promptTokens > $contextTier['threshold_tokens']) {
            $priceIn = $contextTier['price_in_above'];
            $priceOut = $contextTier['price_out_above'];
            $priceSnapshot['price_in'] = number_format($priceIn, 8, '.', '');
            $priceSnapshot['price_out'] = number_format($priceOut, 8, '.', '');

            // The cached-input rate rises with the tier too (OpenAI bills long
            // context at "2x input and cache rates"), so a request above the
            // threshold must not keep paying the short-context cache price.
            if (isset($contextTier['cache_price_in_above'])) {
                $cachePriceIn = number_format($contextTier['cache_price_in_above'], 8, '.', '');
                $priceSnapshot['cache_price_in'] = $cachePriceIn;
            }
        }

        $pricePerInputToken = $this->convertToPerToken($priceIn, $priceSnapshot['in_unit']);
        $pricePerOutputToken = $this->convertToPerToken($priceOut, $priceSnapshot['out_unit']);

        // Determine cache discount based on provider. Normalized via
        // ModelCatalog::normalizeProvider so a CamelCase catalog name
        // ('Anthropic') never silently misses the provider-specific rate (#1313).
        // Rates come from CachePriceResolver so the drift check compares the
        // same effective figures billing charges.
        $provider = ModelCatalog::normalizeProvider($model->getService());
        $cacheReadDiscount = $this->cachePriceResolver->cacheReadDiscount($provider);
        $cacheWriteMultiplier = $this->cachePriceResolver->cacheWriteMultiplier($provider, $model, $timestamp ? (new \DateTimeImmutable())->setTimestamp($timestamp) : null);
        $cacheWriteMultiplier1h = $this->cachePriceResolver->cacheWriteMultiplier1h($provider);

        // Override with explicit cache price if available
        $cacheReadPricePerToken = null !== $cachePriceIn
            ? $this->convertToPerToken((float) $cachePriceIn, $priceSnapshot['in_unit'])
            : $pricePerInputToken * $cacheReadDiscount;

        // Regular (non-cached) input tokens
        $regularInputTokens = $promptTokens - $cachedTokens - $cacheCreationTokens;
        if ($regularInputTokens < 0) {
            $regularInputTokens = 0;
        }

        // Split cache writes by TTL: the 1-hour slice is billed at the higher
        // multiplier, the remainder at the default (5-minute) rate. Clamp
        // defensively so a caller-supplied 1h count can never exceed the total.
        $cacheCreation1h = min(max($cacheCreation1hTokens, 0), $cacheCreationTokens);
        $cacheCreation5m = $cacheCreationTokens - $cacheCreation1h;

        $regularInputCost = $regularInputTokens * $pricePerInputToken;
        $cachedInputCost = $cachedTokens * $cacheReadPricePerToken;
        $cacheCreationCost = ($cacheCreation5m * $pricePerInputToken * $cacheWriteMultiplier)
            + ($cacheCreation1h * $pricePerInputToken * $cacheWriteMultiplier1h);
        $outputCost = $completionTokens * $pricePerOutputToken;

        $totalInputCost = $regularInputCost + $cachedInputCost + $cacheCreationCost;
        $totalCost = $totalInputCost + $outputCost;

        // Cache savings = what we would have paid at full input price minus what we actually paid for cached tokens
        $cacheSavings = ($cachedTokens * $pricePerInputToken) - $cachedInputCost;
        if ($cacheSavings < 0) {
            $cacheSavings = 0;
        }

        $billedInputTokens = $regularInputTokens + $cachedTokens + $cacheCreationTokens;

        return $this->withFee($model, new CostResult(
            totalCost: number_format($totalCost, 6, '.', ''),
            inputCost: number_format($totalInputCost, 6, '.', ''),
            outputCost: number_format($outputCost, 6, '.', ''),
            cacheSavings: number_format($cacheSavings, 6, '.', ''),
            priceSnapshot: $priceSnapshot,
            billedInputTokens: $billedInputTokens,
        ));
    }

    /**
     * @return array{price_in: string, price_out: string, in_unit: string, out_unit: string, cache_price_in: string|null, source: string, scheduled_step?: string}
     */
    private function getPriceSnapshot(Model $model, ?int $timestamp): array
    {
        $dateTime = $timestamp ? (new \DateTime())->setTimestamp($timestamp) : new \DateTime();

        // Try price history first
        $historyEntry = $this->priceHistoryRepository->findPriceAtTimestamp($model, $dateTime);

        if ($historyEntry) {
            return $this->withScheduledStep($model, [
                'price_in' => $historyEntry->getPriceIn(),
                'price_out' => $historyEntry->getPriceOut(),
                'in_unit' => $historyEntry->getInUnit(),
                'out_unit' => $historyEntry->getOutUnit(),
                'cache_price_in' => $historyEntry->getCachePriceIn(),
                'source' => 'history',
            ], $dateTime);
        }

        // Fallback to current model prices
        $cachePrice = $model->getJson()['cache_read_price_per_1M'] ?? null;

        return $this->withScheduledStep($model, [
            'price_in' => number_format($model->getPriceIn(), 8, '.', ''),
            'price_out' => number_format($model->getPriceOut(), 8, '.', ''),
            'in_unit' => $model->getInUnit(),
            'out_unit' => $model->getOutUnit(),
            'cache_price_in' => null !== $cachePrice ? number_format((float) $cachePrice, 8, '.', '') : null,
            'source' => 'model',
        ], $dateTime);
    }

    /**
     * Bill a price the provider announced for a fixed date from that date on,
     * by the request's own time. The stored row only follows on the next seed
     * run, and a price sync can move early or late, so the stored price alone
     * would bill the wrong side around the date. A stored price that is
     * neither side of the step is an operator's or the sync's own value and is
     * billed as stored. `scheduled_step` records the step's date whenever the
     * billed price differs from the stored one.
     *
     * @param array{price_in: string, price_out: string, in_unit: string, out_unit: string, cache_price_in: string|null, source: string} $snapshot
     *
     * @return array{price_in: string, price_out: string, in_unit: string, out_unit: string, cache_price_in: string|null, source: string, scheduled_step?: string}
     */
    private function withScheduledStep(Model $model, array $snapshot, \DateTimeInterface $at): array
    {
        $inForce = ScheduledPriceSteps::priceAt($model->getService(), $model->getProviderId(), [
            'priceIn' => (float) $snapshot['price_in'],
            'priceOut' => (float) $snapshot['price_out'],
            'cacheRead' => null !== $snapshot['cache_price_in'] ? (float) $snapshot['cache_price_in'] : null,
            'inUnit' => $snapshot['in_unit'],
            'outUnit' => $snapshot['out_unit'],
        ], $at);
        if (null === $inForce) {
            return $snapshot;
        }

        $stepped = $snapshot;
        $stepped['price_in'] = number_format($inForce['priceIn'], 8, '.', '');
        $stepped['price_out'] = number_format($inForce['priceOut'], 8, '.', '');
        $stepped['cache_price_in'] = null !== $inForce['cacheRead'] ? number_format($inForce['cacheRead'], 8, '.', '') : null;

        if ((float) $stepped['price_in'] === (float) $snapshot['price_in'] && (float) $stepped['price_out'] === (float) $snapshot['price_out']) {
            return $snapshot;
        }
        $stepped['scheduled_step'] = $inForce['effectiveFrom'];

        return $stepped;
    }

    /**
     * Calculate cost for non-token-based models (TTS, image gen, video gen, transcription).
     *
     * Honours `BMODELS.BINUNIT` / `BMODELS.BOUTUNIT` and converts the catalog
     * price into a "per single billable unit" amount before multiplying by
     * `inputQuantity` / `outputQuantity`. The categories are dispatched off
     * the model's `BTAG`:
     *
     *   tag=text2pic    →  bills `outputQuantity` images using `priceOut`
     *                       interpreted via `outUnit` (perpic, per1M, …).
     *   tag=text2sound  →  bills `inputQuantity` characters using `priceIn`
     *                       interpreted via `inUnit` (per1000chars, per1M, …).
     *   tag=text2vid    →  bills `outputQuantity` seconds using `priceOut`
     *                       interpreted via `outUnit` (persec, …).
     *   anything else   →  zero — token billing is the chat path.
     *
     * Issue #886a / Copilot review on PR #932 + #933: the previous
     * implementation read `priceIn`/`priceOut` directly without converting,
     * so a TTS model authored as `priceIn=0.015 per1000chars` would bill
     * 12 000 chars at $180 (1000× too high), and an OpenAI image model
     * authored at `priceOut=40 per1M` would bill 1 image at $40 (1000× too
     * high in the other direction). Tag-driven dispatch + unit conversion
     * keeps catalog entries in their natural authored units while billing
     * stays correct on every install — including those that don't run
     * `SyncModelPricesCommand` against LiteLLM.
     *
     * @param float       $inputQuantity  Input quantity (characters for TTS, seconds for transcription)
     * @param float       $outputQuantity Output quantity (images for image gen, seconds for video gen)
     * @param string|null $resolution     Optional output resolution (e.g. '720p', '1080p', '4K').
     *                                    When the model defines `json.resolution_prices`, the matching
     *                                    per-second price overrides `priceOut`. Falls back to default
     *                                    pricing when omitted or unknown.
     * @param string|null $quality        Optional image quality tier (low|medium|high|xhigh|max, or the
     *                                    legacy standard/hd aliases). Used with $size to pick a per-image
     *                                    price from `json.quality_prices` (e.g. gpt-image, #1315).
     * @param string|null $size           Optional image size (e.g. '1024x1024', '1024x1536'). Combined
     *                                    with $quality to look up the exact per-image tier price.
     */
    public function calculateMediaCost(
        ?int $modelId,
        float $inputQuantity = 0,
        float $outputQuantity = 0,
        ?int $timestamp = null,
        ?string $resolution = null,
        ?string $quality = null,
        ?string $size = null,
    ): CostResult {
        if (!$modelId) {
            return $this->zeroCostResult();
        }

        $model = $this->modelRepository->find($modelId);
        if (!$model) {
            $this->logger->warning('CostCalculation: Model not found for media cost', ['model_id' => $modelId]);

            return $this->zeroCostResult();
        }

        $pricingMode = $model->getJson()['pricing_mode'] ?? 'per_token';

        if ('per_token' === $pricingMode) {
            return $this->zeroCostResult();
        }

        $priceSnapshot = $this->getPriceSnapshot($model, $timestamp);

        // Honour the catalog-authored unit. e.g. OpenAI tts-1 is authored
        // as $0.015 per 1000 chars; we want $0.000015 per char before
        // multiplying by the spoken character count.
        $priceIn = self::normaliseToPerUnit(
            (float) $priceSnapshot['price_in'],
            (string) $priceSnapshot['in_unit'],
        );
        $priceOut = self::normaliseToPerUnit(
            (float) $priceSnapshot['price_out'],
            (string) $priceSnapshot['out_unit'],
        );

        $resolvedResolution = $this->resolveResolution($model, $resolution);
        $resolutionPrice = $this->lookupResolutionPrice($model, $resolvedResolution);
        if (null !== $resolutionPrice) {
            // Resolution prices are authored in the same per-unit shape the
            // ingest catalog uses for video (`persec`), so they need the
            // same normalisation. lookupResolutionPrice returns the raw
            // catalog value; if it's already per-1, this is a no-op.
            $priceOut = self::normaliseToPerUnit(
                $resolutionPrice,
                (string) $priceSnapshot['out_unit'],
            );
            $priceSnapshot['resolution'] = $resolvedResolution;
            $priceSnapshot['price_out_resolution'] = number_format($resolutionPrice, 8, '.', '');
        }

        // Image models (gpt-image) charge a different per-image price per
        // quality × size tier. When the model defines `json.quality_prices`,
        // pick the exact tier so low-quality images aren't overbilled and
        // high-quality ones aren't underbilled (#1315). Overrides the flat
        // priceOut; no-op for models without tiers.
        [$tierPrice, $tierQuality, $tierSize] = $this->lookupImageTierPrice($model, $quality, $size);
        if (null !== $tierPrice) {
            $priceOut = self::normaliseToPerUnit($tierPrice, (string) $priceSnapshot['out_unit']);
            $priceSnapshot['image_quality'] = $tierQuality;
            $priceSnapshot['image_size'] = $tierSize;
            $priceSnapshot['price_out_tier'] = number_format($tierPrice, 8, '.', '');
        }

        $inputCost = $inputQuantity * $priceIn;
        $outputCost = $outputQuantity * $priceOut;
        $totalCost = $inputCost + $outputCost;

        return $this->withFee($model, new CostResult(
            totalCost: number_format($totalCost, 6, '.', ''),
            inputCost: number_format($inputCost, 6, '.', ''),
            outputCost: number_format($outputCost, 6, '.', ''),
            cacheSavings: '0.000000',
            priceSnapshot: $priceSnapshot,
            billedInputTokens: 0,
        ));
    }

    /**
     * Cost of a `media_usage` payload for a model that is not billed per
     * token. The usage row writers (RateLimitService, AiUsageSpecBuilder)
     * share it so the quantities are read from the payload in one place.
     *
     * A GPT Image request that carries the tokens OpenAI reported
     * (`media_usage.tokens`) is billed at the model's token rates; the
     * quality × size price is the fallback for an answer without usage.
     *
     * @param array<mixed> $mediaUsage
     */
    public function calculateMediaUsageCost(?int $modelId, string $pricingMode, array $mediaUsage, ?int $timestamp = null): CostResult
    {
        $tokens = 'per_image' === $pricingMode ? ImageTokenUsage::fromArray($mediaUsage['tokens'] ?? null) : null;
        $tokenCost = null !== $tokens ? $this->calculateImageTokenCost($modelId, $tokens, $timestamp) : null;
        if (null !== $tokenCost) {
            return $tokenCost;
        }

        $inputQty = match ($pricingMode) {
            'per_character' => (float) ($mediaUsage['characters'] ?? 0),
            'per_second' => (float) ($mediaUsage['duration_seconds'] ?? 0),
            'per_request' => (float) ($mediaUsage['requests'] ?? 1),
            default => 0.0,
        };
        $outputQty = match ($pricingMode) {
            'per_image' => (float) ($mediaUsage['images'] ?? 0),
            'per_second' => (float) ($mediaUsage['duration_seconds'] ?? 0),
            // Flat per-clip billing (#1317): one generation = one clip.
            // Providers that ever return a multi-clip batch can pass `clips`.
            'per_generation' => (float) ($mediaUsage['clips'] ?? 1),
            default => 0.0,
        };
        $text = static fn (string $key): ?string => \is_string($mediaUsage[$key] ?? null) ? $mediaUsage[$key] : null;

        return $this->calculateMediaCost($modelId, $inputQty, $outputQty, $timestamp, $text('resolution'), $text('quality'), $text('size'));
    }

    /**
     * The image tokens at the model's token rates, plus the mainline model
     * that called the image tool on the Responses API at its chat rates.
     * Null when the model has no token rates.
     */
    private function calculateImageTokenCost(?int $modelId, ImageTokenUsage $tokens, ?int $timestamp): ?CostResult
    {
        $model = null !== $modelId ? $this->modelRepository->find($modelId) : null;
        $rates = null !== $model ? ImageTokenRates::fromModelJson($model->getJson()) : null;
        if (null === $model || null === $rates) {
            return null;
        }

        // The image tokens get the service's fee here; the wrapper's cost has it from calculateCost().
        $fee = $this->feePercent($model);
        $inputCost = $rates->inputCost($tokens) * (1.0 + $fee / 100.0);
        $outputCost = $rates->outputCost($tokens) * (1.0 + $fee / 100.0);
        $billedInput = $tokens->textIn + $tokens->imageIn;
        $snapshot = ['pricing_mode' => 'per_image_token', 'price_known' => true] + $rates->snapshot() + ['image_tokens' => $tokens->toArray()]
            + ($fee > 0.0 ? [FeeOnProviderCost::SNAPSHOT_KEY => $fee] : []);

        if (null !== $tokens->wrapperModel) {
            $wrapperId = $this->modelRepository->findChatIdByProvider($model->getService(), $tokens->wrapperModel);
            if (null === $wrapperId) {
                $this->logger->warning('CostCalculation: the model that called the image tool has no catalog row, its tokens are not billed', [
                    'model_id' => $modelId,
                    'wrapper_model' => $tokens->wrapperModel,
                ]);
            } else {
                $wrapper = $this->calculateCost($tokens->wrapperIn, $tokens->wrapperOut, $tokens->wrapperCachedIn, 0, $wrapperId, $timestamp);
                $inputCost += (float) $wrapper->inputCost;
                $outputCost += (float) $wrapper->outputCost;
                $billedInput += $wrapper->billedInputTokens;
                $snapshot['wrapper_model_id'] = $wrapperId;
                $snapshot['wrapper_cost'] = $wrapper->totalCost;
            }
        }

        return new CostResult(
            totalCost: number_format($inputCost + $outputCost, 6, '.', ''),
            inputCost: number_format($inputCost, 6, '.', ''),
            outputCost: number_format($outputCost, 6, '.', ''),
            cacheSavings: '0.000000',
            priceSnapshot: $snapshot,
            billedInputTokens: $billedInput,
        );
    }

    /**
     * Convert a catalog price authored in `inUnit` / `outUnit` into a
     * "per single billable unit" price (per 1 character, per 1 image, per
     * 1 second). Unknown units fall through unchanged so existing data
     * stays billable.
     *
     * Public + static because it is a pure, stateless unit conversion and is
     * the single source of truth for it: SyncModelPricesCommand reuses it to
     * compare a DB price against LiteLLM on the same per-unit basis (#1318),
     * so billing and drift detection can never diverge on unit handling.
     */
    public static function normaliseToPerUnit(float $price, string $unit): float
    {
        return match (strtolower($unit)) {
            'per1m', 'per1mchars', 'per1mtokens' => $price / 1_000_000,
            'per1k', 'per1000', 'per1000chars' => $price / 1_000,
            // Time-based media (transcription/video): the billable quantity is
            // always passed in SECONDS, so per-minute / per-hour catalog prices
            // must be converted down to per-second. Authoring in the provider's
            // natural unit keeps the catalog readable ($0.111/hour) while billing
            // stays correct (#1314). Anything already per-second is a no-op.
            'permin' => $price / 60,
            'perhour' => $price / 3_600,
            // Flat per-clip / per-call billing (#1317): the authored price is
            // already the price for one whole generation, so no scaling.
            'per1', 'perchar', 'perpic', 'perimage', 'persec', 'persecond', 'per_generation', 'pergeneration', 'perrequest', 'per_request' => $price,
            '-', '', 'free' => 0.0,
            default => $price,
        };
    }

    /**
     * Pick the effective resolution for a model.
     *
     * Priority:
     *   1. Caller-provided resolution (if it appears in `allowed_resolutions`)
     *   2. Model's `default_resolution`
     *   3. null (caller didn't ask, model didn't say -> use flat priceOut)
     */
    private function resolveResolution(Model $model, ?string $resolution): ?string
    {
        $json = $model->getJson();
        $allowed = is_array($json['allowed_resolutions'] ?? null) ? $json['allowed_resolutions'] : [];

        if (null !== $resolution && in_array($resolution, $allowed, true)) {
            return $resolution;
        }

        $default = $json['default_resolution'] ?? null;
        if (is_string($default) && '' !== $default) {
            return $default;
        }

        return null;
    }

    /**
     * Look up the per-unit price for a specific resolution from the model JSON.
     * Returns null when the model does not define resolution-aware pricing.
     */
    private function lookupResolutionPrice(Model $model, ?string $resolution): ?float
    {
        if (null === $resolution) {
            return null;
        }

        $prices = $model->getJson()['resolution_prices'] ?? null;
        if (!is_array($prices) || !isset($prices[$resolution])) {
            return null;
        }

        return (float) $prices[$resolution];
    }

    /**
     * Per-image prices the image dropdowns badge.
     *
     * TEXT2PIC is the medium (the app's "standard") price at the model's
     * default size. PIC2PIC is the high price at that size, which is what an
     * edit is billed. A row without a quality table uses the flat priceOut
     * for both, so the two dropdowns stay comparable. Chat rows return null.
     *
     * @return array{TEXT2PIC: float, PIC2PIC: float}|null
     */
    public function imageCapabilityPrices(Model $model): ?array
    {
        $tag = strtolower($model->getTag());
        if (!in_array($tag, ['text2pic', 'image'], true)) {
            return null;
        }

        $flat = (float) $model->getPriceOut();
        [$textToImage] = $this->lookupImageTierPrice($model, 'medium', null);
        [$imageEdit] = $this->lookupImageTierPrice($model, 'high', null);

        return [
            'TEXT2PIC' => $textToImage ?? $flat,
            'PIC2PIC' => $imageEdit ?? $flat,
        ];
    }

    /**
     * Resolve the per-image price for an image model's quality × size tier.
     *
     * gpt-image bills a different price for every (quality, size) combination
     * (e.g. gpt-image-1 low 1024² = $0.011 but high 1024² = $0.167). The catalog
     * encodes this as `json.quality_prices[quality][size]` with `default_quality`
     * / `default_size` fall-backs. Returns `[price, resolvedQuality, resolvedSize]`,
     * or `[null, null, null]` when the model has no tier table (flat priceOut).
     *
     * @return array{0: float|null, 1: string|null, 2: string|null}
     */
    private function lookupImageTierPrice(Model $model, ?string $quality, ?string $size): array
    {
        $json = $model->getJson();
        $tiers = $json['quality_prices'] ?? null;
        if (!is_array($tiers) || [] === $tiers) {
            return [null, null, null];
        }

        $resolvedQuality = $this->normaliseImageQuality($quality);
        if (null === $resolvedQuality) {
            // auto / unspecified → the model's authored default.
            $default = $json['default_quality'] ?? null;
            $resolvedQuality = is_string($default) && isset($tiers[$default])
                ? $default
                : (string) array_key_first($tiers);
        } elseif (!isset($tiers[$resolvedQuality]) || !is_array($tiers[$resolvedQuality])) {
            // A 2.5-only tier (xhigh/max) on gpt-image-1 / 1.5. The provider
            // clamps that to high before calling OpenAI; bill the same tier.
            $resolvedQuality = isset($tiers['high']) && is_array($tiers['high'])
                ? 'high'
                : (string) array_key_first($tiers);
        }

        $sizes = $tiers[$resolvedQuality] ?? null;
        if (!is_array($sizes) || [] === $sizes) {
            return [null, null, null];
        }

        [$resolvedSize, $areaFactor] = ImageTierSize::priced($sizes, $size, $json['default_size'] ?? null);

        return [(float) $sizes[$resolvedSize] * $areaFactor, $resolvedQuality, $resolvedSize];
    }

    /**
     * Map the app-level quality value onto OpenAI's image-quality tiers.
     *
     * Mirrors the mapping in OpenAIProvider::generateImageWithGptImage1() so the
     * price we bill matches the quality actually requested from the provider:
     * standard→medium, hd→high, low/medium/high/xhigh/max pass through, and
     * unknown values map to 'high' because the provider defaults them to 'high'
     * before sending — billing anything cheaper would under-bill the actual
     * request. Only 'auto' (OpenAI picks the tier, we can't know which) and
     * null fall back to null so the caller applies the model's `default_quality`.
     */
    private function normaliseImageQuality(?string $quality): ?string
    {
        if (null === $quality) {
            return null;
        }

        return match (strtolower($quality)) {
            'standard' => 'medium',
            'hd' => 'high',
            'low', 'medium', 'high', 'xhigh', 'max' => strtolower($quality),
            'auto' => null,
            default => 'high',
        };
    }

    /**
     * Detect whether a model uses non-token-based pricing.
     */
    public function getPricingMode(?int $modelId): string
    {
        if (!$modelId) {
            return 'per_token';
        }

        $model = $this->modelRepository->find($modelId);
        if (!$model) {
            return 'per_token';
        }

        return $model->getJson()['pricing_mode'] ?? 'per_token';
    }

    /**
     * The tokens a row with per-token speech rates is billed by
     * ({@see SpeechTokenUsage}): those of the speech in `media_usage`, or a
     * usage that says the row holds none. Empty for every other row.
     *
     * @param array<mixed> $metadata the metadata of a usage row
     *
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, estimated?: true, without_speech?: true}|array{}
     */
    public function speechUsage(array $metadata): array
    {
        $model = is_numeric($metadata['model_id'] ?? null) ? $this->modelRepository->find((int) $metadata['model_id']) : null;

        return null !== $model ? SpeechTokenUsage::usageFor($model->getJson(), \is_array($metadata['media_usage'] ?? null) ? $metadata['media_usage'] : []) : [];
    }

    private function convertToPerToken(float $price, string $unit): float
    {
        return match ($unit) {
            'per1M' => $price / 1_000_000,
            'per1K' => $price / 1_000,
            'per1' => $price,
            default => $price / 1_000_000,
        };
    }

    /**
     * Cost of one live-voice session so far.
     *
     * `per_second` (GPT-Live, Grok Voice) bills the session length. Grok Voice
     * also adds `text_item_price` for each text item. `per_audio_token`
     * (Gemini Live, GPT Realtime) bills audio and text tokens separately. The
     * chat model's answer cost is not included here; the caller adds it to
     * the same usage row.
     */
    public function calculateVoiceLiveCost(?int $modelId, VoiceLiveMeter $meter, ?int $timestamp = null): CostResult
    {
        if (!$modelId) {
            return $this->zeroCostResult();
        }

        $model = $this->modelRepository->find($modelId);
        if (!$model) {
            $this->logger->warning('CostCalculation: Model not found for live voice', ['model_id' => $modelId]);

            return $this->zeroCostResult();
        }

        $mode = $model->getJson()['pricing_mode'] ?? 'per_token';
        if ('per_second' === $mode) {
            // OpenAI's seconds leave the paused stretches out; those come on top.
            $result = $this->withStandby($this->calculateMediaCost($modelId, $meter->seconds, 0.0, $timestamp), $model, max(0.0, $meter->standbySeconds));

            return $this->withTextItems($result, $model, $meter);
        }

        if ('per_audio_token' !== $mode) {
            $this->logger->warning('CostCalculation: live voice model has no voice pricing mode', [
                'model_id' => $modelId,
                'pricing_mode' => $mode,
            ]);

            return $this->zeroCostResult();
        }

        /** @var array<string, mixed> $priceSnapshot */
        $priceSnapshot = $this->getPriceSnapshot($model, $timestamp);
        $json = $model->getJson();
        $textIn = self::normaliseToPerUnit((float) $priceSnapshot['price_in'], (string) $priceSnapshot['in_unit']) * $meter->textInTokens;
        $textOut = self::normaliseToPerUnit((float) $priceSnapshot['price_out'], (string) $priceSnapshot['out_unit']) * $meter->textOutTokens;
        $audioIn = ((float) ($json['audio_price_in_per_1M'] ?? 0)) / 1_000_000 * $meter->audioInTokens;
        $audioCache = ((float) ($json['audio_cache_in_per_1M'] ?? 0)) / 1_000_000 * $meter->audioCacheTokens;
        $audioOut = ((float) ($json['audio_price_out_per_1M'] ?? 0)) / 1_000_000 * $meter->audioOutTokens;

        $inputCost = $textIn + $audioIn + $audioCache;
        $outputCost = $textOut + $audioOut;
        $priceSnapshot['pricing_mode'] = 'per_audio_token';
        $priceSnapshot['audio_price_in_per_1M'] = (string) ($json['audio_price_in_per_1M'] ?? '0');
        $priceSnapshot['audio_price_out_per_1M'] = (string) ($json['audio_price_out_per_1M'] ?? '0');

        return $this->withFee($model, new CostResult(
            totalCost: number_format($inputCost + $outputCost, 6, '.', ''),
            inputCost: number_format($inputCost, 6, '.', ''),
            outputCost: number_format($outputCost, 6, '.', ''),
            cacheSavings: '0.000000',
            priceSnapshot: $priceSnapshot,
            billedInputTokens: $meter->textInTokens + $meter->audioInTokens,
        ));
    }

    /**
     * Seconds of a GPT-Live WebRTC session with inference paused, on top of
     * the active seconds, at the row's `standby_price_in` (authored in the row's `inUnit`). A row
     * without a standby rate bills them at the active rate.
     */
    private function withStandby(CostResult $result, Model $model, float $standbySeconds): CostResult
    {
        if ($standbySeconds <= 0.0) {
            return $result;
        }

        $rate = $model->getJson()['standby_price_in'] ?? null;
        $perSecond = is_numeric($rate)
            ? self::normaliseToPerUnit((float) $rate, $model->getInUnit())
            : self::normaliseToPerUnit($model->getPriceIn(), $model->getInUnit());
        // The active seconds come with the fee from calculateMediaCost(); these get it here.
        $extra = $standbySeconds * $perSecond * (1.0 + $this->feePercent($model) / 100.0);
        $snapshot = $result->priceSnapshot;
        $snapshot['standby_seconds'] = round($standbySeconds, 3);
        $snapshot['standby_price_in'] = number_format(is_numeric($rate) ? (float) $rate : $model->getPriceIn(), 6, '.', '');

        return new CostResult(
            totalCost: number_format((float) $result->totalCost + $extra, 6, '.', ''),
            inputCost: number_format((float) $result->inputCost + $extra, 6, '.', ''),
            outputCost: $result->outputCost,
            cacheSavings: $result->cacheSavings,
            priceSnapshot: $snapshot,
            billedInputTokens: $result->billedInputTokens,
        );
    }

    private function withTextItems(CostResult $result, Model $model, VoiceLiveMeter $meter): CostResult
    {
        $itemPrice = (float) ($model->getJson()['text_item_price'] ?? 0);
        if ($itemPrice <= 0.0 || $meter->textItems <= 0) {
            return $result;
        }

        $extra = $itemPrice * $meter->textItems * (1.0 + $this->feePercent($model) / 100.0);
        $snapshot = $result->priceSnapshot;
        $snapshot['text_item_price'] = number_format($itemPrice, 6, '.', '');
        $snapshot['text_items'] = $meter->textItems;

        return new CostResult(
            totalCost: number_format((float) $result->totalCost + $extra, 6, '.', ''),
            inputCost: number_format((float) $result->inputCost + $extra, 6, '.', ''),
            outputCost: $result->outputCost,
            cacheSavings: $result->cacheSavings,
            priceSnapshot: $snapshot,
            billedInputTokens: $result->billedInputTokens,
        );
    }

    /** The fee the installation pays on the price of the model's service, in percent ({@see ProviderFee}). */
    private function feePercent(Model $model): float
    {
        return $this->providerFee?->percent($model->getService()) ?? 0.0;
    }

    /** The cost with the fee added. A cost of 0 keeps the fee in its snapshot, so an amount the provider reports gets it too. */
    private function withFee(Model $model, CostResult $result): CostResult
    {
        return FeeOnProviderCost::add($result, $this->feePercent($model));
    }

    private function zeroCostResult(): CostResult
    {
        return new CostResult(
            totalCost: '0.000000',
            inputCost: '0.000000',
            outputCost: '0.000000',
            cacheSavings: '0.000000',
            priceSnapshot: [],
            billedInputTokens: 0,
        );
    }
}
