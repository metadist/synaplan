<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Service\File\FileHelper;

/**
 * The name a generated image or video is stored under:
 * `media_{user}_{provider}_{unix time}_{suffix}.{ext}`.
 *
 * The user, the provider and the clock only help an operator read a directory
 * listing. The random suffix is what keeps two generations apart: one user can
 * finish several files with one provider in the same second, and a name
 * without it made the later file overwrite the earlier one.
 */
final class StoredMediaName
{
    private const SUFFIX_BYTES = 4;

    /** Matches the names built here and the ones earlier releases built without the suffix. */
    public const PATTERN = '/^media_\d+_[a-z0-9]+_\d{10}(?:_[0-9a-f]{8})?\.[a-z0-9]+$/i';

    public static function build(int $userId, string $provider, string $extension): string
    {
        return sprintf(
            'media_%d_%s_%d_%s.%s',
            $userId,
            FileHelper::sanitizeProviderName($provider),
            time(),
            bin2hex(random_bytes(self::SUFFIX_BYTES)),
            $extension,
        );
    }

    public static function matches(string $filename): bool
    {
        return 1 === preg_match(self::PATTERN, $filename);
    }
}
