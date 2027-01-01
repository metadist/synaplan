<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\File;
use App\Message\ReadEditedFileMessage;
use App\Repository\FileRepository;
use App\Repository\UserRepository;
use App\Service\File\FileUploadService;
use App\Service\Multitask\Execution\InputFileText;
use App\Service\Office\Wopi\WopiFileUpdate;
use App\Service\Office\Wopi\WopiLockStore;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads a file again after it was changed in the editor. One that was
 * searchable becomes searchable again, and every other one gets its text back,
 * so that a chat it is attached to knows the new version.
 */
#[AsMessageHandler]
final readonly class ReadEditedFileMessageHandler
{
    public function __construct(
        private FileRepository $files,
        private UserRepository $users,
        private WopiLockStore $locks,
        private FileUploadService $uploads,
        private InputFileText $texts,
    ) {
    }

    public function __invoke(ReadEditedFileMessage $message): void
    {
        $file = $this->files->find($message->fileId);
        // Opened again meanwhile: closing it asks for this once more.
        if (!$file instanceof File || !WopiFileUpdate::isUnread($file) || '' !== $this->locks->current($message->fileId)) {
            return;
        }
        if (!$file->isStale()) {
            $this->texts->ensure($file);

            return;
        }
        $user = $this->users->find($file->getUserId());
        if (null !== $user) {
            $this->uploads->reVectorize($file, $user, $file->getGroupKey() ?? '');
        }
    }
}
