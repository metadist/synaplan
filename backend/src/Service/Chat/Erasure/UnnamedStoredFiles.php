<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Repository\DeletedMessageFiles;
use App\Service\File\FileStorageService;

/**
 * Deletes the stored files that nobody names any more once their messages are
 * gone. Runs after the outermost commit and after the other cleanups, because
 * it reads whole tables and nothing else should wait for it.
 */
final readonly class UnnamedStoredFiles
{
    public function __construct(
        private DeletedMessageFiles $messageFiles,
        private FileStorageService $storage,
    ) {
    }

    /**
     * @param list<string> $paths what {@see ChatErasure::storedFilesToCheck()} holds
     */
    public function delete(array $paths): void
    {
        foreach ($this->messageFiles->namedByNobody($paths) as $path) {
            $this->storage->deleteFile($path);
        }
    }
}
