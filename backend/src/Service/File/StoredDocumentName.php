<?php

declare(strict_types=1);

namespace App\Service\File;

/**
 * The name a generated document is stored under:
 * `{name}_{unix time}_{suffix}.{ext}`.
 *
 * The name and the clock only help an operator read a directory listing; the
 * person sees the file's own name, which is kept on its row. The random
 * suffix is what keeps two documents apart: one user can make two documents
 * with the same name in the same second, and a path without it made the later
 * file overwrite the earlier one while both rows pointed at it.
 */
final class StoredDocumentName
{
    private const SUFFIX_BYTES = 4;
    private const MAX_NAME_LENGTH = 100;
    private const FALLBACK_NAME = 'document';
    private const FALLBACK_EXTENSION = 'bin';

    /**
     * @param string $filename  the name the document is shown under, with or without an extension
     * @param string $extension the extension of the stored file
     */
    public static function build(string $filename, string $extension): string
    {
        return sprintf(
            '%s_%d_%s.%s',
            self::name($filename),
            time(),
            bin2hex(random_bytes(self::SUFFIX_BYTES)),
            self::extension($extension),
        );
    }

    private static function name(string $filename): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($filename, PATHINFO_FILENAME)) ?? '';
        $safe = preg_replace('/_+/', '_', $safe) ?? $safe;
        $name = substr(trim($safe, '._'), 0, self::MAX_NAME_LENGTH);

        return '' !== $name ? $name : self::FALLBACK_NAME;
    }

    private static function extension(string $extension): string
    {
        $extension = strtolower(ltrim($extension, '.'));

        return 1 === preg_match('/^[a-z0-9]+$/', $extension) ? $extension : self::FALLBACK_EXTENSION;
    }
}
