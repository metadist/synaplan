<?php

declare(strict_types=1);

namespace App\Service\Chat\Erasure;

use App\Entity\File;
use App\Repository\DeletedMessageFiles;
use App\Repository\FileRepository;
use App\Service\File\FileGroupDeletionService;
use App\Service\File\FileStorageService;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Files are treated by ownership, not by where they entered (#1826): a file
 * attached to or generated in a chat is an ordinary entry in the file manager
 * of the person it belongs to, so it is taken out of the message and kept.
 * Three things belong to the conversation itself and go: a session-only
 * (incognito) file with its vectors and revisions, the audio of a reply that
 * was read aloud, and a stored file whose path only the deleted messages name.
 * As long as a file of anybody or another message names it, it stays.
 *
 * Runs first, while the messages still lead to their files. The files go
 * after the commit. A session-only file that is left then goes with
 * `app:files:reap-ephemeral`.
 */
#[AsTaggedItem(priority: 100)]
final readonly class ChatFileEraser implements ChatDataEraserInterface
{
    public function __construct(
        private DeletedMessageFiles $messageFiles,
        private FileRepository $files,
        private FileGroupDeletionService $deletion,
        private FileStorageService $storage,
    ) {
    }

    public function erase(ChatErasure $erasure): void
    {
        $sessionOnly = $this->messageFiles->sessionOnly($erasure->people, $erasure->messageIds);
        $paths = $this->messageFiles->pathsOutsideTheLibrary($erasure->people, $erasure->messageIds, $sessionOnly);
        $spoken = $this->messageFiles->spokenReplies($erasure->messageIds);
        $this->messageFiles->detach($erasure->people, $erasure->messageIds);

        foreach ($sessionOnly as $fileId) {
            $erasure->afterCommit(function () use ($fileId): void {
                $file = $this->files->find($fileId);
                if ($file instanceof File) {
                    $this->deletion->deleteFile($file->getUserId(), $file);
                }
            });
        }
        if ([] !== $spoken) {
            $erasure->afterCommit(function () use ($spoken, $erasure): void {
                foreach ($this->messageFiles->spokenAndNamedByNobody($spoken, $erasure->people) as $path) {
                    $this->storage->deleteFile($path);
                }
            });
        }
        $erasure->checkStoredFiles($paths);
    }

    public static function covers(): array
    {
        return [];
    }
}
