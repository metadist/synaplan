<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the board suggested from the message a plan is written from.
 *
 * While the run asked the person back, the board read their message and
 * may have suggested something from it. A step of the plan that says the
 * same thing takes the suggestion's place: it goes, as if never made, so
 * the person is not asked about what the plan just wrote. A suggestion
 * the plan does not cover stays and waits for its yes, and so does one
 * the person answered or changed.
 */
final readonly class ProjectPlanSuggestions
{
    /** The share of the shorter title's words the other title has to hold. */
    private const SHARED = 0.6;
    private const WORD_LENGTH = 3;
    private const SAME_DAY = 86400;
    private const SAME_AMOUNT = 0.005;

    public function __construct(
        private ProjectItemLogRepository $logs,
        private ProjectItemRepository $items,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<ProjectItemLog> what was suggested under this answer; read it before the transaction that calls {@see self::waiting()}
     */
    public function made(int $projectId, int $answerId): array
    {
        return $this->logs->addedUnder($projectId, $answerId, ProjectBoardStage::PROPOSED);
    }

    /**
     * Locks the suggestions, so only the lock on the project comes before it in its transaction.
     *
     * @param list<ProjectItemLog> $made
     *
     * @return array<int, ProjectItem> the suggestions that still wait for a yes
     */
    public function waiting(int $projectId, array $made): array
    {
        $items = $this->items->lockInProject($projectId, array_map(static fn (ProjectItemLog $row): int => $row->getItemId(), $made));
        $waiting = [];
        foreach ($made as $row) {
            $item = $items[$row->getItemId()] ?? null;
            if (null !== $item && ProjectItem::STATE_PROPOSED === $item->getState() && $this->logs->latestOfItem($row->getItemId())?->getId() === $row->getId()) {
                $waiting[] = $item;
            }
        }

        return $waiting;
    }

    /**
     * @param array<int, ProjectItem> $waiting
     *
     * @return array<int, ProjectItem> the suggestions this step says again, under their keys
     */
    public function covered(array $waiting, ProjectItem $step): array
    {
        return array_filter($waiting, static fn (ProjectItem $suggestion): bool => self::same($suggestion, $step));
    }

    public function withdraw(ProjectItem $suggestion): void
    {
        foreach ($this->logs->forItem((int) $suggestion->getId()) as $row) {
            $this->em->remove($row);
        }
        $this->em->remove($suggestion);
        $this->em->flush();
    }

    /**
     * The same thing in other words: the same kind, and the same amount
     * for a cost, or titles that share most of their words. Two dates
     * on the same day need one word in common.
     */
    private static function same(ProjectItem $suggestion, ProjectItem $step): bool
    {
        if ($suggestion->getKind() !== $step->getKind()) {
            return false;
        }
        if (ProjectItem::KIND_COST === $step->getKind() && null !== $suggestion->getAmount() && null !== $step->getAmount()) {
            return abs((float) $suggestion->getAmount() - (float) $step->getAmount()) < self::SAME_AMOUNT;
        }
        $a = self::words($suggestion->getTitle());
        $b = self::words($step->getTitle());
        $shorter = min(\count($a), \count($b));
        if (0 === $shorter) {
            return false;
        }
        $shared = \count(array_intersect($a, $b));
        $sameDay = null !== $suggestion->getStartAt() && null !== $step->getStartAt()
            && abs($suggestion->getStartAt()->getTimestamp() - $step->getStartAt()->getTimestamp()) < self::SAME_DAY;

        return $shared >= ($sameDay ? 1 : max(1, (int) ceil($shorter * self::SHARED)));
    }

    /**
     * @return list<string>
     */
    private static function words(string $title): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($title), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => mb_strlen($word) >= self::WORD_LENGTH)));
    }
}
