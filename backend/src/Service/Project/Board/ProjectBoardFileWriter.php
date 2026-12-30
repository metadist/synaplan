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
use App\Service\Project\ProjectCurrency;
use App\Service\Project\ProjectCurrencyCode;
use App\Service\Project\ProjectException;
use App\Service\Project\Sharing\ProjectPrivacy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Puts what a file says on the board as proposals, and only that (Gate
 * G15). A file comes from outside: whatever the model claims about an entry,
 * nothing is written as confirmed, and nothing on the board is changed or
 * closed. Each proposal names the file it came from.
 *
 * What the board has already, or the person turned down, is not proposed
 * again. The same title with another day, amount or currency is something
 * else: two offers may both have a "Total". A date the mail's own invitation has
 * brought is not proposed a second time under the words of the mail.
 */
final readonly class ProjectBoardFileWriter
{
    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemInput $input,
        private ProjectItemChanger $changer,
        private ProjectItemLimit $limit,
        private EntityManagerInterface $em,
        private ProjectCurrency $currency,
        private ProjectPrivacy $privacy,
    ) {
    }

    /**
     * @param list<ProjectBoardOp> $ops
     * @param int                  $turnedDownShown how many entries the list "Turned down" held that the model was given
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}>
     */
    public function propose(Project $project, int $userId, int $fileId, array $ops, int $turnedDownShown, \DateTimeZone $zone): array
    {
        $projectId = (int) $project->getId();
        $room = $this->limit->room($projectId);
        $changes = [];
        $this->em->wrapInTransaction(function () use ($project, $ops, $projectId, $userId, $fileId, $turnedDownShown, $zone, $room, &$changes): void {
            $project = $this->currency->hold($project);
            $place = $this->privacy->ofFile($project, $fileId, $userId);
            $known = [];
            $invited = $this->items->startsFromCalendarFilesOf($projectId, $fileId);
            foreach ($ops as $op) {
                if (!$room->takes()) {
                    return;
                }
                if (ProjectBoardOp::ADD !== $op->op || (null !== $op->again && $op->again <= $turnedDownShown)) {
                    continue;
                }
                $op = $this->currency->noted($project, $op);
                try {
                    $item = $this->item($op, $projectId, $userId, $fileId, $zone);
                } catch (ProjectException) {
                    continue;
                }
                $item->setVisibility($place->visibility);
                $kind = $item->getKind();
                $title = ProjectBoardWriter::plain($item->getTitle());
                $facts = ['amount' => $item->getAmount(), 'startAt' => $item->getStartAt(), 'endAt' => $item->getEndAt(), 'mark' => $item->getDetail()];
                $known[$kind] ??= $this->known($projectId, $place->readerId, $kind);
                // Before the project has a currency the cost is not marked, so the currency the file named is handed along.
                if (self::isKnown($facts, $known[$kind][$title] ?? [], $project->getCurrency(), $op->currency) || (ProjectItem::KIND_DATE === $kind && \in_array($item->getStartAt(), $invited))) {
                    continue;
                }
                $this->em->persist($item);
                $this->em->flush();
                $this->em->persist(new ProjectItemLog($projectId, (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, $userId, ProjectBoardStage::TO_CONFIRM));
                $learned = $place->isPrivate() ? null : $this->currency->learns($project, $op);
                if (null !== $learned) {
                    $project->setCurrency($learned);
                }
                $this->em->flush();
                $room->fill();
                $known[$kind][$title][] = $facts;
                $changes[] = ['action' => ProjectBoardWriter::PROPOSED, 'stage' => ProjectBoardStage::TO_CONFIRM, 'item' => $item->getUuid(), 'kind' => $kind];
            }
        });

        return $changes;
    }

    /**
     * Whether the project takes another item.
     *
     * @phpstan-impure
     */
    public function hasRoom(int $projectId): bool
    {
        return $this->limit->room($projectId)->takes();
    }

    private function item(ProjectBoardOp $op, int $projectId, int $userId, int $fileId, \DateTimeZone $zone): ProjectItem
    {
        $fields = $this->input->read($op->fields, $op->kind, $zone, true);
        $item = new ProjectItem(
            Uuid::v4()->toRfc4122(),
            $projectId,
            $op->kind,
            ProjectItem::STATE_PROPOSED,
            (string) $fields['title'],
            ProjectItem::SOURCE_FILE,
            $userId,
        );
        $item->setSourceId($fileId);
        $this->changer->apply($item, $fields);
        $this->changer->checkTimes($item);

        return $item;
    }

    /**
     * What the project's items of one kind say, in any state, by plain title.
     *
     * @return array<string, list<array{amount: string|null, startAt: \DateTimeImmutable|null, endAt: \DateTimeImmutable|null, mark: string|null}>>
     */
    private function known(int $projectId, int $readerId, string $kind): array
    {
        $known = [];
        foreach ($this->items->factsOfKind($projectId, $readerId, $kind) as $facts) {
            $title = ProjectBoardWriter::plain($facts['title']);
            unset($facts['title']);
            $known[$title][] = $facts;
        }

        return $known;
    }

    /**
     * Whether an item with the same title says the same: no other day or
     * amount, and the amount in the same currency. `mark` is the start of
     * the item's detail, where a cost in another currency than the
     * project's names it. A cost whose currency nobody named (no mark, and
     * the project has none of its own) says nothing about it and agrees
     * with any.
     *
     * @param array{amount: string|null, startAt: \DateTimeImmutable|null, endAt: \DateTimeImmutable|null, mark: string|null}       $new
     * @param list<array{amount: string|null, startAt: \DateTimeImmutable|null, endAt: \DateTimeImmutable|null, mark: string|null}> $sameTitle
     * @param string|null                                                                                                           $currency  the project's own currency, null while it has none
     * @param string|null                                                                                                           $named     the currency the file named for the new cost
     */
    private static function isKnown(array $new, array $sameTitle, ?string $currency, ?string $named): bool
    {
        $in = ProjectCurrencyCode::ofDetail($new['mark']) ?? $named ?? $currency;
        foreach ($sameTitle as $facts) {
            if (self::agree($facts['amount'], $new['amount'])
                && self::agree($facts['startAt'], $new['startAt'])
                && self::agree($facts['endAt'], $new['endAt'])
                && (null === $facts['amount'] || null === $new['amount'] || self::agree($in, ProjectCurrencyCode::ofDetail($facts['mark']) ?? $currency))
            ) {
                return true;
            }
        }

        return false;
    }

    private static function agree(string|\DateTimeImmutable|null $a, string|\DateTimeImmutable|null $b): bool
    {
        return null === $a || null === $b || $a == $b;
    }
}
