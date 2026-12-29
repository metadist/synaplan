<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemSnapshot;
use App\Service\Project\ProjectCurrency;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Undo" under an answer: takes back everything that answer's extraction
 * wrote for this person. An item it added is dropped, an item it changed
 * gets its fields back, a proposed change is taken away.
 *
 * An item that was changed since is kept as it is and counted, so the
 * person's own later work is never overwritten. A second undo of the same
 * answer changes nothing.
 *
 * A project that took its currency from a cost of this answer has none of
 * its own again, unless the person picked a currency since or anything
 * else was written in the project after that cost: what came later may
 * have been written in that currency.
 */
final readonly class ProjectBoardUndo
{
    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemLogRepository $logs,
        private EntityManagerInterface $em,
        private ProjectCurrency $currency,
    ) {
    }

    /**
     * @return array{restored: int, kept: int} items put back, and items left alone because they changed since
     */
    public function ofAnswer(Project $project, int $userId, int $messageId): array
    {
        $projectId = (int) $project->getId();
        $result = ['restored' => 0, 'kept' => 0];
        $this->em->wrapInTransaction(function () use ($project, $projectId, $userId, $messageId, &$result): void {
            // The log is read once the project is held: a currency the person picks in this moment is in it or not, never half.
            $project = $this->currency->hold($project);
            /** @var array<int, ProjectItemLog> $first the oldest row of this answer per item */
            $first = [];
            /** @var array<int, ProjectItemLog> $taught the newest row of this answer per item the project took its currency with */
            $taught = [];
            foreach ($this->logs->ofAnswers($projectId, $userId, [$messageId]) as $row) {
                if (ProjectItemLog::ACTION_UNDONE === $row->getAction()) {
                    continue;
                }
                $first[$row->getItemId()] ??= $row;
                if (null !== ProjectCurrency::learnedWith($row->getBefore())) {
                    $taught[$row->getItemId()] = $row;
                }
            }
            $items = $this->items->lockInProject($projectId, array_keys($first));
            foreach ($first as $itemId => $row) {
                $item = $items[$itemId] ?? null;
                $latest = $this->logs->latestOfItem($itemId);
                if (null === $item || null === $latest) {
                    continue;
                }
                // An item the person may not see (any more) is not theirs to put back.
                if (ProjectItem::VISIBILITY_PROJECT !== $item->getVisibility() && $item->getCreatedBy() !== $userId) {
                    continue;
                }
                if ($latest->getMessageId() !== $messageId || $latest->getByUserId() !== $userId) {
                    // A proposal the person already answered is settled: there is nothing to keep or take back.
                    if (ProjectItemLog::ACTION_SUGGESTED !== $row->getAction()) {
                        ++$result['kept'];
                    }
                    continue;
                }
                if (ProjectItemLog::ACTION_UNDONE === $latest->getAction()) {
                    continue;
                }
                $now = ProjectItemSnapshot::of($item);
                if (ProjectItemLog::ACTION_CREATED === $row->getAction()) {
                    $item->setState(ProjectItem::STATE_DROPPED);
                } else {
                    ProjectItemSnapshot::restore($item, $row->getBefore() ?? []);
                }
                $undone = new ProjectItemLog($projectId, $itemId, ProjectItemLog::ACTION_UNDONE, $now, $userId, $row->getStage());
                $undone->setMessageId($messageId);
                $this->em->persist($undone);
                ++$result['restored'];
                if (isset($taught[$itemId])) {
                    $this->currency->forget($project, $taught[$itemId], $userId, $messageId);
                }
            }
            $this->em->flush();
        });

        return $result;
    }
}
