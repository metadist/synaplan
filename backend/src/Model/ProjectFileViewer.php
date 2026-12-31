<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Cuts the folder of a project to what one person may see: the files that are
 * for everybody in the project, and those the person added. A file lies in
 * the account of who added it, so the folder is in the accounts of everybody
 * who is in the project now. Where a query takes a viewer, null means the
 * whole folder in the account of the owner: nobody else is in the project.
 */
final readonly class ProjectFileViewer
{
    /** Nobody in particular: only what everybody in the project sees. */
    public const EVERYBODY = 0;

    /**
     * @param list<int> $accounts who is in the project now, the owner first
     */
    public function __construct(
        public int $projectId,
        public int $userId,
        public int $ownerId,
        public array $accounts,
    ) {
    }

    /**
     * The same person, looking only at the files in these accounts.
     *
     * @param list<int> $accounts
     */
    public function within(array $accounts): self
    {
        return new self($this->projectId, $this->userId, $this->ownerId, $accounts);
    }

    /** The owner sees a file of their own account without a project row too; nobody else does. */
    public function seesWithoutRow(): int
    {
        return $this->userId === $this->ownerId ? $this->ownerId : self::EVERYBODY;
    }
}
