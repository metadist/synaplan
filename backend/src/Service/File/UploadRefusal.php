<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Why the upload refused a file, as a code the app says in the person's
 * language. Each place that refuses a file names its code itself: the limit
 * for reading files, the storage quota and the checks of the file in
 * {@see FileStorageService}. Nothing reads a code out of an English sentence,
 * so rewording one cannot lose the reason.
 */
final class UploadRefusal
{
    public const TYPE = 'type_refused';
    public const TOO_LARGE = 'too_large';
    public const EMPTY = 'empty';
    public const RATE = 'rate_limited';
    public const STORAGE_FULL = 'storage_full';
    public const FAILED = 'failed';
}
