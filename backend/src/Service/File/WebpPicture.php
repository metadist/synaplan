<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Neither Word nor PowerPoint renders WebP reliably, so a document gets a PNG copy.
 */
final class WebpPicture
{
    private function __construct()
    {
    }

    /**
     * The caller owns the returned temporary file and must unlink it.
     *
     * @throws \RuntimeException when the picture cannot be converted
     */
    public static function toPng(string $sourcePath): string
    {
        // The name says WebP; Imagick would decode whatever the content says.
        if (ImageSignature::WEBP !== ImageSignature::ofFile($sourcePath)) {
            throw new \RuntimeException('The document image is named .webp but is not a WebP file');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'ooxml_image_');
        if (false === $temporaryPath) {
            throw new \RuntimeException('Failed to create a temporary file for a WebP document image');
        }

        try {
            if (class_exists(\Imagick::class)) {
                $image = new \Imagick('webp:'.$sourcePath);
                $image->setImageFormat('png');
                $image->writeImage($temporaryPath);
                $image->clear();
                $image->destroy();

                return $temporaryPath;
            }

            if (function_exists('imagecreatefromwebp')) {
                $image = imagecreatefromwebp($sourcePath);
                if (false !== $image && imagepng($image, $temporaryPath)) {
                    imagedestroy($image);

                    return $temporaryPath;
                }
                if (false !== $image) {
                    imagedestroy($image);
                }
            }
        } catch (\Throwable $e) {
            @unlink($temporaryPath);
            throw new \RuntimeException('Failed to convert a WebP document image: '.$sourcePath, 0, $e);
        }

        @unlink($temporaryPath);
        throw new \RuntimeException('WebP document images require Imagick or GD WebP support');
    }
}
