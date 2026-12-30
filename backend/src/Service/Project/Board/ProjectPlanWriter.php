<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\Item\ProjectItemLimit;
use App\Service\Project\ProjectException;
use App\Service\Project\Sharing\ProjectPrivacy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Writes a plan a chat run made for a project: its steps as open items,
 * at once (owner, 2026-12-23). Every item is logged under the answer of
 * that run, so the line under the answer names them and one "Undo" takes
 * the whole plan back.
 *
 * A step is read like an item added by hand ({@see ProjectItemInput}): a
 * step that does not fit its kind is left out and named to the run, the
 * others are written. What stands on the board already, or was turned
 * down, is not written a second time. A plan that was taken back with
 * "Undo" was not turned down: asked for again, all of it is written again
 * (#4211). A limit of items the operator set holds. A suggestion the board
 * made from the same message makes way for the step that says it again
 * ({@see ProjectPlanSuggestions}).
 */
final readonly class ProjectPlanWriter
{
    public const KINDS = [ProjectItem::KIND_TASK, ProjectItem::KIND_DATE, ProjectItem::KIND_DECISION, ProjectItem::KIND_COST];

    public const ON_BOARD = 'is on the board already';
    public const TURNED_DOWN = 'was turned down by the person before';
    public const FULL = 'the board is full';

    private const DAY = '/^\d{4}-\d{2}-\d{2}$/';
    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemInput $input,
        private ProjectItemChanger $changer,
        private ProjectItemLimit $limit,
        private EntityManagerInterface $em,
        private ProjectPlanSuggestions $suggestions,
        private ProjectPrivacy $privacy,
    ) {
    }

    /**
     * @param list<mixed> $steps what the run passed, in the order to do it
     * @param int|null    $runId the run's row, for the log
     *
     * @return array{changes: list<array{action: string, stage: int, item: string, kind: string}>, skipped: list<string>} what was written, and one line per step that was not
     */
    public function write(Project $project, int $userId, int $questionId, int $answerId, ?int $runId, array $steps, \DateTimeZone $zone): array
    {
        $projectId = (int) $project->getId();
        $titles = [];
        $changes = [];
        $skipped = [];

        $made = $this->suggestions->made($projectId, $answerId);
        $this->em->wrapInTransaction(function () use ($project, $made, $steps, $projectId, $userId, $questionId, $answerId, $runId, $zone, &$titles, &$changes, &$skipped): void {
            $project = $this->privacy->hold($project);
            // Held before anything is read without a lock, see ProjectBoardWriter::write().
            $waiting = $this->suggestions->waiting($projectId, $made);
            if (!$this->privacy->isIn($project, $userId)) {
                // Removed while the run worked.
                return;
            }
            $place = $this->privacy->ofMessage($project, $questionId, $userId);
            $waiting = array_filter($waiting, $place->mayChange(...));
            $sort = $this->items->countInProject($projectId);
            $room = $this->limit->room($projectId);
            // The plan is its tasks and dates: they come first, in their order, on the board, in the line under the answer and when the board runs full.
            usort($steps, static fn (mixed $a, mixed $b): int => self::after($a) <=> self::after($b));
            foreach ($steps as $step) {
                $title = \is_array($step) && \is_string($step['title'] ?? null) ? trim($step['title']) : '';
                $kind = \is_array($step) && \is_string($step['kind'] ?? null) ? $step['kind'] : ProjectItem::KIND_TASK;
                $name = '' === $title ? 'a step without a title' : '"'.$title.'"';
                if (!\is_array($step) || !\in_array($kind, self::KINDS, true)) {
                    $skipped[] = $name.': kind must be one of '.implode(', ', self::KINDS);
                    continue;
                }
                try {
                    $fields = $this->input->read(self::body($step, $kind, $title), $kind, $zone, true);
                } catch (ProjectException $e) {
                    $skipped[] = $name.': '.$e->getMessage();
                    continue;
                }
                $item = new ProjectItem(Uuid::v4()->toRfc4122(), $projectId, $kind, ProjectItem::STATE_OPEN, (string) $fields['title'], ProjectItem::SOURCE_MESSAGE, $userId);
                $item->setSourceId($questionId);
                $item->setVisibility($place->visibility);
                if (\in_array($kind, [ProjectItem::KIND_TASK, ProjectItem::KIND_DATE], true)) {
                    $fields['sort'] = $sort + 1;
                }
                try {
                    $this->changer->apply($item, $fields);
                    $this->changer->checkTimes($item);
                } catch (ProjectException $e) {
                    $skipped[] = $name.': '.$e->getMessage();
                    continue;
                }
                $titles[$kind] ??= $this->taken($projectId, $place->readerId, $kind);
                $key = self::plain($item->getTitle());
                $covered = $this->suggestions->covered($waiting, $item);
                $own = [] !== array_filter($covered, static fn (ProjectItem $suggestion): bool => self::plain($suggestion->getTitle()) === $key);
                if (isset($titles[$kind][$key]) && !$own) {
                    $skipped[] = $name.': '.($titles[$kind][$key] ? self::ON_BOARD : self::TURNED_DOWN);
                    continue;
                }
                if (!$room->takes(1 - \count($covered))) {
                    $skipped[] = $name.': '.self::FULL;
                    continue;
                }
                foreach ($covered as $at => $suggestion) {
                    unset($waiting[$at], $titles[$kind][self::plain($suggestion->getTitle())]);
                    $this->suggestions->withdraw($suggestion);
                    $room->free();
                }
                $sort = $item->getSort() ?? $sort;
                $this->em->persist($item);
                $this->em->flush();
                $row = new ProjectItemLog($projectId, (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, $userId, ProjectBoardStage::WRITTEN);
                $row->setMessageId($answerId);
                $row->setRunId($runId);
                $this->em->persist($row);
                $room->fill();
                $titles[$kind][$key] = true;
                $changes[] = ['action' => ProjectBoardWriter::ADDED, 'stage' => ProjectBoardStage::WRITTEN, 'item' => $item->getUuid(), 'kind' => $kind];
            }
            $this->em->flush();
        });

        return ['changes' => $changes, 'skipped' => $skipped];
    }

    /**
     * The step as the fields of its kind: a day, with a time of day when
     * one is known, is when a task is due and when a date starts.
     *
     * @param array<mixed> $step
     *
     * @return array<string, mixed>
     */
    private static function body(array $step, string $kind, string $title): array
    {
        $body = ['title' => $title];
        if (\is_string($step['detail'] ?? null) && '' !== trim($step['detail'])) {
            $body['detail'] = trim($step['detail']);
        }
        $day = \is_string($step['day'] ?? null) ? trim($step['day']) : '';
        $time = \is_string($step['time'] ?? null) ? trim($step['time']) : '';
        if (1 === preg_match(self::DAY, $day)) {
            $when = 1 === preg_match(self::TIME, $time) ? $day.'T'.$time : $day;
            if (ProjectItem::KIND_TASK === $kind) {
                $body['dueAt'] = $when;
            } elseif (ProjectItem::KIND_DATE === $kind) {
                $body['startAt'] = $when;
            }
        } elseif ('' !== $day && \in_array($kind, [ProjectItem::KIND_TASK, ProjectItem::KIND_DATE], true)) {
            throw ProjectException::invalid('day must be YYYY-MM-DD');
        }
        if (ProjectItem::KIND_COST === $kind && \array_key_exists('amount', $step)) {
            $body['amount'] = $step['amount'];
            $body['estimated'] = true;
        }

        return $body;
    }

    private static function after(mixed $step): int
    {
        return \is_array($step) && \in_array($step['kind'] ?? null, [ProjectItem::KIND_DECISION, ProjectItem::KIND_COST], true) ? 1 : 0;
    }

    /**
     * @return array<string, bool> the plain titles of one kind that are taken: true is on the board, false is turned down
     */
    private function taken(int $projectId, int $readerId, string $kind): array
    {
        $dropped = array_fill_keys(array_map(self::plain(...), $this->items->turnedDownTitlesOfKind($projectId, $readerId, $kind)), false);
        $onBoard = array_fill_keys(array_map(self::plain(...), $this->items->titlesOfKind($projectId, $readerId, $kind, [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED])), true);

        return [...$dropped, ...$onBoard];
    }

    private static function plain(string $title): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($title)));
    }
}
