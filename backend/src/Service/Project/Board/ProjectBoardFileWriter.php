<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsConfig;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Puts what a file says on the board as proposals, and only that (Gate
 * G15). A file comes from outside: whatever the model claims about an entry,
 * nothing is written as confirmed, and nothing on the board is changed or
 * closed. Each proposal names the file it came from.
 *
 * What the board has already, or the person turned down, is not proposed
 * again. The same title with another day or amount is something else: two
 * offers may both have a "Total".
 */
final readonly class ProjectBoardFileWriter
{
    public function __construct(
        private ProjectItemRepository $items,
        private ProjectItemInput $input,
        private ProjectItemChanger $changer,
        private ProjectsConfig $config,
        private EntityManagerInterface $em,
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
        $room = $this->room($projectId);
        $changes = [];
        $this->em->wrapInTransaction(function () use ($ops, $projectId, $userId, $fileId, $turnedDownShown, $zone, $room, &$changes): void {
            foreach ($ops as $op) {
                if (\count($changes) >= $room) {
                    return;
                }
                if (ProjectBoardOp::ADD !== $op->op || (null !== $op->again && $op->again <= $turnedDownShown)) {
                    continue;
                }
                try {
                    $item = $this->item($op, $projectId, $userId, $fileId, $zone);
                } catch (ProjectException) {
                    continue;
                }
                if ($this->isKnown($item)) {
                    continue;
                }
                $this->em->persist($item);
                $this->em->flush();
                $this->em->persist(new ProjectItemLog($projectId, (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, $userId, ProjectBoardStage::TO_CONFIRM));
                $this->em->flush();
                $changes[] = ['action' => ProjectBoardWriter::PROPOSED, 'stage' => ProjectBoardStage::TO_CONFIRM, 'item' => $item->getUuid(), 'kind' => $item->getKind()];
            }
        });

        return $changes;
    }

    /**
     * How many more items the project may hold.
     *
     * @phpstan-impure
     */
    public function room(int $projectId): int
    {
        return $this->config->maxItems() - $this->items->countInProject($projectId);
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

    /** Whether an item of the project, in any state, says the same: its title, and no other day or amount. */
    private function isKnown(ProjectItem $new): bool
    {
        $title = ProjectBoardWriter::plain($new->getTitle());
        foreach ($this->items->findBy(['projectId' => $new->getProjectId(), 'kind' => $new->getKind()]) as $item) {
            if (ProjectBoardWriter::plain($item->getTitle()) === $title
                && self::agree($item->getAmount(), $new->getAmount())
                && self::agree($item->getStartAt(), $new->getStartAt())
                && self::agree($item->getEndAt(), $new->getEndAt())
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
