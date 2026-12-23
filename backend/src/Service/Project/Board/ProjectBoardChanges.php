<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemPresenter;

/**
 * What the extraction wrote after an answer, for the line under it:
 * "Added: … · Undo" and the proposals that wait for a yes. Read from the
 * log, so the line is the same after a reload, and only for the person
 * whose message it was.
 */
final readonly class ProjectBoardChanges
{
    /** One request names at most this many answers: one page of a chat. */
    public const MAX_ANSWERS = 100;

    public function __construct(
        private ProjectItemLogRepository $logs,
        private ProjectItemRepository $items,
        private ProjectItemPresenter $presenter,
    ) {
    }

    /**
     * `canUndo`: the item is still as this answer left it, so "Undo" puts
     * it back. A change that waits on an item is listed only under the
     * answer it came from.
     *
     * @param list<int> $messageIds
     *
     * @return list<array{messageId: int, changes: list<array{action: string, stage: int, undone: bool, canUndo: bool, item: array<string, mixed>}>}> only answers that wrote something
     */
    public function ofAnswers(Project $project, int $userId, array $messageIds): array
    {
        $projectId = (int) $project->getId();
        /** @var array<int, array<int, array{rows: list<ProjectItemLog>, undone: bool}>> $byAnswer answer => item => its rows */
        $byAnswer = [];
        foreach ($this->logs->ofAnswers($projectId, $userId, \array_slice($messageIds, 0, self::MAX_ANSWERS)) as $row) {
            $answer = (int) $row->getMessageId();
            $byAnswer[$answer][$row->getItemId()] ??= ['rows' => [], 'undone' => false];
            if (ProjectItemLog::ACTION_UNDONE === $row->getAction()) {
                $byAnswer[$answer][$row->getItemId()]['undone'] = true;
            } else {
                $byAnswer[$answer][$row->getItemId()]['rows'][] = $row;
            }
        }
        if ([] === $byAnswer) {
            return [];
        }

        $itemIds = array_values(array_unique(array_merge(...array_map(array_keys(...), array_values($byAnswer)))));
        $items = [];
        foreach ($this->items->visibleByIds($projectId, $userId, $itemIds) as $item) {
            $items[(int) $item->getId()] = $item;
        }
        $shapes = [];
        foreach ($this->presenter->items($projectId, array_values($items), $userId) as $index => $shape) {
            $shapes[array_keys($items)[$index]] = $shape;
        }
        $latest = $this->logs->latestOfItems(array_keys($items));

        $answers = [];
        foreach ($byAnswer as $answer => $entries) {
            $changes = [];
            foreach ($entries as $itemId => ['rows' => $rows, 'undone' => $undone]) {
                if (!isset($items[$itemId])) {
                    continue;
                }
                $newest = $latest[$itemId] ?? null;
                $common = [
                    'undone' => $undone,
                    'canUndo' => !$undone && null !== $newest && $newest->getMessageId() === $answer && $newest->getByUserId() === $userId,
                    'item' => $shapes[$itemId],
                ];
                foreach (self::entries($rows, $items[$itemId], $answer, $undone) as [$action, $stage]) {
                    $changes[] = ['action' => $action, 'stage' => $stage, ...$common];
                }
            }
            if ([] !== $changes) {
                $answers[] = ['messageId' => $answer, 'changes' => $changes];
            }
        }

        return $answers;
    }

    /**
     * What one answer did to one item: what it wrote, and the change it
     * proposed while that one still waits (or was taken back).
     *
     * @param list<ProjectItemLog> $rows oldest first
     *
     * @return list<array{0: string, 1: int}> action and stage
     */
    private static function entries(array $rows, ProjectItem $item, int $answer, bool $undone): array
    {
        $entries = [];
        $suggested = null;
        foreach ($rows as $row) {
            $action = self::action($row);
            if (ProjectBoardWriter::SUGGESTED === $action) {
                $suggested = $row;
            } elseif (null !== $action && [] === $entries) {
                $entries[] = [$action, (int) $row->getStage()];
            }
        }
        if (null !== $suggested && ($undone || ($item->getProposedChange()['messageId'] ?? null) === $answer)) {
            $entries[] = [ProjectBoardWriter::SUGGESTED, (int) $suggested->getStage()];
        }

        return $entries;
    }

    private static function action(ProjectItemLog $row): ?string
    {
        return match ($row->getAction()) {
            ProjectItemLog::ACTION_CREATED => ProjectBoardStage::WRITTEN === $row->getStage() ? ProjectBoardWriter::ADDED : ProjectBoardWriter::PROPOSED,
            ProjectItemLog::ACTION_UPDATED => ProjectBoardWriter::UPDATED,
            ProjectItemLog::ACTION_ACCEPTED => ProjectBoardWriter::ACCEPTED,
            ProjectItemLog::ACTION_SUGGESTED => ProjectBoardWriter::SUGGESTED,
            default => null,
        };
    }
}
