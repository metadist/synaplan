<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The folder of a project as the readers of one chat may use it. It lies in
 * the account of the project's owner, whoever's chat it is read in.
 */
final readonly class ProjectFolder
{
    /**
     * @param list<int>|null $fileIds the files the readers see; null for the whole folder, an empty list for none
     */
    public function __construct(
        public int $ownerId,
        public string $groupKey,
        public ?array $fileIds = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->fileIds;
    }
}
