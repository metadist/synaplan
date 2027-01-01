<?php

declare(strict_types=1);

namespace App\Message;

/**
 * A file was changed in the office editor, and nobody has it open any more.
 * Saving dropped its text, and the search index still has the one before.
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
