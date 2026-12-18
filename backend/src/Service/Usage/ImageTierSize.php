<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\Service\Media\RenderedImageSize;

/**
 * Which row of a model's size price table a picture is billed by.
 */
final class ImageTierSize
{
    /**
     * A size with a price of its own is billed by it. Any other size is
     * billed as the priced size of its shape, or the default size where that
     * shape has no price, scaled up by its pixel count: a 2048x3072 picture
     * is never billed as a 1024x1536 one. A smaller one costs the priced size.
     *
     * @param non-empty-array<array-key, mixed> $sizes WIDTHxHEIGHT => price
     *
     * @return array{string, float} The price row and the factor on its price
     */
    public static function priced(array $sizes, ?string $size, mixed $defaultSize): array
    {
        if (null !== $size && isset($sizes[$size])) {
            return [$size, 1.0];
        }

        $shapeSize = RenderedImageSize::billingKey($size);
        $row = match (true) {
            null !== $shapeSize && isset($sizes[$shapeSize]) => $shapeSize,
            \is_string($defaultSize) && isset($sizes[$defaultSize]) => $defaultSize,
            default => (string) array_key_first($sizes),
        };
        $pricedPixels = self::pixelsOf($row);

        return [$row, null !== $shapeSize && $pricedPixels > 0.0 ? max(1.0, self::pixelsOf((string) $size) / $pricedPixels) : 1.0];
    }

    /** Pixel count of a WIDTHxHEIGHT size; 0 for anything else. */
    private static function pixelsOf(string $size): float
    {
        return 1 === preg_match('/^\s*(\d+)\s*x\s*(\d+)\s*$/i', $size, $m) ? (float) $m[1] * (float) $m[2] : 0.0;
    }
}
