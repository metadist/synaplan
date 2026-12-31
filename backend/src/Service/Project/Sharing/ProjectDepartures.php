<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Doctrine\ReadCommitted;
use App\Entity\Project;
use App\Repository\ChatRepository;
use App\Repository\ProjectLeaverRepository;
use App\Repository\ProjectMemberFeedRepository;
use App\Repository\ProjectRepository;
use App\Repository\ProjectVisibilityRepository;
use App\Service\Iam\ConversationFeedbackCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Clears up after people who are no longer in a project, however they went:
 * they left, the owner removed them or their group, they left the group, or
 * their account is deleted. Their access ended with the row that gave it;
 * this is about what they leave behind. Asking twice changes nothing.
 */
final readonly class ProjectDepartures
{
    public function __construct(
        private ProjectLeaverRepository $leavers,
        private ProjectMembers $members,
        private ProjectRepository $projects,
        private ProjectChatHandOver $chats,
        private ChatRepository $shared,
        private ProjectMemberFeedRepository $feeds,
        private ProjectVisibilityRepository $visibility,
        private ConversationFeedbackCleanup $feedback,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    /** Everybody who has something in the project and is not in it any more. */
    public function settle(Project $project): void
    {
        $projectId = (int) $project->getId();
        foreach (array_diff($this->leavers->peopleWithTraces($projectId, $project->getUserId()), $this->members->invitedTo($project)) as $userId) {
            $this->clearUp($project, $userId, false);
        }
        foreach ($this->shared->idsSharedInProjects([$projectId], 0) as $chatId) {
            $chat = $this->shared->find($chatId);
            try {
                null === $chat || $this->feedback->withdrawDerivedFromChat($chat);
            } catch (\Throwable $e) {
                $this->logger->error('ProjectDepartures: what a former member noted about a chat was not withdrawn', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * The projects a group is in, to be asked before the group or its shares go.
     *
     * @return list<string>
     */
    public function projectsOfGroup(int $groupId): array
    {
        return $this->members->sharedWithGroup($groupId);
    }

    /**
     * After a change of a group. The change itself stands whatever happens
     * here; what is left lies until somebody else leaves the project.
     *
     * @param list<string> $uuids
     */
    public function settleAll(array $uuids): void
    {
        foreach ($this->projects->findByUuids($uuids) as $project) {
            try {
                $this->settle($project);
            } catch (\Throwable $e) {
                $this->logger->error('ProjectDepartures: what former members have in a project was not cleared up', ['project_id' => $project->getId(), 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * The account goes, whatever rows still name it.
     *
     * @return \Closure(): void for after the commit
     */
    public function erase(int $userId): \Closure
    {
        $after = [];
        foreach ($this->leavers->projectsWithTracesOf($userId) as $projectId) {
            $project = $this->projects->findById($projectId);
            if (null !== $project) {
                $after[] = $this->clearUp($project, $userId, true);
            }
        }

        return static function () use ($after): void {
            foreach ($after as $do) {
                $do();
            }
        };
    }

    /** @return \Closure(): void what is left to do after the commit; done already unless the account is erased */
    private function clearUp(Project $project, int $userId, bool $isErased): \Closure
    {
        $projectId = (int) $project->getId();
        $ownerId = $project->getUserId();
        /** @var list<\Closure(): void> $steps */
        $steps = ReadCommitted::during($this->em->getConnection(), fn (): array => $this->em->wrapInTransaction(function () use ($project, $projectId, $userId, $ownerId, $isErased): array {
            $held = $this->projects->held($projectId);
            // Invited again in the meantime: then there is nobody to clear up after.
            if (null === $held || (!$isErased && \in_array($userId, $this->members->invitedTo($project), true))) {
                return [];
            }
            $this->feeds->remove($projectId, $userId);
            $this->visibility->dropPrivateItemsOf($projectId, $userId);

            return $this->chats->settle($projectId, $userId, $ownerId);
        }));
        $after = static function () use ($steps): void {
            foreach ($steps as $step) {
                $step();
            }
        };
        if (!$isErased) {
            $after();
        }

        return $after;
    }
}
