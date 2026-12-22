<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemRepository;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Tasks, dates, decisions, costs and notes of a project, changed by hand
 * through the API. Every change writes one log row. The caller has already
 * resolved the project for the signed-in person; an item is only ever looked
 * up inside that project and among the items that person may see.
 */
final readonly class ProjectItemService
{
    /** The kind an item may belong to, per kind (a task to its date, a cost to its decision). */
    private const PARENT_KIND = [
        ProjectItem::KIND_TASK => ProjectItem::KIND_DATE,
        ProjectItem::KIND_COST => ProjectItem::KIND_DECISION,
    ];

    /** Allowed state changes and the log action each one writes. */
    private const TRANSITIONS = [
        ProjectItem::STATE_PROPOSED => [ProjectItem::STATE_OPEN => ProjectItemLog::ACTION_ACCEPTED, ProjectItem::STATE_DROPPED => ProjectItemLog::ACTION_REJECTED],
        ProjectItem::STATE_OPEN => [ProjectItem::STATE_DONE => ProjectItemLog::ACTION_DONE, ProjectItem::STATE_DROPPED => ProjectItemLog::ACTION_DROPPED],
        ProjectItem::STATE_DONE => [ProjectItem::STATE_OPEN => ProjectItemLog::ACTION_RESTORED, ProjectItem::STATE_DROPPED => ProjectItemLog::ACTION_DROPPED],
        ProjectItem::STATE_DROPPED => [ProjectItem::STATE_OPEN => ProjectItemLog::ACTION_RESTORED],
    ];

    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemInput $input,
        private ProjectItemChanger $changer,
        private ProjectZone $zone,
        private ProjectsConfig $config,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<ProjectItem>
     */
    public function list(Project $project, int $viewerId, ?string $kind, ?string $state, bool $waitingOnly): array
    {
        if (null !== $kind && !\in_array($kind, ProjectItem::KINDS, true)) {
            throw ProjectException::invalid('kind must be one of: '.implode(', ', ProjectItem::KINDS));
        }
        if (null !== $state && !\in_array($state, ProjectItem::STATES, true)) {
            throw ProjectException::invalid('state must be one of: '.implode(', ', ProjectItem::STATES));
        }
        if ($waitingOnly) {
            [$kind, $state] = [ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN];
        }

        return $this->items->listVisible((int) $project->getId(), $viewerId, $kind, $state, $waitingOnly);
    }

    public function get(Project $project, string $uuid, int $viewerId): ProjectItem
    {
        $item = $this->items->findVisible((int) $project->getId(), strtolower($uuid), $viewerId);
        if (null === $item) {
            throw ProjectException::notFound('Item');
        }

        return $item;
    }

    /**
     * Something the person adds by hand is written at once (`open`).
     *
     * @param array<string, mixed> $body
     */
    public function create(Project $project, int $userId, array $body): ProjectItem
    {
        return $this->createAll($project, $userId, [$body])[0];
    }

    /**
     * Several things added by hand in one go: all of them, or none.
     *
     * @param non-empty-list<array<string, mixed>> $bodies
     * @param \DateTimeZone|null                   $zone   of times without a zone, the project's when not given
     *
     * @return non-empty-list<ProjectItem>
     */
    public function createAll(Project $project, int $userId, array $bodies, ?\DateTimeZone $zone = null): array
    {
        $zone ??= $this->zone->of($project);
        $read = array_map(function (array $body) use ($zone): array {
            $kind = $body['kind'] ?? null;
            unset($body['kind']);

            return [$kind, $this->input->read($body, \is_string($kind) ? $kind : '', $zone, true)];
        }, $bodies);
        $this->assertRoom($project, \count($bodies));
        $items = array_map(fn (array $entry): ProjectItem => $this->build($project, $userId, $entry[0], $entry[1]), $read);

        $projectId = (int) $project->getId();
        $this->em->wrapInTransaction(function () use ($items, $projectId, $userId): void {
            foreach ($items as $item) {
                $this->em->persist($item);
                $this->em->flush();
                $this->em->persist(new ProjectItemLog($projectId, (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, $userId));
            }
            $this->em->flush();
        });

        return $items;
    }

    public function hasRoom(Project $project, int $more): bool
    {
        return $this->items->countInProject((int) $project->getId()) + $more <= $this->config->maxItems();
    }

    /** Refuses when the project cannot take this many more items. */
    public function assertRoom(Project $project, int $more): void
    {
        if (!$this->hasRoom($project, $more)) {
            throw ProjectException::invalid('This project holds the most items it can ('.$this->config->maxItems().')');
        }
    }

    /**
     * @param array<string, mixed> $fields as returned by ProjectItemInput::read()
     */
    private function build(Project $project, int $userId, string $kind, array $fields): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), $kind, ProjectItem::STATE_OPEN, (string) $fields['title'], ProjectItem::SOURCE_MANUAL, $userId);
        $fields['parentId'] = $this->parent($project, $kind, $fields['parentId'] ?? null, $userId);
        $this->changer->apply($item, $fields);
        $this->changer->checkTimes($item);

        return $item;
    }

    /**
     * Changes only the fields the body sends. A state change writes its own
     * action (done, dropped, restored, accepted, rejected); anything else is
     * `updated`. Moving a date moves the tasks that belong to it.
     * `proposedChange` (accept or reject), sent alone, decides the change
     * that waits on the item.
     *
     * @param array<string, mixed> $body
     */
    public function update(Project $project, string $uuid, int $userId, array $body): ProjectItem
    {
        if (\array_key_exists('kind', $body)) {
            throw ProjectException::invalid('the kind of an item cannot be changed');
        }
        $item = $this->get($project, $uuid, $userId);
        if (\array_key_exists('proposedChange', $body)) {
            return $this->decide($project, $item, $userId, $body);
        }
        $fields = $this->input->read($body, $item->getKind(), $this->zone->of($project), false);
        if ([] === $fields) {
            return $item;
        }
        $action = $this->action($item, $fields['state'] ?? null);
        if (\array_key_exists('parentId', $fields)) {
            $fields['parentId'] = $this->parent($project, $item->getKind(), $fields['parentId'], $userId);
        }
        $this->write($project, $item, $fields, $userId, $action, null);

        return $item;
    }

    /**
     * Yes applies the proposed change under the rules of any other change
     * and logs it as `accepted`; no only takes the proposal away.
     *
     * @param array<string, mixed> $body
     */
    private function decide(Project $project, ProjectItem $item, int $userId, array $body): ProjectItem
    {
        $answer = $body['proposedChange'];
        if (1 !== \count($body) || !\in_array($answer, ['accept', 'reject'], true)) {
            throw ProjectException::invalid('proposedChange is accept or reject, sent without other fields');
        }
        $change = $item->getProposedChange();
        if (null === $change) {
            throw ProjectException::invalid('nothing is proposed for this item');
        }
        if ('reject' === $answer) {
            $before = ProjectItemSnapshot::of($item);
            $item->setProposedChange(null);
            $this->em->persist(new ProjectItemLog((int) $project->getId(), (int) $item->getId(), ProjectItemLog::ACTION_REJECTED, $before, $userId, $change['stage']));
            $this->em->flush();

            return $item;
        }
        $fields = $this->input->read($change['fields'], $item->getKind(), $this->zone->of($project), false);
        $this->action($item, $fields['state'] ?? null);
        // What the AI proposes never moves an item under another one.
        unset($fields['parentId']);
        $this->write($project, $item, $fields, $userId, ProjectItemLog::ACTION_ACCEPTED, $change['stage']);

        return $item;
    }

    /**
     * @param array<string, mixed> $fields as returned by ProjectItemInput::read()
     */
    private function write(Project $project, ProjectItem $item, array $fields, int $userId, string $action, ?int $stage): void
    {
        $zone = $this->zone->of($project);
        $this->changer->assertAllDayKeepsTimes($item, $fields);

        $before = ProjectItemSnapshot::of($item);
        $oldStart = $item->getStartAt();
        $this->changer->apply($item, $fields);
        $this->changer->checkTimes($item);
        // Decided, or the item was closed or reopened by hand: the proposal no longer fits it.
        if (ProjectItemLog::ACTION_ACCEPTED === $action || \array_key_exists('state', $fields)) {
            $item->setProposedChange(null);
        }
        $projectId = (int) $project->getId();

        $this->em->wrapInTransaction(function () use ($item, $projectId, $userId, $action, $stage, $before, $oldStart, $zone): void {
            $this->em->persist(new ProjectItemLog($projectId, (int) $item->getId(), $action, $before, $userId, $stage));
            if (ProjectItem::KIND_DATE === $item->getKind()) {
                foreach ($this->changer->moveChildren($item, $oldStart, $zone) as $child => $childBefore) {
                    $this->em->persist(new ProjectItemLog($projectId, $child, ProjectItemLog::ACTION_UPDATED, $childBefore, $userId, $stage));
                }
            }
            $this->em->flush();
        });
    }

    private function action(ProjectItem $item, ?string $state): string
    {
        if (null === $state || $state === $item->getState()) {
            return ProjectItemLog::ACTION_UPDATED;
        }
        $action = self::TRANSITIONS[$item->getState()][$state] ?? null;
        if (null === $action) {
            throw ProjectException::invalid('a '.$item->getState().' item cannot become '.$state);
        }

        return $action;
    }

    /**
     * The parent must be an item of the same project that the person can
     * see, of the one kind this kind may belong to.
     */
    private function parent(Project $project, string $kind, mixed $uuid, int $userId): ?int
    {
        if (null === $uuid) {
            return null;
        }
        $parent = \is_string($uuid) ? $this->items->findVisible((int) $project->getId(), $uuid, $userId) : null;
        if (null === $parent) {
            throw ProjectException::invalid('parentId is not an item of this project');
        }
        if ((self::PARENT_KIND[$kind] ?? null) !== $parent->getKind()) {
            throw ProjectException::invalid('a '.$kind.' cannot belong to a '.$parent->getKind());
        }

        return $parent->getId();
    }
}
