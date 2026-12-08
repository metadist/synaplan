<?php

declare(strict_types=1);

namespace App\Message;

/**
 * One file of a project, in the background: a picture, film or recording
 * that waits unread is read, then the file is sorted into a group and gets
 * its "Read:" line (`03` §20.4). One message per file, so 150 photos are
 * 150 units read one after another on the budget of the person who added
 * them.
 *
 * Queued in: async_project_files, or async_project_files_bulk for the
 * tail of a big drop ({@see \App\Service\Project\File\ProjectFileLane}).
 */
final readonly class ProcessProjectFile
{
    public function __construct(
        public int $projectId,
        public int $fileId,
    ) {
    }
}
