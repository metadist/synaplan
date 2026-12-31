<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Project;
use App\Repository\ProjectMemberFeedRepository;
use App\Repository\ProjectVisibilityRepository;

/**
 * What a person had in a project for themselves: their calendar address,
 * their private items and their files. Their chats are handed over beside
 * this ({@see ProjectChatHandOver}).
 */
final readonly class ProjectBelongings
{
    public function __construct(
        private ProjectMemberFeedRepository $feeds,
        private ProjectVisibilityRepository $visibility,
        private ProjectFileRelease $files,
    ) {
    }

    /**
     * Within the transaction that holds the project.
     *
     * @return \Closure(): void what is left to do after the commit, unless the account is erased
     */
    public function takeOut(Project $held, int $userId): \Closure
    {
        $projectId = (int) $held->getId();
        $this->feeds->remove($projectId, $userId);
        $this->visibility->dropPrivateItemsOf($projectId, $userId);

        return $this->files->filesOf($held, $userId);
    }
}
