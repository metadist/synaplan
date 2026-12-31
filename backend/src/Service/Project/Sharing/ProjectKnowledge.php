<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\Project;
use App\Repository\ProjectRepository;
use App\Service\RAG\VectorStorage\DTO\RagScope;

/**
 * What a person may search in the folder of a project, asked by the folder's
 * key alone. The files of a shared project lie in several accounts, and not
 * every one of them is for everybody.
 */
final readonly class ProjectKnowledge
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectMembers $members,
        private ProjectChatReaders $readers,
    ) {
    }

    /**
     * @return list<string> the folders of projects that have files in this account
     */
    public function foldersInAccount(int $userId): array
    {
        return $this->projects->folderKeysInAccount($userId);
    }

    /**
     * @return list<RagScope>|null null when the folder is no shared project this person is in
     */
    public function scopes(int $userId, string $groupKey): ?array
    {
        if (!Project::isGroupKey($groupKey)) {
            return null;
        }
        $project = $this->projects->findByUuid(substr($groupKey, \strlen(Project::GROUP_KEY_PREFIX)));
        if (null === $project || !$this->members->has($project, $userId)) {
            return null;
        }
        $folder = $this->readers->folder($project, $userId);

        return null === $folder ? null : RagScope::ofProject($folder);
    }
}
