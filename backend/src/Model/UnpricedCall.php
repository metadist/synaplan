<?php

declare(strict_types=1);

namespace App\Model;

use App\DTO\CostResult;

/**
 * Marks a usage row whose model call no catalog row priced.
 *
 * A row is priced from the catalog model its `model_id` names. Without one,
 * or when that row is gone, the cost is zero and the price snapshot is
 * empty. When the row names a provider from the catalog, a model call ran
 * and its price is missing: the row gets `price_known: false`, so the chat
 * badge says the cost is unknown and the caller can log the gap.
 *
 * Rows that are not a model call name no catalog provider (`none`, `guard`,
 * `research`, `unknown`, `mcp`, or an empty name on a row the facade already
 * metered) and stay as they are. A tool call and a call on the user's own
 * key are free by design.
 */
final class UnpricedCall
{
    private const TOOL_ACTION = 'TOOLS';

    /** @var array<string, string>|null */
    private static ?array $catalogProviders = null;

    /**
     * @param array<array-key, mixed> $metadata the metadata of the usage row
     */
    public static function isUnpriced(CostResult $cost, array $metadata, ?string $action = null): bool
    {
        if (self::TOOL_ACTION === $action || !empty($metadata['zero_cost'])) {
            return false;
        }

        // A catalog row was read (`source`), or the price was settled (`price_known`).
        $snapshot = $cost->priceSnapshot;
        if (\array_key_exists('source', $snapshot) || \array_key_exists('price_known', $snapshot) || (float) $cost->totalCost > 0.0) {
            return false;
        }

        $provider = $metadata['provider'] ?? null;
        if (!\is_string($provider) || '' === trim($provider)) {
            return false;
        }

        self::$catalogProviders ??= ModelCatalog::serviceNames();

        return \array_key_exists(ModelCatalog::normalizeProvider($provider), self::$catalogProviders);
    }

    public static function mark(CostResult $cost): CostResult
    {
        return new CostResult(
            totalCost: $cost->totalCost,
            inputCost: $cost->inputCost,
            outputCost: $cost->outputCost,
            cacheSavings: $cost->cacheSavings,
            priceSnapshot: [...$cost->priceSnapshot, 'price_known' => false],
            billedInputTokens: $cost->billedInputTokens,
        );
    }
}
