<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use App\Entity\Project;
use App\Entity\User;
use App\Repository\ProjectExportQuery;
use App\Service\Chat\ChatActionPolicy;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectPresenter;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\Sharing\ProjectFileSight;

/**
 * A project to take along, as one ZIP in open formats (`03` §22). Each part
 * has its own writer; what the person may see is decided by
 * {@see ProjectExportQuery}. The shape of `project.json` is
 * `docs/schemas/project-export.schema.json`.
 */
final readonly class ProjectExport
{
    private const FORMAT = 'synaplan-project';
    /** 2 since a cost may be in another currency than the project's (item `currency`). */
    private const VERSION = 2;

    public function __construct(
        private ProjectExportQuery $query,
        private ProjectExportFiles $files,
        private ProjectExportItems $items,
        private ProjectExportChats $chats,
        private ProjectPresenter $presenter,
        private ProjectZone $zone,
        private ProjectsAccess $access,
        private ProjectsConfig $config,
        private ChatActionPolicy $chatPolicy,
        private ProjectFileSight $sight,
    ) {
    }

    /**
     * How large the export will be, whole and by group.
     *
     * @return array{files: int, bytes: int, tooLarge: bool, chatsLeftOut: bool, groups: list<array{group: string, files: int, bytes: int, tooLarge: bool}>}
     */
    public function plan(Project $project, User $user): array
    {
        $groups = $this->query->groups($project->getGroupKey(), $this->sight->viewer($project, (int) $user->getId()));
        $bytes = array_sum(array_column($groups, 'bytes'));

        return [
            'files' => array_sum(array_column($groups, 'files')),
            'bytes' => $bytes,
            'tooLarge' => $this->isTooLarge($bytes),
            'chatsLeftOut' => !$this->chatPolicy->canExport($user->getId()),
            'groups' => array_map(fn (array $group): array => [...$group, 'tooLarge' => $this->isTooLarge($group['bytes'])], $groups),
        ];
    }

    /**
     * Collects everything that goes into the ZIP.
     *
     * @param string|null $group  only the files of this group; '' for the files without one
     * @param string|null $screen the zone of the person's screen, for a project without a zone of its own
     *
     * @throws ProjectException when there is no such group, or more than the operator allows in one export
     */
    public function collect(Project $project, User $user, ?string $group, ?string $screen): ProjectExportSpool
    {
        $plan = $this->plan($project, $user);
        $wanted = null === $group ? $plan : array_find($plan['groups'], static fn (array $one): bool => $one['group'] === $group);
        if (null === $wanted) {
            throw ProjectException::notFound('Group');
        }
        if ($wanted['tooLarge']) {
            throw ProjectException::exportTooLarge();
        }

        $scope = new ProjectExportScope(
            $project,
            $this->sight->viewer($project, (int) $user->getId()),
            $group,
            $this->access->allowsBoardOwner($project->getUserId()),
            !$plan['chatsLeftOut'],
            $this->zone->of($project, $screen),
        );
        $spool = new ProjectExportSpool();
        $lists = ['items' => new ProjectExportList(), 'files' => new ProjectExportList(), 'chats' => new ProjectExportList()];
        if ($scope->hasBoard) {
            $this->items->write($scope, $spool, $lists['items']);
        }
        if ($scope->hasChats) {
            $this->chats->write($scope, $spool, $lists['chats']);
        }
        $this->files->write($scope, array_column($plan['groups'], 'group'), $spool, $lists['files']);
        $this->writeProject($scope, $spool, $lists);

        return $spool;
    }

    private function isTooLarge(int $bytes): bool
    {
        $max = $this->config->exportMaxBytes();

        return null !== $max && $bytes > $max;
    }

    /**
     * @param array<string, ProjectExportList> $lists
     */
    private function writeProject(ProjectExportScope $scope, ProjectExportSpool $spool, array $lists): void
    {
        $stream = ProjectExportSpool::temporary();
        $head = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exportedAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            'onlyGroup' => $scope->group,
            'leftOut' => array_keys(array_filter(['board' => !$scope->hasBoard, 'chats' => !$scope->hasChats])),
            'project' => $this->presenter->project($scope->project),
        ];
        ProjectExportSpool::put($stream, '{');
        foreach ($head as $key => $value) {
            ProjectExportSpool::put($stream, "\n  ".ProjectExportList::json($key).': '.ProjectExportList::json($value).',');
        }
        $last = array_key_last($lists);
        foreach ($lists as $key => $list) {
            ProjectExportSpool::put($stream, "\n  ".ProjectExportList::json($key).': ');
            $list->writeTo($stream);
            ProjectExportSpool::put($stream, $key === $last ? '' : ',');
        }
        ProjectExportSpool::put($stream, "\n}\n");
        $spool->add('project.json', $stream);
    }
}
