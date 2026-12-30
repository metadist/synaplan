<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Billing\PremiumFeatureGate;

/**
 * Whether one person has projects. The switch decides for the install
 * ({@see ProjectsConfig::audience()}); while it says "admins", an account
 * without the admin level gets exactly what "off" gives: the routes answer
 * 404 and a chat in a project is a plain chat. While it says "paid", the
 * same holds for an account that pays nothing; what counts as paid is
 * {@see PremiumFeatureGate}, the one place that decides it for every paid
 * feature. The board has its own switch with the same positions
 * ({@see ProjectsConfig::boardAudience()}), and so have calendar files
 * ({@see ProjectsConfig::calendarAudience()}), the export
 * ({@see ProjectsConfig::exportAudience()}) and writing together
 * ({@see ProjectsConfig::sharingAudience()}).
 */
final readonly class ProjectsAccess
{
    public function __construct(
        private ProjectsConfig $config,
        private UserRepository $users,
        private PremiumFeatureGate $plans,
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

    public function calendarExists(): bool
    {
        return $this->config->isCalendarEnabled();
    }

    public function allows(?User $user): bool
    {
        return $this->reaches($this->config->audience(), $user);
    }

    /**
     * The same for the owner of a chat or a file, where only the id is at
     * hand. The account is read only while the switch says "admins" or
     * "paid".
     */
    public function allowsOwner(?int $userId): bool
    {
        return $this->reachesOwner($this->config->audience(), $userId);
    }

    public function allowsBoard(?User $user): bool
    {
        return $this->reaches($this->config->boardAudience(), $user);
    }

    /** Whether the owner of a chat has the board, for the work that runs after an answer. */
    public function allowsBoardOwner(?int $userId): bool
    {
        return $this->reachesOwner($this->config->boardAudience(), $userId);
    }

    public function allowsCalendar(?User $user): bool
    {
        return $this->reaches($this->config->calendarAudience(), $user);
    }

    public function exportExists(): bool
    {
        return $this->config->isExportEnabled();
    }

    public function allowsExport(?User $user): bool
    {
        return $this->reaches($this->config->exportAudience(), $user);
    }

    /** Whether the person who added a file has calendar files, for the work in the background. */
    public function allowsCalendarOwner(?int $userId): bool
    {
        return $this->reachesOwner($this->config->calendarAudience(), $userId);
    }

    /** Whether the owner of a project has the export. */
    public function allowsExportOwner(?int $userId): bool
    {
        return $this->reachesOwner($this->config->exportAudience(), $userId);
    }

    /** Whether projects can be shared at all; false saves the question about one account. */
    public function sharingExists(): bool
    {
        return $this->config->isSharingEnabled();
    }

    /** Whether other people can write in the project chats of this account. */
    public function allowsSharingOwner(?int $userId): bool
    {
        return $this->reachesOwner($this->config->sharingAudience(), $userId);
    }

    private function reaches(ProjectsAudience $audience, ?User $user): bool
    {
        return match ($audience) {
            ProjectsAudience::Everyone => true,
            ProjectsAudience::Paid => null !== $user && $this->plans->isUnlockedFor($user),
            ProjectsAudience::Admins => true === $user?->isAdmin(),
            ProjectsAudience::Off => false,
        };
    }

    private function reachesOwner(ProjectsAudience $audience, ?int $userId): bool
    {
        return match ($audience) {
            ProjectsAudience::Everyone => true,
            ProjectsAudience::Paid, ProjectsAudience::Admins => $this->reaches($audience, null === $userId ? null : $this->users->find($userId)),
            ProjectsAudience::Off => false,
        };
    }
}
