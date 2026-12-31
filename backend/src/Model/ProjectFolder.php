<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The folder of a project as the readers of one chat may use it. A file lies
 * in the account of who added it, whoever's chat it is read in.
 */
final readonly class ProjectFolder
{
    /**
     * @param array<int, non-empty-list<int>>|null $files the files the readers see, by the account they lie in; null for the whole folder of the owner, empty for none
     */
    public function __construct(
        public int $ownerId,
        public string $groupKey,
        public ?array $files = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->files;
    }

    /**
     * @return list<int> the accounts with files the readers see
     */
    public function accounts(): array
    {
        return null === $this->files ? [$this->ownerId] : array_keys($this->files);
    }

    /**
     * @return list<int>|null null for every file of the folder
     */
    public function fileIds(): ?array
    {
        return null === $this->files ? null : array_merge(...array_values($this->files));
    }
}
