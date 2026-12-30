<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Message;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Prompt\PromptCatalog;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\Sharing\ProjectLive;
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

    /** Stands between the person's message and what they answered on the assistant's question cards. */
    private const ANSWERED = "\n\nThe assistant asked back and the person answered:\n";

    /** Stands where the answer would: the model learns that nothing was answered yet. */
    private const ASKED_BACK = "(No answer yet. The assistant asked the person back and waits for their reply.)\n";

    /** Stands where the answer would, for what the person said to the others in the chat. */
    private const TOLD_THE_OTHERS = '(No answer. The person wrote this to the other people in the chat, not to the assistant.)';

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
        private ProjectLive $live,
    ) {
    }

    /**
     * An answer is read once. The one exception is an answer the person was
     * asked back for: what they said was read when the question came (see
     * {@see whileAsking()}) and is logged under this answer, and what they
     * answered is new. One run delivers once, so that reading is queued once.
     *
     * @param string $answered what the person answered when the assistant asked them back, or ''. It is their own word, like their message.
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}> what was written or suggested
     */
    public function afterAnswer(int $chatId, int $userId, string $answered = ''): array
    {
        if (!$this->access->allowsBoardOwner($userId)) {
            return [];
        }
        $exchange = $this->exchange->last($chatId, $userId);
        $project = null === $exchange ? null : $this->scope->projectOf($exchange['chat']);
        if (null === $exchange || !$project instanceof Project) {
            return [];
        }
        ['user' => $user, 'question' => $question, 'answer' => $answer, 'before' => $before] = $exchange;
        $asked = '' !== trim($answered);
        if (!$asked && $this->logs->hasForMessage((int) $project->getId(), (int) $answer->getId())) {
            return [];
        }
        // The run wrote a plan from this exchange, the replies on its card included: a second reading would propose the same things in other words.
        if ($this->logs->hasPlanForMessage((int) $project->getId(), (int) $answer->getId())) {
            return [];
        }
        // A message that answers a card is read with what it answers, or "at 3" names nothing.
        $said = null === $before ? $question->getText() : $before->getText().self::ANSWERED.$question->getText();
        $replies = null === $before ? [] : [$question->getText()];
        if ($asked) {
            $said .= (null === $before ? self::ANSWERED : "\n").$answered;
            $replies = [...$replies, ...ChatRunQuestions::repliesIn($answered)];
        }
        // The questions on the cards are the assistant's words: the model reads them, the proof does not.
        $own = implode("\n", [...(null === $before ? [$question->getText()] : [$before->getText()]), ...$replies]);

        return $this->read($project, $user, $question, $said, (int) $answer->getId(), $answer->getText(), $own, [...$replies, ...ChatRunQuestions::namedRepliesIn($answered)]);
    }

    /**
     * The assistant asked the person something back, so the answer is not
     * stored until they reply, which may be days later. What they said is
     * read now, against the question asked, and logged under the row the
     * answer will stand in: its line in the chat names what was written, and
     * Undo takes it back. Read once per message, and once more for each
     * card the person has answered when the assistant asks again: what they
     * replied is theirs to keep whether or not they answer the next card.
     *
     * @param string $answered what the person answered on the cards before this one, or ''
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}> what was written or suggested
     */
    public function whileAsking(int $chatId, int $userId, string $runId, string $asked, string $answered = ''): array
    {
        if (!$this->access->allowsBoardOwner($userId)) {
            return [];
        }
        $exchange = $this->exchange->asking($chatId, $userId, $runId);
        $project = null === $exchange ? null : $this->scope->projectOf($exchange['chat']);
        if (null === $exchange || !$project instanceof Project) {
            return [];
        }
        $question = $exchange['question'];
        $logId = (int) ($exchange['reply'] ?? $question)->getId();
        $replies = ChatRunQuestions::repliesIn($answered);
        if ([] === $replies && $this->logs->hasForMessage((int) $project->getId(), $logId)) {
            return [];
        }
        $said = $question->getText().([] === $replies ? '' : self::ANSWERED.$answered);

        return $this->read($project, $exchange['user'], $question, $said, $logId, self::ASKED_BACK.$asked, implode("\n", [$question->getText(), ...$replies]), [...$replies, ...ChatRunQuestions::namedRepliesIn($answered)]);
    }

    /**
     * The person said something to the others in the chat, so no answer will
     * come. It is read by itself and logged under the message: its line in
     * the chat names what was written, and Undo takes it back. Read once, and
     * again when the person words it differently.
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}> what was written or suggested
     */
    public function afterTalk(int $chatId, int $userId, int $messageId, bool $reworded = false): array
    {
        if (!$this->access->allowsBoardOwner($userId)) {
            return [];
        }
        $talk = $this->exchange->said($chatId, $userId, $messageId);
        $project = null === $talk ? null : $this->scope->projectOf($talk['chat']);
        if (null === $talk || !$project instanceof Project || (!$reworded && $this->logs->hasForMessage((int) $project->getId(), $messageId))) {
            return [];
        }
        $said = $talk['said'];

        return $this->read($project, $talk['user'], $said, $said->getText(), $messageId, self::TOLD_THE_OTHERS, $said->getText());
    }

    /**
     * @param string       $said    what the model reads: the person's message, and the questions asked back with their replies
     * @param int          $logId   the message the changes are logged under
     * @param string       $own     the person's own words of it, which a statement is checked against
     * @param list<string> $replies what the person replied when asked back, each also with the id of its question in front
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}>
     */
    private function read(Project $project, User $user, Message $question, string $said, int $logId, string $answer, string $own, array $replies = []): array
    {
        $projectId = (int) $project->getId();
        $userId = (int) $user->getId();

        // What is written for everybody is written without a look at what is private to one of them.
        $readerId = $this->writer->readerOf($project, (int) $question->getId(), $userId);
        // What the extraction may refer to: the newest of what is open or proposed and may be seen.
        $listed = $this->items->latestVisible($projectId, $readerId, [ProjectItem::STATE_OPEN, ProjectItem::STATE_PROPOSED], ProjectBoardPrompt::ITEMS);
        // Read before the model is asked: a "no" pressed meanwhile is not in it and holds.
        $turnedDown = $this->items->latestVisible($projectId, $readerId, [ProjectItem::STATE_DROPPED], ProjectBoardPrompt::TURNED_DOWN);
        // A project without a zone of its own: the times are the ones on the person's screen.
        $zone = $this->zone->of($project, $question->getMeta(ProjectZone::TURN_META));
        $prompt = ProjectBoardPrompt::build($project->getName(), $this->clock->now(), $zone, $listed, $said, $answer, $turnedDown, [] !== $replies);
        $reply = $this->call->ask($user, self::instruction(), $prompt, [] !== $turnedDown);
        if (null === $reply) {
            return [];
        }

        $changes = $this->writer->write($project, $userId, $own, (int) $question->getId(), $logId, ProjectBoardReply::parse($reply), $listed, $turnedDown, $zone, $replies);
        $this->live->wrote($project, $userId, $logId, $changes);

        return $changes;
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
