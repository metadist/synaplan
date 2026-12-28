<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Entity\User;
use App\Repository\UserRepository;

/**
 * What the ZIP says of a person: the name they stored, on one line. Never
 * the mail address of the account: a ZIP is passed on, and with it the
 * address of everyone who wrote in the project.
 */
final readonly class ProjectExportPeople
{
    public function __construct(private UserRepository $users)
    {
    }

    /** Null for a person without a stored name, and for an account that is gone. */
    public function name(int $userId): ?string
    {
        $user = $this->users->find($userId);
        if (!$user instanceof User) {
            return null;
        }
        // One line: a line break in a name would start a note or a heading nobody wrote.
        $name = trim((string) preg_replace('/\s+/u', ' ', mb_scrub((string) $user->getStoredName(), 'UTF-8')));

        return '' === $name ? null : $name;
    }
}
