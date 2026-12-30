<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Index the next part of a file that was too large for the request that read
 * it. One message works for a few seconds and hands the rest to the next one,
 * so a file of any size never holds a worker. A message for a step already
 * done, or for a run that was replaced, does nothing.
 *
 * Queued in: async_project_files_bulk (what a person waits for goes first)
 * Handled by: IndexFileChunksHandler
 */
final readonly class IndexFileChunks
{
    public function __construct(
        public int $userId,
        public int $fileId,
        public string $token,
        public int $step,
    ) {
    }
}
