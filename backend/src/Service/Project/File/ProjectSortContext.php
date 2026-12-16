<?php

declare(strict_types=1);

namespace App\Service\Project\File;

/**
 * What the sorter knows about the project besides the one file: its name,
 * the person's language (a fallback, the files set the project's language), its groups and the other files with the group each has. With
 * the whole folder in view the first file of a drop does not shape the groups
 * for all the others.
 */
final readonly class ProjectSortContext
{
    public const FILES_LISTED = 80;

    /**
     * @param list<string>                              $groups the project's groups, fullest first
     * @param list<array{name: string, group: ?string}> $files  the other files, at most {@see FILES_LISTED}
     */
    public function __construct(
        public string $projectName,
        public string $language,
        public array $groups = [],
        public array $files = [],
    ) {
    }
}
