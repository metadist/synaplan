<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\User;
use App\Repository\UserRepository;

/**
 * Whether one person has projects. The switch decides for the install
 * ({@see ProjectsConfig::audience()}); while it says "admins", an account
 * without the admin level gets exactly what "off" gives: the routes answer
 * 404 and a chat in a project is a plain chat.
 */
final readonly class ProjectsAccess
{
    public function __construct(
        private ProjectsConfig $config,
        private UserRepository $users,
    ) {
    }

    /** Whether the feature is on for someone; a signed-out caller of an existing feature gets 401, not 404. */
    public function exists(): bool
    {
        return $this->config->isEnabled();
    }

    public function boardExists(): bool
    {
        return $this->config->isBoardEnabled();
    }

    public function allows(?User $user): bool
    {
        return match ($this->config->audience()) {
            ProjectsAudience::Everyone => true,
            ProjectsAudience::Admins => true === $user?->isAdmin(),
            ProjectsAudience::Off => false,
        };
    }

    /**
     * The same for the owner of a chat or a file, where only the id is at
     * hand. The account is read only while the switch says "admins".
     */
    public function allowsOwner(?int $userId): bool
    {
        return match ($this->config->audience()) {
            ProjectsAudience::Everyone => true,
            ProjectsAudience::Admins => null !== $userId && true === $this->users->find($userId)?->isAdmin(),
            ProjectsAudience::Off => false,
        };
    }

    public function allowsBoard(?User $user): bool
    {
        return $this->config->isBoardEnabled() && $this->allows($user);
    }
}
