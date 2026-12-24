<?php

declare(strict_types=1);

namespace App\Message;

/**
 * One file of a project, once its text is in the index: read it for the
 * project's board. What it says is proposed, never written.
 *
 * Queued in: async_project_files_bulk.
 */
final readonly class ReadProjectFileForBoard
{
    public function __construct(
        public int $projectId,
        public int $fileId,
        /** How often the reading stopped because the model gave no answer. */
        public int $failures = 0,
        /** The mark on the file's row this message belongs to; a newer mark means a newer message is on its way. */
        public int $queuedAt = 0,
    ) {
    }
}
