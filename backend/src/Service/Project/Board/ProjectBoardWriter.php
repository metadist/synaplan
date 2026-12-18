<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\Item\ProjectItemSnapshot;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Writes what the extraction read out of one turn onto the board, under the
 * stage of each statement ({@see ProjectBoardStage}) and the same field
 * rules as the API ({@see ProjectItemInput}). Every change is logged with
 * the answer's message and its stage, so one "Undo" finds what that answer
 * wrote and the undo rate can be counted.
 *
 * An entry that breaks a rule is left out; the others are still written.
 * A proposed change to an item that exists, and every "this is done", is
 * kept on the item as its proposed change (`suggested`) until the person
 * says yes or no: nothing is closed or changed without the person. A yes
 * to a proposal opens it as it stands and
 * changes none of its fields. An item is read again under a lock before
 * it is changed, so what the person did meanwhile is not overwritten.
 */
final readonly class ProjectBoardWriter
{
    public const ADDED = 'added';
    public const PROPOSED = 'proposed';
    public const UPDATED = 'updated';
    public const ACCEPTED = 'accepted';
    public const SUGGESTED = 'suggested';

    /** The fields of a proposed change that the question under the answer names. */
    private const SHOWN = ['title' => true, 'dueAt' => true, 'startAt' => true, 'endAt' => true, 'amount' => true];

    /** A title that is on the board, or that the person turned down, is not added again. */
    private const TAKEN = [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED, ProjectItem::STATE_DROPPED];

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
     * @param list<ProjectBoardOp> $ops
     * @param list<ProjectItem>    $listed the items the model was given, in the order it saw them (number 1 first)
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}>
     */
    public function write(Project $project, int $userId, string $message, int $questionId, int $answerId, array $ops, array $listed): array
    {
        $turn = new ProjectBoardTurn(
            (int) $project->getId(),
            $userId,
            $message,
            $questionId,
            $answerId,
            $this->zone->of($project),
            1 === \count(array_filter($listed, static fn (ProjectItem $item): bool => ProjectItem::STATE_PROPOSED === $item->getState())),
        );
        $room = $this->config->maxItems() - $this->items->countInProject($turn->projectId);
        $titles = [];
        $changes = [];
        $this->em->wrapInTransaction(function () use ($ops, $listed, $turn, &$room, &$titles, &$changes): void {
            foreach ($ops as $op) {
                try {
                    $change = ProjectBoardOp::ADD === $op->op
                        ? $this->add($op, $turn, $room, $titles)
                        : $this->change($op, $listed[($op->ref ?? 0) - 1] ?? null, $turn);
                } catch (ProjectException) {
                    continue;
                }
                if (null !== $change) {
                    // Each change is on its own: one that is refused later takes none with it.
                    $this->em->flush();
                    $changes[] = $change;
                }
            }
        });

        return $changes;
    }

    /**
     * @param array<string, array<string, true>> $titles the titles taken, by kind, read once per kind
     *
     * @return array{action: string, stage: int, item: string, kind: string}|null
     */
    private function add(ProjectBoardOp $op, ProjectBoardTurn $turn, int &$room, array &$titles): ?array
    {
        $fields = $this->input->read($op->fields, $op->kind, $turn->zone, true);
        $titles[$op->kind] ??= array_fill_keys(array_map(self::plain(...), $this->items->titlesOfKind($turn->projectId, $op->kind, self::TAKEN)), true);
        $key = self::plain((string) $fields['title']);
        // The same news told twice leaves one item (G23).
        if ($room < 1 || isset($titles[$op->kind][$key])) {
            return null;
        }

        $stage = ProjectBoardStage::of($op, $turn->message);
        $written = ProjectBoardStage::WRITTEN === $stage;
        $item = new ProjectItem(
            Uuid::v4()->toRfc4122(),
            $turn->projectId,
            $op->kind,
            $written ? ProjectItem::STATE_OPEN : ProjectItem::STATE_PROPOSED,
            (string) $fields['title'],
            ProjectBoardStage::TO_CONFIRM === $stage ? ProjectItem::SOURCE_FILE : ProjectItem::SOURCE_MESSAGE,
            $turn->userId,
        );
        if (ProjectBoardStage::TO_CONFIRM !== $stage) {
            $item->setSourceId($turn->questionId);
        }
        $this->changer->apply($item, $fields);
        $this->changer->checkTimes($item);
        $this->em->persist($item);
        $this->em->flush();
        $this->log($turn, $item, ProjectItemLog::ACTION_CREATED, null, $stage);
        --$room;
        $titles[$op->kind][$key] = true;

        return ['action' => $written ? self::ADDED : self::PROPOSED, 'stage' => $stage, 'item' => $item->getUuid(), 'kind' => $op->kind];
    }

    /**
     * News about an item the model was shown. The item is the one behind
     * the number in that list; an id the model made up finds nothing.
     *
     * @return array{action: string, stage: int, item: string, kind: string}|null
     */
    private function change(ProjectBoardOp $op, ?ProjectItem $item, ProjectBoardTurn $turn): ?array
    {
        if (null === $item || $item->getProjectId() !== $turn->projectId) {
            return null;
        }
        // As stored now, and held until the transaction ends: the list the model saw may be seconds old.
        $this->em->refresh($item, LockMode::PESSIMISTIC_WRITE);
        if (!\in_array($item->getState(), [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED], true)) {
            return null;
        }

        $proposal = ProjectItem::STATE_PROPOSED === $item->getState();
        $stage = ProjectBoardStage::of($op, $turn->message, $item, $turn->onlyProposal);
        $result = ['stage' => $stage, 'item' => $item->getUuid(), 'kind' => $item->getKind()];
        if (ProjectBoardStage::WRITTEN !== $stage) {
            // Already a proposal: nothing new to offer. Otherwise the person decides.
            return $proposal || !$this->suggest($op, $item, $turn, $stage) ? null : ['action' => self::SUGGESTED, ...$result];
        }
        if ($item->getKind() !== $op->kind) {
            return null;
        }
        $before = ProjectItemSnapshot::of($item);
        if ($proposal) {
            // A yes takes the proposal as it stands. What else the model sends with it is not the person's.
            $item->setState(ProjectItem::STATE_OPEN);
            $this->log($turn, $item, ProjectItemLog::ACTION_ACCEPTED, $before, $stage);

            return ['action' => self::ACCEPTED, ...$result];
        }

        $fields = $this->input->read($op->fields, $item->getKind(), $turn->zone, false);
        if ([] === $fields) {
            return null;
        }
        $this->changer->assertAllDayKeepsTimes($item, $fields);
        $oldStart = $item->getStartAt();
        try {
            $this->changer->apply($item, $fields);
            $this->changer->checkTimes($item);
        } catch (ProjectException $e) {
            // The item is as stored again: a refused change must not ride along with the next flush.
            $this->em->refresh($item);

            throw $e;
        }

        $this->log($turn, $item, ProjectItemLog::ACTION_UPDATED, $before, $stage);
        if (ProjectItem::KIND_DATE === $item->getKind()) {
            foreach ($this->changer->moveChildren($item, $oldStart, $turn->zone) as $child => $childBefore) {
                $row = new ProjectItemLog($turn->projectId, $child, ProjectItemLog::ACTION_UPDATED, $childBefore, $turn->userId, $stage);
                $row->setMessageId($turn->answerId);
                $this->em->persist($row);
            }
        }

        return ['action' => self::UPDATED, ...$result];
    }

    /**
     * Keeps a change on the item until the person decides. Only fields the
     * question under the answer names are kept, so a yes never changes
     * more than it shows, and only about an item the person's message
     * names. The change is tried on a copy first: one that
     * could never be accepted is not offered. A proposal from a later
     * answer replaces the one that waits.
     */
    private function suggest(ProjectBoardOp $op, ProjectItem $item, ProjectBoardTurn $turn, int $stage): bool
    {
        $done = ProjectBoardOp::DONE === $op->op;
        // The person's message has to name the item: a model that closes or moves something nobody spoke of is not asked about.
        if ((!$done && $item->getKind() !== $op->kind) || !ProjectBoardEvidence::mentions($item->getTitle(), $turn->message)) {
            return false;
        }
        $fields = $done ? ['state' => ProjectItem::STATE_DONE] : array_intersect_key($op->fields, self::SHOWN);
        if (\is_string($fields['title'] ?? null) && self::plain($fields['title']) === self::plain($item->getTitle())) {
            unset($fields['title']);
        }
        $waiting = $item->getProposedChange();
        $same = null !== $waiting && $waiting['messageId'] === $turn->answerId;
        if ($same) {
            // Two things about one item in one message ("ordered, maybe later anyway") are one proposal.
            $fields = [...$waiting['fields'], ...$fields];
            $stage = max($stage, $waiting['stage']);
        }
        $read = $this->input->read($fields, $item->getKind(), $turn->zone, false);
        if ([] === $read) {
            return false;
        }
        $copy = clone $item;
        $this->changer->assertAllDayKeepsTimes($copy, $read);
        $this->changer->apply($copy, $read);
        $this->changer->checkTimes($copy);

        $before = ProjectItemSnapshot::of($item);
        $item->setProposedChange(['fields' => $fields, 'stage' => $stage, 'messageId' => $turn->answerId]);
        if (!$same) {
            $this->log($turn, $item, ProjectItemLog::ACTION_SUGGESTED, $before, $stage);
        }

        return true;
    }

    /**
     * @param array<string, mixed>|null $before
     */
    private function log(ProjectBoardTurn $turn, ProjectItem $item, string $action, ?array $before, int $stage): void
    {
        $row = new ProjectItemLog($turn->projectId, (int) $item->getId(), $action, $before, $turn->userId, $stage);
        $row->setMessageId($turn->answerId);
        $this->em->persist($row);
    }

    private static function plain(string $title): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($title)));
    }
}
