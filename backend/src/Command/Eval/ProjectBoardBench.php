<?php

declare(strict_types=1);

namespace App\Command\Eval;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Board\ProjectBoardCall;
use App\Service\Project\Board\ProjectBoardExtractor;
use App\Service\Project\Board\ProjectBoardPrompt;
use App\Service\Project\Board\ProjectBoardReply;
use App\Service\Project\Board\ProjectBoardUndo;
use App\Service\Project\Board\ProjectBoardWriter;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\Item\ProjectItemSnapshot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * One turn of the board corpus through the real extraction: the model is
 * asked with the prompt a project chat builds, and its answer goes through
 * the real writer and the real undo ({@see ProjectBoardWriter},
 * {@see ProjectBoardUndo}) on a board made for this turn.
 *
 * That board lives inside a transaction that is rolled back: the eval
 * leaves no project, item or log row behind. The model call runs before
 * the transaction, so what it cost stays on the account's usage.
 *
 * @phpstan-import-type Found from ProjectBoardScore
 */
final readonly class ProjectBoardBench
{
    /** The message ids the changes of the turn are logged under; nothing else in the transaction uses them. */
    private const QUESTION = 1;
    private const ANSWER = 2;

    public function __construct(
        private ProjectBoardCall $call,
        private ProjectBoardWriter $writer,
        private ProjectBoardUndo $undo,
        private ProjectItemRepository $items,
        private ProjectItemInput $input,
        private ProjectItemChanger $changer,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param array<string, mixed> $turn
     *
     * @return array{reply: string|null, cost: float|null}
     */
    public function ask(User $user, string $projectName, array $turn, \DateTimeImmutable $now, \DateTimeZone $zone, ?int $modelId): array
    {
        $userId = (int) $user->getId();
        $listed = array_map(fn (array $entry): ProjectItem => $this->item(0, $userId, $entry, $zone), array_values($turn['board']));
        $prompt = ProjectBoardPrompt::build($projectName, $now, $zone, $listed, (string) $turn['message'], (string) $turn['answer']);
        $answer = $this->call->priced($user, ProjectBoardExtractor::instruction(), $prompt, $modelId);

        return ['reply' => $answer['content'] ?? null, 'cost' => $answer['cost'] ?? null];
    }

    /**
     * What the writer does with a model's answer to this turn, and whether
     * "Undo" then puts the board back exactly.
     *
     * @param array<string, mixed> $turn
     *
     * @return array{found: list<Found>, undone: bool|null} `undone` is null when nothing was changed
     */
    public function apply(int $userId, string $projectName, array $turn, \DateTimeZone $zone, ?string $reply): array
    {
        if (null === $reply) {
            return ['found' => [], 'undone' => null];
        }
        $this->em->beginTransaction();
        try {
            $uuid = Uuid::v4()->toRfc4122();
            $project = new Project($userId, $projectName, $uuid, 'project:'.$uuid);
            $project->setTimezone($zone->getName());
            $this->em->persist($project);
            $this->em->flush();
            $listed = [];
            foreach (array_values($turn['board']) as $entry) {
                $listed[] = $item = $this->item((int) $project->getId(), $userId, $entry, $zone);
                $this->em->persist($item);
            }
            $this->em->flush();
            $before = array_map(ProjectItemSnapshot::of(...), $listed);

            $changes = $this->writer->write($project, $userId, (string) $turn['message'], self::QUESTION, self::ANSWER, ProjectBoardReply::parse($reply), $listed);
            $found = [];
            foreach ($changes as $change) {
                $one = $this->found($change, $listed, $zone);
                if (null !== $one) {
                    $found[] = $one;
                }
            }

            return ['found' => $found, 'undone' => [] === $changes ? null : $this->undone($project, $userId, $listed, $before)];
        } finally {
            $this->em->rollback();
            $this->em->clear();
        }
    }

    /**
     * An item of the corpus board, as the board would hold it.
     *
     * @param array<string, mixed> $entry
     */
    private function item(int $projectId, int $userId, array $entry, \DateTimeZone $zone): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), $projectId, (string) $entry['kind'], (string) $entry['state'], (string) $entry['title'], ProjectItem::SOURCE_MANUAL, $userId);
        $times = array_filter(['dueAt' => $entry['due'] ?? null, 'startAt' => $entry['start'] ?? null], static fn (mixed $value): bool => null !== $value);
        if ([] !== $times) {
            $this->changer->apply($item, $this->input->read($times, $item->getKind(), $zone, false));
        }

        return $item;
    }

    /**
     * A change as the score reads it: the item as it stands after the
     * change, or for a change that only waits, as it would stand after a yes.
     *
     * @param array{action: string, stage: int, item: string, kind: string} $change
     * @param list<ProjectItem>                                             $listed
     *
     * @return Found|null
     */
    private function found(array $change, array $listed, \DateTimeZone $zone): ?array
    {
        $item = $this->items->findOneBy(['uuid' => $change['item']]);
        if (!$item instanceof ProjectItem) {
            return null;
        }
        $ref = null;
        foreach ($listed as $index => $one) {
            if ($one->getUuid() === $item->getUuid()) {
                $ref = $index + 1;
            }
        }
        $fields = $item->getProposedChange()['fields'] ?? null;
        if (ProjectBoardWriter::SUGGESTED === $change['action'] && \is_array($fields)) {
            $item = clone $item;
            $this->changer->apply($item, $this->input->read($fields, $item->getKind(), $zone, false));
        }
        $at = ProjectItem::KIND_DATE === $item->getKind() ? $item->getStartAt() : $item->getEndAt();
        $local = $item->isAllDay() ? $at : $at?->setTimezone($zone);

        return [
            'action' => $change['action'],
            'stage' => $change['stage'],
            'kind' => $item->getKind(),
            'title' => $item->getTitle(),
            'ref' => $ref,
            'day' => $local?->format('Y-m-d'),
            'time' => $item->isAllDay() ? null : $local?->format('H:i'),
            'amount' => null === $item->getAmount() ? null : (float) $item->getAmount(),
            'repeat' => $item->getRrule(),
            'waiting' => null !== $item->getWaitingSince(),
        ];
    }

    /**
     * G17: after "Undo" every item the board had is as it was, and nothing
     * the answer added is left open or proposed.
     *
     * @param list<ProjectItem>          $listed
     * @param list<array<string, mixed>> $before
     */
    private function undone(Project $project, int $userId, array $listed, array $before): bool
    {
        $this->undo->ofAnswer($project, $userId, self::ANSWER);
        foreach ($listed as $index => $item) {
            $this->em->refresh($item);
            if (ProjectItemSnapshot::of($item) != $before[$index]) {
                return false;
            }
        }
        $projectId = (int) $project->getId();
        $live = \count($this->items->listVisible($projectId, $userId, null, ProjectItem::STATE_OPEN, false))
            + \count($this->items->listVisible($projectId, $userId, null, ProjectItem::STATE_PROPOSED, false));

        return $live === \count($listed);
    }
}
