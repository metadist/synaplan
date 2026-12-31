<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Model\ProjectItemEvent;
use App\Repository\ProjectItemRepository;
use App\Service\Project\ProjectException;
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
        private ProjectItemLimit $limit,
        private EntityManagerInterface $em,
    ) {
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
        $this->limit->assertRoom((int) $project->getId(), \count($bodies));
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
        return $this->limit->room((int) $project->getId())->takes($more);
    }

    /**
     * @param array<string, mixed> $fields as returned by ProjectItemInput::read()
     */
    private function build(Project $project, int $userId, string $kind, array $fields): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), $kind, ProjectItem::STATE_OPEN, (string) $fields['title'], ProjectItem::SOURCE_MANUAL, $userId);
        $parent = $this->parent($project, $kind, $fields['parentId'] ?? null, $userId);
        if (null !== $parent) {
            // What belongs to something only its author sees is theirs alone too.
            $item->setVisibility($parent->getVisibility());
        }
        $fields['parentId'] = $parent?->getId();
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
        $change = $this->change($project, $item, $userId, $body);
        if (null !== $change) {
            $this->em->wrapInTransaction(function () use ($project, $change, $userId): void {
                $this->log($change, $userId, $this->zone->of($project));
                $this->em->flush();
            });
        }

        return $item;
    }

    /**
     * The change of {@see update()} made on the item, with nothing stored
     * yet: the caller logs it ({@see log()}) and flushes, so many items can
     * be answered and stored in one go. A refused change leaves the item as
     * it was.
     *
     * @param array<string, mixed> $body
     *
     * @return ProjectItemChange|null null when the body changes nothing
     */
    public function change(Project $project, ProjectItem $item, int $userId, array $body): ?ProjectItemChange
    {
        if (\array_key_exists('proposedChange', $body)) {
            return $this->decide($project, $item, $body);
        }
        $fields = $this->input->read($body, $item->getKind(), $this->zone->of($project), false);
        if ([] === $fields) {
            return null;
        }
        $action = $this->action($item, $fields['state'] ?? null);
        if (ProjectItemLog::ACTION_DROPPED === $action && ProjectItem::KIND_NOTE === $item->getKind()
            && !\in_array($userId, [$item->getCreatedBy(), $project->getUserId()], true)
        ) {
            throw ProjectException::forbidden('Only its author or the owner of the project can delete a note');
        }
        if (\array_key_exists('parentId', $fields)) {
            $fields['parentId'] = $this->parent($project, $item->getKind(), $fields['parentId'], $userId)?->getId();
        }

        $change = $this->write($item, $fields, $action, null);
        if (ProjectItemLog::ACTION_REJECTED === $action && null !== $version = $item->getSourceVersion()) {
            $item->refuseSourceVersion($version);
        }

        return $change;
    }

    /**
     * Logs a change, and moves the tasks of a date that moved. Within a
     * transaction; the caller flushes.
     *
     * @param list<ProjectItem>|null $children of the item when the caller holds them locked, else they are read
     *
     * @return list<int> the tasks that moved with it
     */
    public function log(ProjectItemChange $change, int $userId, \DateTimeZone $zone, ?array $children = null): array
    {
        $item = $change->item;
        $this->em->persist(new ProjectItemLog($item->getProjectId(), (int) $item->getId(), $change->action, $change->before, $userId, $change->stage));
        if (ProjectItem::KIND_DATE !== $item->getKind()) {
            return [];
        }
        $moved = $this->changer->moveChildren($item, $change->oldStart, $zone, $children);
        foreach ($moved as $child => $before) {
            $this->em->persist(new ProjectItemLog($item->getProjectId(), $child, ProjectItemLog::ACTION_UPDATED, $before, $userId, $change->stage));
        }

        return array_keys($moved);
    }

    /**
     * Yes applies the proposed change under the rules of any other change
     * and logs it as `accepted`; no only takes the proposal away, and the
     * next calendar file that asked something else has its turn.
     *
     * @param array<string, mixed> $body
     */
    private function decide(Project $project, ProjectItem $item, array $body): ProjectItemChange
    {
        $answer = $body['proposedChange'];
        if (1 !== \count($body) || !\in_array($answer, ['accept', 'reject'], true)) {
            throw ProjectException::invalid('proposedChange is accept or reject, sent without other fields');
        }
        $proposed = $item->getProposedChange();
        if (null === $proposed) {
            throw ProjectException::invalid('nothing is proposed for this item');
        }
        if ('reject' === $answer) {
            $before = ProjectItemSnapshot::of($item);
            $others = \array_slice(ProjectItemQuestions::of($item), 1);
            self::refuse($item);
            ProjectItemQuestions::put($item, $others);

            return new ProjectItemChange($item, ProjectItemLog::ACTION_REJECTED, $before, $item->getStartAt(), $proposed['stage']);
        }
        $fields = $this->input->read($proposed['fields'], $item->getKind(), $this->zone->of($project), false);
        $this->action($item, $fields['state'] ?? null);
        // What the AI proposes never moves an item under another one.
        unset($fields['parentId']);

        $change = $this->write($item, $fields, ProjectItemLog::ACTION_ACCEPTED, $proposed['stage']);
        if (isset($proposed['fileId']) && ProjectItem::SOURCE_FILE === $item->getSourceKind()) {
            // It says what that file says from now on.
            $item->setSourceId($proposed['fileId']);
        }
        if (null !== $event = ProjectItemEvent::fromArray($proposed['event'] ?? null)) {
            $item->holdSourceEvent($event);
        }

        return $change;
    }

    /**
     * @param array<string, mixed> $fields as returned by ProjectItemInput::read()
     */
    private function write(ProjectItem $item, array $fields, string $action, ?int $stage): ProjectItemChange
    {
        $this->changer->assertAllDayKeepsTimes($item, $fields);
        // Tried on a copy: a change that breaks a rule never touches the item.
        $tried = clone $item;
        $this->changer->apply($tried, $fields);
        $this->changer->checkTimes($tried);

        $before = ProjectItemSnapshot::of($item);
        $oldStart = $item->getStartAt();
        $this->changer->apply($item, $fields);
        // Decided, or the item was closed or reopened by hand: the proposal no longer fits it.
        if (ProjectItemLog::ACTION_ACCEPTED === $action) {
            $item->setProposedChange(null);
        } elseif (\array_key_exists('state', $fields)) {
            self::refuse($item);
        }

        return new ProjectItemChange($item, $action, $before, $oldStart, $stage);
    }

    /**
     * Takes the proposed change away. What a calendar file asked is
     * remembered as refused; a question from before its version was kept
     * with it left that version on the item.
     */
    private static function refuse(ProjectItem $item): void
    {
        $proposed = $item->getProposedChange();
        $version = $proposed['event']['version'] ?? $item->getSourceVersion();
        if (isset($proposed['fileId']) && null !== $version) {
            $item->refuseSourceVersion($version);
        }
        $item->setProposedChange(null);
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
    private function parent(Project $project, string $kind, mixed $uuid, int $userId): ?ProjectItem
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

        return $parent;
    }
}
