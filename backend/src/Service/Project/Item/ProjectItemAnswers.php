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
        private ProjectItemChanger $changer,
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
        $this->em->wrapInTransaction(function () use ($project, $userId, $answer, $uuids, &$changed): void {
            // Under a lock: two clicks answer a proposal once.
            $items = $this->items->lockVisibleByUuids((int) $project->getId(), $userId, $uuids);
            $this->items->lockChildren((int) $project->getId(), array_map(static fn (ProjectItem $item): int => (int) $item->getId(), $items));
            foreach ($items as $item) {
                $done = self::UNDO === $answer
                    ? $this->takeBack($project, $item, $userId)
                    : $this->decide($project, $item, $userId, self::ACCEPT === $answer);
                if ($done) {
                    $changed[] = $item;
                }
            }
        });

        return ['items' => $changed, 'kept' => \count($uuids) - \count($changed)];
    }

    private function decide(Project $project, ProjectItem $item, int $userId, bool $yes): bool
    {
        if (ProjectItem::STATE_PROPOSED === $item->getState()) {
            $body = ['state' => $yes ? ProjectItem::STATE_OPEN : ProjectItem::STATE_DROPPED];
        } elseif (ProjectItem::STATE_DROPPED !== $item->getState() && null !== $item->getProposedChange()) {
            $body = ['proposedChange' => $yes ? 'accept' : 'reject'];
        } else {
            return false;
        }

        try {
            $this->service->update($project, $item->getUuid(), $userId, $body);
        } catch (ProjectException) {
            // A change that breaks a rule stays a proposal, and the others are answered all the same.
            $this->em->refresh($item);

            return false;
        }

        return true;
    }

    /** Puts an item back to how it waited, when this person's answer is the last thing that happened to it. */
    private function takeBack(Project $project, ProjectItem $item, int $userId): bool
    {
        $projectId = (int) $project->getId();
        $latest = $this->logs->latestOfItem((int) $item->getId());
        if (null === $latest || $latest->getByUserId() !== $userId || !\in_array($latest->getAction(), self::ANSWERED, true)) {
            return false;
        }

        $now = ProjectItemSnapshot::of($item);
        $start = $item->getStartAt();
        ProjectItemSnapshot::restore($item, $latest->getBefore() ?? []);
        $this->em->persist(new ProjectItemLog($projectId, (int) $item->getId(), ProjectItemLog::ACTION_UNDONE, $now, $userId, $latest->getStage()));
        if (ProjectItem::KIND_DATE === $item->getKind()) {
            foreach ($this->changer->moveChildren($item, $start, $this->zone->of($project)) as $child => $before) {
                $this->em->persist(new ProjectItemLog($projectId, $child, ProjectItemLog::ACTION_UPDATED, $before, $userId, $latest->getStage()));
            }
        }
        $this->em->flush();

        return true;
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
