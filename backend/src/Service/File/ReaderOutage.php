<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * Tells a file without text from a file no reader could read just now. An
 * empty text comes back in both cases; only the first is an answer about the
 * file.
 */
final class ReaderOutage
{
    /** Key of the reading's details, set when one of several readers did not answer. */
    public const KEY = 'reader_down';

    /** @param array<string, mixed> $meta what the reader said besides the text */
    public static function in(array $meta): bool
    {
        // `refused`: the reader did answer, it cannot read this file.
        // `vision_failed` without an error: no page of the PDF got an answer.
        return true === ($meta[self::KEY] ?? false)
            || (isset($meta['error']) && true !== ($meta['refused'] ?? false))
            || 'vision_failed' === ($meta['strategy'] ?? null);
    }

    /**
     * Whether the readers did answer, and none could open the file: it is
     * damaged, encrypted, or a mail nobody can read.
     *
     * @param array<string, mixed> $meta what the reader said besides the empty text
     */
    public static function refused(array $meta): bool
    {
        return !self::in($meta) && (true === ($meta['refused'] ?? false) || isset($meta['failure']));
    }
}
