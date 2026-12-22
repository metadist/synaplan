<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Prompt\PromptCatalog;
use App\Realtime\Notifier\ProjectItemNotifier;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectsAccess;
use Psr\Clock\ClockInterface;

/**
 * The board fills itself from the chat (`03` §13, `05` §3): after an answer
 * in a project chat, one call of the person's small model reads the
 * person's message and the answer, and what it finds is written under the
 * stage rule.
 *
 * Nothing here reaches the answer. The board off, a chat outside a
 * project, no model, no budget, a failed call or an answer that is no
 * JSON: the board stays as it is. An answer is read once; a retried job
 * writes nothing twice.
 */
final readonly class ProjectBoardExtractor
{
    public const TOPIC = 'tools:project_extract';

    public function __construct(
        private ProjectsAccess $access,
        private ProjectChatScope $scope,
        private ProjectBoardExchange $exchange,
        private ProjectItemRepository $items,
        private ProjectItemLogRepository $logs,
        private ProjectZone $zone,
        private ProjectBoardCall $call,
        private ProjectBoardWriter $writer,
        private ClockInterface $clock,
        private ProjectItemNotifier $notifier,
    ) {
    }

    /**
     * @return list<array{action: string, stage: int, item: string, kind: string}> what was written or suggested
     */
    public function afterAnswer(int $chatId, int $userId): array
    {
        if (!$this->access->allowsBoardOwner($userId)) {
            return [];
        }
        $exchange = $this->exchange->last($chatId, $userId);
        $project = null === $exchange ? null : $this->scope->projectOf($exchange['chat']);
        if (null === $exchange || !$project instanceof Project) {
            return [];
        }
        ['user' => $user, 'question' => $question, 'answer' => $answer] = $exchange;
        $projectId = (int) $project->getId();
        $answerId = (int) $answer->getId();
        if ($this->logs->hasForMessage($projectId, $answerId)) {
            return [];
        }

        $listed = $this->listed($projectId, $userId);
        // Read before the model is asked: a "no" pressed meanwhile is not in it and holds.
        $turnedDown = \array_slice(array_reverse($this->items->listVisible($projectId, $userId, null, ProjectItem::STATE_DROPPED, false)), 0, ProjectBoardPrompt::TURNED_DOWN);
        // A project and an account without a zone: the times are the ones on the person's screen.
        $zone = $this->zone->of($project, $question->getMeta(ProjectZone::TURN_META));
        $prompt = ProjectBoardPrompt::build($project->getName(), $this->clock->now(), $zone, $listed, $question->getText(), $answer->getText(), $turnedDown);
        $reply = $this->call->ask($user, self::instruction(), $prompt, [] !== $turnedDown);
        if (null === $reply) {
            return [];
        }

        $changes = $this->writer->write($project, $userId, $question->getText(), (int) $question->getId(), $answerId, ProjectBoardReply::parse($reply), $listed, $turnedDown, $zone);
        $this->notifier->wrote($project->getUuid(), $userId, $answerId, $changes);

        return $changes;
    }

    /**
     * The items the extraction may refer to: what is open or proposed and
     * the person may see, newest first.
     *
     * @return list<ProjectItem>
     */
    private function listed(int $projectId, int $userId): array
    {
        $items = [
            ...$this->items->listVisible($projectId, $userId, null, ProjectItem::STATE_OPEN, false),
            ...$this->items->listVisible($projectId, $userId, null, ProjectItem::STATE_PROPOSED, false),
        ];
        usort($items, static fn (ProjectItem $a, ProjectItem $b): int => $b->getId() <=> $a->getId());

        return \array_slice($items, 0, ProjectBoardPrompt::ITEMS);
    }

    public static function instruction(): string
    {
        foreach (PromptCatalog::all() as $entry) {
            if (self::TOPIC === $entry['topic']) {
                return $entry['prompt'];
            }
        }

        throw new \LogicException('The prompt catalog has no '.self::TOPIC.' entry.');
    }
}
