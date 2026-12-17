<?php

declare(strict_types=1);

namespace App\Service\Project\File;

/**
 * Why the upload refused a file, as a code the app translates. The upload
 * answers with English sentences; the code is read from how each begins, so
 * a person sees the reason in their language and never the list of endings.
 */
final class UploadRefusal
{
    public const TYPE = 'type_refused';
    public const TOO_LARGE = 'too_large';
    public const EMPTY = 'empty';
    public const RATE = 'rate_limited';
    public const STORAGE_FULL = 'storage_full';
    public const FAILED = 'failed';

    private const PREFIXES = [
        'File type not allowed' => self::TYPE,
        'File too large' => self::TOO_LARGE,
        'File appears to be empty' => self::EMPTY,
        'Rate limit exceeded' => self::RATE,
        'Storage limit exceeded' => self::STORAGE_FULL,
    ];

    public static function codeOf(string $error): string
    {
        foreach (self::PREFIXES as $prefix => $code) {
            if (str_starts_with($error, $prefix)) {
                return $code;
            }
        }

        return self::FAILED;
    }
}
