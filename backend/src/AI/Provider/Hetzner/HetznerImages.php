<?php

declare(strict_types=1);

namespace App\AI\Provider\Hetzner;

use App\AI\Exception\ProviderException;
use App\AI\Image\PngJpegInlineImages;
use App\AI\Image\UnsupportedImageInputException;
use App\AI\Provider\HetznerProvider;

/**
 * Hetzner reads images only as inline base64 data URLs; a link is answered
 * with HTTP 400. A link is refused here with a sentence the user can act on,
 * and not fetched: downloading a caller-supplied URL server-side would be an
 * SSRF vector. Uploaded files already arrive as data URLs.
 *
 * PNG, JPEG, GIF and WebP go up as they are. Any other raster image (an
 * iPhone HEIC, AVIF, BMP, TIFF) is converted to PNG first
 * ({@see PngJpegInlineImages}), so the user does not have to convert it.
 *
 * Read live on 2026-12-16: PNG, JPEG, GIF and WebP are read; HEIC is
 * answered with HTTP 400 ("cannot identify image file"), a link with HTTP 400
 * ("The URL must be from one of the allowed domains").
 */
final class HetznerImages
{
    /** @var list<string> */
    private const READ_MIME_TYPES = ['image/png', 'image/jpeg', 'image/jpg', 'image/gif', 'image/webp'];

    private const LINK_MESSAGE = 'Hetzner reads images only as uploaded files, not as links. Upload the image instead of linking to it.';
    private const FORMAT_MESSAGE = 'Hetzner could not read this image. Save it as PNG, JPEG, GIF or WebP and upload it again.';

    private function __construct()
    {
    }

    /**
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array<string, mixed>>
     */
    public static function inlineOnly(array $messages): array
    {
        foreach ($messages as $index => $message) {
            $content = $message['content'] ?? null;
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $partIndex => $part) {
                if (!is_array($part) || 'image_url' !== ($part['type'] ?? null)) {
                    continue;
                }
                $imageUrl = $part['image_url'] ?? null;
                $url = is_array($imageUrl) ? ($imageUrl['url'] ?? null) : $imageUrl;
                if (!is_string($url) || '' === $url) {
                    continue;
                }
                $inline = self::inlineUrl($url);
                if ($inline !== $url) {
                    $content[$partIndex]['image_url'] = is_array($imageUrl) ? ['url' => $inline] + $imageUrl : ['url' => $inline];
                }
            }
            $messages[$index]['content'] = $content;
        }

        return $messages;
    }

    public static function inlineUrl(string $url): string
    {
        if (!str_starts_with($url, 'data:')) {
            throw new ProviderException(self::LINK_MESSAGE, HetznerProvider::PROVIDER_NAME, null, 400);
        }

        $mimeType = strtolower(trim(strstr(substr($url, 5), ';', true) ?: ''));
        if (in_array($mimeType, self::READ_MIME_TYPES, true)) {
            return $url;
        }

        try {
            return PngJpegInlineImages::toDataUrl($url, 'Hetzner');
        } catch (UnsupportedImageInputException $e) {
            throw new ProviderException(self::FORMAT_MESSAGE, HetznerProvider::PROVIDER_NAME, null, 400, $e);
        }
    }
}
