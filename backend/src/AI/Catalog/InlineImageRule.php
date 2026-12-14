<?php

declare(strict_types=1);

namespace App\AI\Catalog;

/**
 * Which image inputs a provider accepts in a chat turn.
 */
enum InlineImageRule: string
{
    /** Data URLs of any type and public links. */
    case Any = 'any';

    /** Inline base64 PNG or JPEG only; other formats are transcoded, links are refused. */
    case PngJpegOnly = 'png_jpeg_only';

    /** Inline base64 data URLs of any type; the provider cannot fetch a link. */
    case DataUrlsOnly = 'data_urls_only';

    /** Whether the provider can fetch an image from a public link itself. */
    public function acceptsLinks(): bool
    {
        return self::Any === $this;
    }
}
