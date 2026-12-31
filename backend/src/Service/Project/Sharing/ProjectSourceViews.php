<?php

declare(strict_types=1);

namespace App\Service\Project\Sharing;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Repository\ProjectFileRepository;
use App\Service\Chat\Shared\WriterNames;
use App\Service\Project\File\ProjectFolderFiles;
use App\Service\Project\File\ProjectSourcePresenter;
use App\Service\Project\ProjectSource;

/**
 * Sources as one person reads them: with who added each, who sees it and
 * whether the reader may move or remove it.
 */
final readonly class ProjectSourceViews
{
    public function __construct(
        private ProjectFileRepository $files,
        private WriterNames $names,
        private ProjectSourcePresenter $presenter,
        private ProjectFileSight $sight,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function file(Project $project, int $viewerId, File $file): array
    {
        return $this->of($project, $viewerId, [$this->presenter->presentInProject($project, $file, null, $this->sight->of($project, $viewerId))])[0];
    }

    /**
     * @param list<ProjectSource> $sources
     *
     * @return list<array<string, mixed>>
     */
    public function of(Project $project, int $viewerId, array $sources): array
    {
        $known = $this->files->accountsAndVisibility((int) $project->getId(), array_column($sources, 'id'));
        $isShared = null !== $this->sight->of($project, $viewerId);
        $names = $this->names->byId(array_values(array_diff(array_unique(array_column($known, 'account')), [$viewerId])));

        return array_map(static function (ProjectSource $source) use ($project, $viewerId, $known, $names, $isShared): array {
            // A source that was deleted a moment ago is nobody's any more.
            $account = $known[$source->id]['account'] ?? $viewerId;
            // Without a row only the person it lies with sees it, once anybody else is in the project.
            $withoutRow = $isShared ? ProjectFile::VISIBILITY_PRIVATE : ProjectFile::VISIBILITY_PROJECT;

            return [
                ...$source->toArray(),
                'addedBy' => $account === $viewerId ? null : ['id' => $account, 'name' => $names[$account]],
                'canManage' => ProjectFolderFiles::manages($project, $account, $viewerId),
                'visibility' => $known[$source->id]['visibility'] ?? $withoutRow,
            ];
        }, $sources);
    }
}
