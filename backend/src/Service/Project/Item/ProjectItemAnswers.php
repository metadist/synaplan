<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\ProjectException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * One answer to several proposals at once: "Add all", "Reject all", and the
 * undo of an answer. A proposal is an item that waits for a yes, or a change
 * that waits on an item.
 *
 * What does not wait any more, changed since, or is not an item the person
 * sees in this project is left as it is and counted, so a page that is
 * behind the board never overwrites anything.
 */
final readonly class ProjectItemAnswers
{
    public const ACCEPT = 'accept';
    public const REJECT = 'reject';
    public const UNDO = 'undo';

    /** The answers an undo takes back. */
    private const ANSWERED = [ProjectItemLog::ACTION_ACCEPTED, ProjectItemLog::ACTION_REJECTED];

    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemLogRepository $logs,
        private ProjectItemService $service,
        private ProjectZone $zone,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param array<string, mixed> $body `items` (uuids) and `answer`
     *
     * @return array{items: list<ProjectItem>, kept: int} the items it changed, and how many it left alone
     */
    public function answer(Project $project, int $userId, array $body): array
    {
        $answer = $body['answer'] ?? null;
        if (!\in_array($answer, [self::ACCEPT, self::REJECT, self::UNDO], true)) {
            throw ProjectException::invalid('answer must be one of: accept, reject, undo');
        }
        $uuids = self::uuids($body['items'] ?? null);

        $changed = [];
        // Stored once, by the transaction: a flush looks at every item loaded, so one per item takes minutes for thousands.
        $this->em->wrapInTransaction(function () use ($project, $userId, $answer, $uuids, &$changed): void {
            // Under a lock: two clicks answer a proposal once.
            $items = $this->items->lockVisibleByUuids((int) $project->getId(), $userId, $uuids);
            $ids = array_map(static fn (ProjectItem $item): int => (int) $item->getId(), $items);
            $children = [];
            foreach ($this->items->lockChildren((int) $project->getId(), $ids) as $child) {
                $children[(int) $child->getParentId()][] = $child;
            }
            $latest = self::UNDO === $answer ? $this->logs->latestOfItems($ids) : [];
            $zone = $this->zone->of($project);
            foreach ($items as $item) {
                $id = (int) $item->getId();
                $change = self::UNDO === $answer
                    ? $this->takeBack($item, $userId, $latest[$id] ?? null)
                    : $this->decide($project, $item, $userId, self::ACCEPT === $answer);
                if (null === $change) {
                    continue;
                }
                $changed[] = $item;
                foreach ($this->service->log($change, $userId, $zone, $children[$id] ?? []) as $moved) {
                    // Moved with its date just now, so the answer is no longer the last thing that happened to it.
                    unset($latest[$moved]);
                }
            }
        });

        return ['items' => $changed, 'kept' => \count($uuids) - \count($changed)];
    }

    private function decide(Project $project, ProjectItem $item, int $userId, bool $yes): ?ProjectItemChange
    {
        if (ProjectItem::STATE_PROPOSED === $item->getState()) {
            $body = ['state' => $yes ? ProjectItem::STATE_OPEN : ProjectItem::STATE_DROPPED];
        } elseif (ProjectItem::STATE_DROPPED !== $item->getState() && null !== $item->getProposedChange()) {
            $body = ['proposedChange' => $yes ? 'accept' : 'reject'];
        } else {
            return null;
        }

        try {
            return $this->service->change($project, $item, $userId, $body);
        } catch (ProjectException) {
            // A change that breaks a rule stays a proposal, and the others are answered all the same.
            return null;
        }
    }

    /** Puts an item back to how it waited, when this person's answer is the last thing that happened to it. */
    private function takeBack(ProjectItem $item, int $userId, ?ProjectItemLog $latest): ?ProjectItemChange
    {
        if (null === $latest || $latest->getByUserId() !== $userId || !\in_array($latest->getAction(), self::ANSWERED, true)) {
            return null;
        }

        $now = ProjectItemSnapshot::of($item);
        $start = $item->getStartAt();
        ProjectItemSnapshot::restore($item, $latest->getBefore() ?? []);

        return new ProjectItemChange($item, ProjectItemLog::ACTION_UNDONE, $now, $start, $latest->getStage());
    }

    /**
     * @return non-empty-list<string>
     */
    private static function uuids(mixed $value): array
    {
        $uuids = [];
        foreach (\is_array($value) ? $value : [] as $uuid) {
            if (!\is_string($uuid)) {
                throw ProjectException::invalid('items must be a list of item ids');
            }
            $uuids[strtolower($uuid)] = true;
        }
        if ([] === $uuids) {
            throw ProjectException::invalid('items must be a list of item ids');
        }

        return array_map(strval(...), array_keys($uuids));
    }
}
