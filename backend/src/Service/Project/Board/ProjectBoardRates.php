<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItemLog;

/**
 * Counts, from what the item log says happened, how often the board was
 * right: the changes the AI wrote at once and how many of them were taken
 * back, and the proposals and how many got a yes.
 *
 * What an item ended as counts, not every click: a yes that was taken back
 * waits again, and a proposal that was turned down and then put back on the
 * board is a yes. Something from before the period is not counted, also
 * when it was answered within it.
 */
final readonly class ProjectBoardRates
{
    private const WAITING = 'waiting';
    private const ACCEPTED = 'accepted';
    private const REJECTED = 'rejected';

    /**
     * @param iterable<array{item: int, action: string, stage: int|null, message: int|null}> $events one item after the other, each oldest first
     *
     * @return array{changes: array{written: int, undone: int, removed: int}, proposals: array{accepted: int, rejected: int, waiting: int}}
     */
    public static function of(iterable $events): array
    {
        $rates = [
            'changes' => ['written' => 0, 'undone' => 0, 'removed' => 0],
            'proposals' => [self::ACCEPTED => 0, self::REJECTED => 0, self::WAITING => 0],
        ];
        $item = null;
        $rows = [];
        foreach ($events as $event) {
            if ($event['item'] !== $item) {
                self::add($rates, $rows);
                $item = $event['item'];
                $rows = [];
            }
            $rows[] = $event;
        }
        self::add($rates, $rows);

        return $rates;
    }

    /**
     * @param array{changes: array{written: int, undone: int, removed: int}, proposals: array{accepted: int, rejected: int, waiting: int}} $rates
     * @param list<array{item: int, action: string, stage: int|null, message: int|null}>                                                   $rows  of one item
     */
    private static function add(array &$rates, array $rows): void
    {
        $changes = self::changes($rows);
        $rates['changes']['written'] += $changes['written'];
        $rates['changes']['undone'] += $changes['undone'];
        $rates['changes']['removed'] += $changes['removed'];
        foreach (self::proposals($rows) as $outcome) {
            ++$rates['proposals'][$outcome];
        }
    }

    /**
     * What one item got written without being asked: one change per answer.
     * "Removed" is an item the AI added and a person took off the board by
     * hand, later than with "Undo".
     *
     * @param list<array{item: int, action: string, stage: int|null, message: int|null}> $rows
     *
     * @return array{written: int, undone: int, removed: int}
     */
    private static function changes(array $rows): array
    {
        /** @var array<int, bool> $undone message id => whether it was taken back */
        $undone = [];
        $added = false;
        $removed = false;
        foreach ($rows as $row) {
            $message = $row['message'];
            switch ($row['action']) {
                case ProjectItemLog::ACTION_CREATED:
                case ProjectItemLog::ACTION_UPDATED:
                case ProjectItemLog::ACTION_ACCEPTED:
                    if (ProjectBoardStage::WRITTEN === $row['stage'] && null !== $message) {
                        $undone[$message] ??= false;
                        $added = $added || ProjectItemLog::ACTION_CREATED === $row['action'];
                    }
                    break;
                case ProjectItemLog::ACTION_UNDONE:
                    if (null !== $message && isset($undone[$message])) {
                        $undone[$message] = true;
                    }
                    break;
                case ProjectItemLog::ACTION_DROPPED:
                    $removed = $added;
                    break;
                case ProjectItemLog::ACTION_RESTORED:
                    $removed = false;
                    break;
            }
        }

        return ['written' => \count($undone), 'undone' => \count(array_filter($undone)), 'removed' => (int) $removed];
    }

    /**
     * How each proposal about one item ended.
     *
     * @param list<array{item: int, action: string, stage: int|null, message: int|null}> $rows
     *
     * @return list<self::*>
     */
    private static function proposals(array $rows): array
    {
        $ended = [];
        $outcome = null;
        $from = null;
        $answeredBy = null;
        foreach ($rows as $row) {
            $proposed = ProjectItemLog::ACTION_SUGGESTED === $row['action']
                || (ProjectItemLog::ACTION_CREATED === $row['action'] && \in_array($row['stage'], [ProjectBoardStage::PROPOSED, ProjectBoardStage::TO_CONFIRM], true));
            if ($proposed) {
                // A newer proposal takes the place of one that still waits.
                if (null !== $outcome && self::WAITING !== $outcome) {
                    $ended[] = $outcome;
                }
                $outcome = self::WAITING;
                $from = $row['message'];
                $answeredBy = null;
                continue;
            }
            if (null === $outcome) {
                continue;
            }
            $outcome = match ($row['action']) {
                ProjectItemLog::ACTION_ACCEPTED => self::ACCEPTED,
                ProjectItemLog::ACTION_REJECTED => self::REJECTED,
                ProjectItemLog::ACTION_RESTORED => self::REJECTED === $outcome ? self::ACCEPTED : $outcome,
                ProjectItemLog::ACTION_UNDONE => self::afterUndo($outcome, $row['message'], $from, $answeredBy),
                // The item went, and the change that waited on it with it.
                ProjectItemLog::ACTION_DROPPED => self::WAITING === $outcome ? null : $outcome,
                default => $outcome,
            };
            if (\in_array($row['action'], [ProjectItemLog::ACTION_ACCEPTED, ProjectItemLog::ACTION_REJECTED], true)) {
                $answeredBy = $row['message'];
            }
        }
        if (null !== $outcome) {
            $ended[] = $outcome;
        }

        return $ended;
    }

    /**
     * "Undo" under the answer that proposed it is a no. A person who takes
     * their own yes or no back, or an answer of the AI that gave the yes and
     * was undone, makes it wait again. Undoing any other answer changed
     * something else about the item.
     *
     * @param self::* $outcome
     *
     * @return self::*
     */
    private static function afterUndo(string $outcome, ?int $undone, ?int $from, ?int $answeredBy): string
    {
        if (null !== $undone && $undone === $from) {
            return self::REJECTED;
        }

        return null === $undone || $undone === $answeredBy ? self::WAITING : $outcome;
    }
}
