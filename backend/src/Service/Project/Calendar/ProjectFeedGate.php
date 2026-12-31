<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Entity\Project;
use App\Entity\ProjectMemberFeed;
use App\Entity\User;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Security\AccountAccess;
use App\Security\AccountStatusChecker;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectDoor;
use Symfony\Component\Security\Core\Exception\AccountStatusException;

/**
 * Whether the person of a subscription address may still read its project.
 * Nobody is signed in when a calendar app asks, so all of it is asked at
 * every read: the account, the switches and the right to the project.
 */
final readonly class ProjectFeedGate
{
    public function __construct(
        private UserRepository $users,
        private AccountStatusChecker $accounts,
        private ProjectsAccess $access,
        private ProjectRepository $projects,
        private ProjectDoor $door,
    ) {
    }

    /** The project, or null whatever the reason. */
    public function project(ProjectMemberFeed $feed): ?Project
    {
        $user = $this->users->find($feed->getUserId());
        if (!$user instanceof User || !$this->isOpen($user)) {
            return null;
        }
        $project = $this->projects->findById($feed->getProjectId());
        if (null === $project || !$this->access->allowsCalendarOwner($project->getUserId())) {
            return null;
        }
        try {
            // The one check the project page uses.
            return $this->door->enter($project->getUuid(), $feed->getUserId());
        } catch (ProjectException) {
            return null;
        }
    }

    /** As strict as an API key: suspended, waiting for payment or managed by a partner that is off, all closed. */
    private function isOpen(User $user): bool
    {
        if (null !== AccountAccess::credential($user)) {
            return false;
        }
        try {
            $this->accounts->checkPreAuth($user);
        } catch (AccountStatusException) {
            return false;
        }

        return true;
    }
}
