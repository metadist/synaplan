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
use App\Service\Project\Item\ProjectItemRoom;
use App\Service\Project\Item\ProjectItemSnapshot;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectCurrency;
use App\Service\Project\ProjectException;
use App\Service\Project\Sharing\ProjectPlace;
use App\Service\Project\Sharing\ProjectPrivacy;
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
 *
 * What the person turned down is not added again, in whatever words it
 * comes back: the model is shown those entries and says which one an add
 * means ({@see ProjectBoardOp::$again}); a title that is the same text is
 * found without it. One exception (owner, 2026-12-21): the person says it
 * plainly in their own message (stage 1), and had turned it down before
 * the model was asked. Then it is written as a new item; the dropped one
 * stays as it is. A "no" pressed while the model was asked is the newer
 * word and holds.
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

    private const ON_BOARD = [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED];

    /** The changes that put the entry's amount on an item. */
    private const WRITES_AMOUNT = [self::ADDED, self::PROPOSED, self::UPDATED];

    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemInput $input,
        private ProjectItemChanger $changer,
        private ProjectZone $zone,
        private ProjectItemLimit $limit,
        private EntityManagerInterface $em,
        private ProjectCurrency $currency,
        private ProjectPrivacy $privacy,
    ) {
    }

    /**
     * @param list<ProjectBoardOp> $ops
     * @param list<ProjectItem>    $listed     the items the model was given, in the order it saw them (number 1 first)
     * @param list<ProjectItem>    $turnedDown the dropped items the model was given, in the order it saw them (T1 first)
     * @param \DateTimeZone|null   $zone       the zone the model was given the days in; the project's when left out
     * @param list<string>         $replies    what the person replied when the assistant asked them back, as it stands in the message
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}>
     */
    public function write(Project $project, int $userId, string $message, int $questionId, int $answerId, array $ops, array $listed, array $turnedDown = [], ?\DateTimeZone $zone = null, array $replies = []): array
    {
        $before = [];
        foreach ($turnedDown as $item) {
            $before[$item->getKind()][self::plain($item->getTitle())] = true;
        }
        $turn = new ProjectBoardTurn(
            (int) $project->getId(),
            $userId,
            $message,
            $questionId,
            $answerId,
            $zone ?? $this->zone->of($project),
            1 === \count(array_filter($listed, static fn (ProjectItem $item): bool => ProjectItem::STATE_PROPOSED === $item->getState())),
            $before,
            \count($turnedDown),
            $replies,
        );
        $room = $this->limit->room($turn->projectId);
        $titles = [];
        $changes = [];
        $this->em->wrapInTransaction(function () use ($project, $ops, $listed, $turn, $room, &$titles, &$changes): void {
            $project = $this->currency->hold($project);
            // The items are held before anything is read without a lock: from the first such read on, one the person changes meanwhile could not be held any more.
            $locked = $this->lock($ops, $listed, $turn->projectId);
            if (!$this->privacy->isIn($project, $turn->userId)) {
                // Removed while the model was asked.
                return;
            }
            $place = $this->privacy->ofMessage($project, $turn->questionId, $turn->userId);
            foreach ($ops as $op) {
                $item = $locked[self::idOf($op, $listed)] ?? null;
                if (null !== $item && !$place->mayChange($item)) {
                    // What is said in a private chat changes nothing the others see, nor the other way round.
                    continue;
                }
                // A new amount in another currency is not asked about: the question would show the number alone.
                $asked = null === $item || !$this->currency->changes($project, $op, $item);
                $op = $this->currency->noted($project, $op, $item);
                $learned = $place->isPrivate() ? null : $this->currency->learns($project, $op);
                try {
                    $change = ProjectBoardOp::ADD === $op->op
                        ? $this->add($op, $turn, $place, $room, $titles, $learned)
                        : $this->change($op, $item, $turn, $asked, $learned);
                } catch (ProjectException) {
                    continue;
                }
                if (null !== $change) {
                    // A yes to a proposal and a question to the person write no amount: the project learns nothing from them.
                    if (null !== $learned && \in_array($change['action'], self::WRITES_AMOUNT, true)) {
                        $project->setCurrency($learned);
                    }
                    // Each change is on its own: one that is refused later takes none with it.
                    $this->em->flush();
                    $changes[] = $change;
                }
            }
        });

        return $changes;
    }

    /**
     * Whose items the model may be shown for what this message says; {@see write()}
     * decides anew where the entries go.
     */
    public function readerOf(Project $project, int $questionId, int $userId): int
    {
        return $this->privacy->ofMessage($project, $questionId, $userId)->readerId;
    }

    /**
     * @param array<string, array<string, bool>> $titles  the titles taken, by kind, read once per kind: true is on the board, false is turned down
     * @param string|null                        $learned the currency the project takes with this entry
     *
     * @return array{action: string, stage: int, item: string, kind: string}|null
     */
    private function add(ProjectBoardOp $op, ProjectBoardTurn $turn, ProjectPlace $place, ProjectItemRoom $room, array &$titles, ?string $learned): ?array
    {
        $fields = $this->input->read($op->fields, $op->kind, $turn->zone, true);
        $titles[$op->kind] ??= $this->taken($turn->projectId, $place->readerId, $op->kind);
        $key = self::plain((string) $fields['title']);
        $stage = ProjectBoardStage::of($op, $turn->message, null, false, $turn->replies);
        $written = ProjectBoardStage::WRITTEN === $stage;
        $taken = $titles[$op->kind][$key] ?? null;
        // Turned down while the model was asked: the newer word, it holds.
        $meanwhile = false === $taken && !isset($turn->turnedDown[$op->kind][$key]);
        $turnedDown = false === $taken || (null !== $op->again && $op->again <= $turn->turnedDownShown);
        // The same news told twice leaves one item (G23). What was turned down comes back only on the person's plain word.
        if (!$room->takes() || true === $taken || $meanwhile || ($turnedDown && !$written)) {
            return null;
        }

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
        $item->setVisibility($place->visibility);
        $this->changer->apply($item, $fields);
        $this->changer->checkTimes($item);
        $this->em->persist($item);
        $this->em->flush();
        $this->log($turn, $item, ProjectItemLog::ACTION_CREATED, ProjectCurrency::logged($learned, null), $stage);
        $room->fill();
        $titles[$op->kind][$key] = true;

        return ['action' => $written ? self::ADDED : self::PROPOSED, 'stage' => $stage, 'item' => $item->getUuid(), 'kind' => $op->kind];
    }

    /**
     * The items the entries change, and what hangs under them, as stored
     * now and held until the transaction ends: the list the model saw may
     * be seconds old.
     *
     * @param list<ProjectBoardOp> $ops
     * @param list<ProjectItem>    $listed
     *
     * @return array<int, ProjectItem> by id
     */
    private function lock(array $ops, array $listed, int $projectId): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (ProjectBoardOp $op): int => self::idOf($op, $listed), $ops))));
        $items = $this->items->lockInProject($projectId, $ids);
        $this->items->lockChildren($projectId, $ids);

        return $items;
    }

    /**
     * @param list<ProjectItem> $listed
     *
     * @return int the id behind the number the model gave, 0 when there is none
     */
    private static function idOf(ProjectBoardOp $op, array $listed): int
    {
        return ProjectBoardOp::ADD === $op->op ? 0 : (int) ($listed[($op->ref ?? 0) - 1] ?? null)?->getId();
    }

    /**
     * News about an item the model was shown. The item is the one behind
     * the number in that list; an id the model made up finds nothing.
     *
     * @return array{action: string, stage: int, item: string, kind: string}|null
     */
    private function change(ProjectBoardOp $op, ?ProjectItem $item, ProjectBoardTurn $turn, bool $asked, ?string $learned): ?array
    {
        if (null === $item || !\in_array($item->getState(), [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED], true)) {
            return null;
        }

        $proposal = ProjectItem::STATE_PROPOSED === $item->getState();
        $stage = ProjectBoardStage::of($op, $turn->message, $item, $turn->onlyProposal, $turn->replies);
        $result = ['stage' => $stage, 'item' => $item->getUuid(), 'kind' => $item->getKind()];
        if (ProjectBoardStage::WRITTEN !== $stage) {
            // Already a proposal: nothing new to offer. Otherwise the person decides.
            return $proposal || !$asked || !$this->suggest($op, $item, $turn, $stage) ? null : ['action' => self::SUGGESTED, ...$result];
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

        $this->log($turn, $item, ProjectItemLog::ACTION_UPDATED, ProjectCurrency::logged($learned, $before), $stage);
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

    /**
     * @return array<string, bool> the plain titles of one kind that are taken: true is on the board, false is turned down
     */
    private function taken(int $projectId, int $readerId, string $kind): array
    {
        $dropped = array_fill_keys(array_map(self::plain(...), $this->items->titlesOfKind($projectId, $readerId, $kind, [ProjectItem::STATE_DROPPED])), false);
        $onBoard = array_fill_keys(array_map(self::plain(...), $this->items->titlesOfKind($projectId, $readerId, $kind, self::ON_BOARD)), true);

        return [...$dropped, ...$onBoard];
    }

    /** A title as it is compared: case and spaces do not count. */
    public static function plain(string $title): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($title)));
    }
}
