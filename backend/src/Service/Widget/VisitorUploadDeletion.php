<?php

declare(strict_types=1);

namespace App\Service\Widget;

use App\Entity\File;
use App\Service\File\FileGroupDeletionService;
use App\Service\File\UserUploadPathBuilder;

/**
 * Deletes a file a widget visitor uploaded, with its search index entries.
 *
 * Earlier releases indexed such files under the widget's owner. Search leaves
 * those entries out only while the file's row says that a visitor uploaded
 * it, so they have to go before the row does. The widget and the session that
 * name the owner can be gone by then; the folder of the file still does.
 */
final readonly class VisitorUploadDeletion
{
    public function __construct(
        private FileGroupDeletionService $files,
        private UserUploadPathBuilder $paths,
    ) {
    }

    /**
     * @param int $ownerId the widget's owner as far as the caller knows, for a file outside an account's folder
     */
    public function delete(File $upload, int $ownerId = 0): void
    {
        $this->files->deleteFile($this->paths->userIdOf($upload->getFilePath()) ?? $ownerId, $upload);
    }
}
