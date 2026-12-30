<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Model\ImageTokenUsage;
use App\Model\ProviderReportedCost;

/**
 * The `media_usage` a generated picture or film is billed by.
 */
final class MediaUsageFields
{
    /**
     * Quality and size let a model with a price per tier bill the exact price
     * of the picture instead of a flat rate (#1315).
     *
     * @param array<int, mixed> $items The provider's images or videos. The first image may carry its token usage,
     *                                 the first video what the provider charged for it.
     *
     * @return array<string, mixed>
     */
    public static function of(string $type, float $durationSeconds, ?string $resolution, ?string $quality, ?string $size, array $items): array
    {
        if ('image' !== $type) {
            return ['duration_seconds' => $durationSeconds]
                + (null !== $resolution && '' !== $resolution ? ['resolution' => $resolution] : [])
                + self::chargedFor($items);
        }

        return ['images' => 1.0]
            + (null !== $quality && '' !== $quality ? ['quality' => $quality] : [])
            + (null !== $size && '' !== $size ? ['size' => $size] : [])
            + ImageTokenUsage::mediaUsageOf($items);
    }

    /**
     * The amount the provider reported for the first video, billed in place
     * of the catalog price ({@see ProviderReportedCost}). A video is often
     * only its address, and then there is none.
     *
     * @param array<int, mixed> $videos
     *
     * @return array{provider_cost?: float}
     */
    private static function chargedFor(array $videos): array
    {
        $first = $videos[0] ?? null;
        $charged = \is_array($first) ? $first[ProviderReportedCost::USAGE_KEY] ?? null : null;

        return \is_int($charged) || \is_float($charged) ? [ProviderReportedCost::USAGE_KEY => (float) $charged] : [];
    }
}
