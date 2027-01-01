<?php

declare(strict_types=1);

namespace App\Message;

/**
 * A file was changed in the office editor. Saving dropped its text, and the
 * search index still has the one before. Asked for when the last one closes the
 * document, and some time after the first save in case nobody does.
 *
 * Queued in: async_index (same priority as other file-index work).
 */
final readonly class ReadEditedFileMessage
{
    public function __construct(
        public int $fileId,
    ) {
    }
}
