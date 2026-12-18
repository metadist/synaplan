<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Model\ImageTokenUsage;

/**
 * The `media_usage` a generated picture or film is billed by.
 */
final class MediaUsageFields
{
    /**
     * Quality and size let a model with a price per tier bill the exact price
     * of the picture instead of a flat rate (#1315).
     *
     * @param array<int, mixed> $images The provider's images; the first one may carry its token usage
     *
     * @return array<string, mixed>
     */
    public static function of(string $type, float $durationSeconds, ?string $resolution, ?string $quality, ?string $size, array $images): array
    {
        if ('image' !== $type) {
            return ['duration_seconds' => $durationSeconds]
                + (null !== $resolution && '' !== $resolution ? ['resolution' => $resolution] : []);
        }

        return ['images' => 1.0]
            + (null !== $quality && '' !== $quality ? ['quality' => $quality] : [])
            + (null !== $size && '' !== $size ? ['size' => $size] : [])
            + ImageTokenUsage::mediaUsageOf($images);
    }
}
