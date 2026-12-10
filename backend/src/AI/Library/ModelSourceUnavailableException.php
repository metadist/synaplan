<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * A source's list could not be read: no key, a transport error, an HTTP
 * error or a body that is not a model list. The message names the source
 * and the reason, never a key.
 */
final class ModelSourceUnavailableException extends \RuntimeException
{
    /**
     * The list had rows and none of them could be read: a changed format,
     * not an empty catalog, so the last good listing stays.
     */
    public static function noUsableRows(string $source, int $rows): self
    {
        return new self(sprintf('%s answered %d %s and none could be read', $source, $rows, 1 === $rows ? 'row' : 'rows'));
    }
}
