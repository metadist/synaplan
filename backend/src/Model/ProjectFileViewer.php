<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Cuts the folder of a project to what one person may see: the files that are
 * for everybody in the project, and those the person added. Where a query
 * takes one, null means the whole folder.
 */
final readonly class ProjectFileViewer
{
    /** Nobody in particular: only what everybody in the project sees. */
    public const EVERYBODY = 0;

    public function __construct(
        public int $projectId,
        public int $userId,
    ) {
    }
}
