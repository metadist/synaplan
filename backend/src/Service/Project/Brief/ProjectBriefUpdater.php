<?php

declare(strict_types=1);

namespace App\Service\Project\Brief;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Model\ProjectFileViewer;
use App\Prompt\PromptCatalog;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectOverviewBlock;
use App\Service\Project\Sharing\ProjectPrivacy;
use Psr\Clock\ClockInterface;

/**
 * Keeps a project's brief: after an answer in one of its chats the brief
 * is brought up to date, when a chat of the project is deleted it is
 * written again from the chats that are left, and when a note is deleted
 * or corrected the brief drops what the note said. The chats still hold
 * such a sentence, so every writing is told what no longer holds.
 *
 * Nothing here reaches the answer. No model, no budget, a failed call or
 * an answer that is not a brief: the brief stays as it is. Two updates
 * that start from the same version cannot both be written; the second
 * starts again from the brief the first one wrote.
 */
final readonly class ProjectBriefUpdater
{
    public const TOPIC = 'tools:project_brief';
    public const STALE_TOPIC = 'tools:project_brief_stale';

    private const ATTEMPTS = 2;
    private const MESSAGES = 12;
    private const MESSAGE_CHARS = 12000;
    private const REBUILD_CHATS = 10;
    private const REBUILD_MESSAGES = 20;
    private const REBUILD_CHARS = 6000;

    public function __construct(
        private ProjectChatScope $scope,
        private ProjectRepository $projects,
        private ChatRepository $chats,
        private MessageRepository $messages,
        private UserRepository $users,
        private ProjectBriefRepository $briefs,
        private ProjectBriefCall $call,
        private ProjectStaleNotes $stale,
        private ClockInterface $clock,
        private ProjectPrivacy $privacy,
    ) {
    }

    public function afterAnswer(int $chatId, int $userId): void
    {
        $chat = $this->chats->find($chatId);
        $user = $this->users->find($userId);
        if (!$chat instanceof Chat || !$user instanceof User || $chat->getUserId() !== $userId) {
            return;
        }
        $project = $this->scope->projectOf($chat);
        if (!$project instanceof Project) {
            return;
        }
        $exchange = $this->exchange($userId, $chatId, self::MESSAGES, self::MESSAGE_CHARS);
        if (null === $exchange) {
            return;
        }
        $projectId = (int) $project->getId();

        for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt) {
            // The version first: a first invitation that comes after it takes the next one, and this text is not written.
            $current = $this->briefs->current($projectId);
            if ($this->privacy->ofChat($project, $chatId, $userId)->isPrivate()) {
                // Everybody in the project reads the brief; what this chat says is for its person alone.
                return;
            }
            $text = $this->ask($user, $project, $current['text'] ?? '', $exchange);
            if (null === $text || $text === ($current['text'] ?? '')) {
                return;
            }
            if ($this->briefs->writeNext($projectId, $current['version'] ?? 0, $text, $chatId, $this->clock->now()->getTimestamp())) {
                return;
            }
        }
    }

    /**
     * Writes the brief again from the chats the project still has, and
     * drops every earlier version: what a deleted chat said is in none of
     * them afterwards. Without a model answer the project has no brief
     * until its next answer.
     */
    public function rebuild(int $projectId, int $userId): void
    {
        $project = $this->projects->findById($projectId);
        $user = $this->users->find($userId);
        if (!$project instanceof Project || !$user instanceof User || $project->getUserId() !== $userId) {
            return;
        }
        for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt) {
            $current = $this->briefs->current($projectId);
            if (null === $current) {
                return;
            }
            $parts = $this->saidInChats($project, $userId);
            $text = [] === $parts ? null : $this->ask($user, $project, '', implode("\n\n--- next chat ---\n\n", $parts));
            if ($this->briefs->replaceFrom($projectId, $current['version'], $text ?? '', $this->clock->now()->getTimestamp())) {
                return;
            }
        }
        // Somebody wrote each time: what those versions started from may hold what has to go.
        $this->briefs->replaceAll($projectId, '', $this->clock->now()->getTimestamp());
    }

    /**
     * What was said in the latest chats the brief may be written from, the oldest chat first.
     *
     * @return list<string>
     */
    private function saidInChats(Project $project, int $userId): array
    {
        $parts = [];
        foreach (array_reverse($this->chats->latestIdsInProject($userId, (int) $project->getId(), $this->privacy->isShared($project), self::REBUILD_CHATS)) as $chatId) {
            $exchange = $this->exchange($userId, $chatId, self::REBUILD_MESSAGES, self::REBUILD_CHARS);
            if (null !== $exchange) {
                $parts[] = $exchange;
            }
        }

        return $parts;
    }

    /**
     * Takes what deleted and corrected notes said out of the brief, and
     * drops the earlier versions that still hold it. Only the message of
     * the newest such change acts; it covers the ones before it. A note
     * that was put back meanwhile asks for nothing.
     */
    public function forgetNotes(int $projectId, int $userId, int $logId): void
    {
        $project = $this->projects->findById($projectId);
        $user = $this->users->find($userId);
        if (!$project instanceof Project || !$user instanceof User || $project->getUserId() !== $userId) {
            return;
        }
        $stale = $this->stale->of($projectId, $this->readerOf($project, $userId));
        if ([] === $stale['lines'] || $stale['latest'] !== $logId) {
            return;
        }
        for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt) {
            $current = $this->briefs->current($projectId);
            if (null === $current || '' === $current['text']) {
                return;
            }
            $text = $this->ask($user, $project, $current['text'], '(nothing new was said)');
            if (null === $text || $text === $current['text']) {
                return;
            }
            if ($this->briefs->replaceFrom($projectId, $current['version'], $text, $this->clock->now()->getTimestamp())) {
                return;
            }
        }
    }

    /** What a person and the assistant said in a chat, oldest first; null when the person said nothing. */
    private function exchange(int $userId, int $chatId, int $messages, int $chars): ?string
    {
        $lines = [];
        $personSpoke = false;
        /** @var Message $message */
        foreach ($this->messages->findChatHistory($userId, $chatId, $messages, $chars) as $message) {
            // What somebody else asked in this chat, and the answer to it, is not the owner's.
            if ('' === trim($message->getText()) || Message::personOf($message) !== $userId) {
                continue;
            }
            $fromPerson = 'IN' === $message->getDirection();
            $personSpoke = $personSpoke || $fromPerson;
            $lines[] = ProjectBriefText::line($fromPerson, $message->getText());
        }

        return $personSpoke ? implode("\n", $lines) : null;
    }

    /** Whose notes may stand behind the brief: in a shared project only what everybody sees. */
    private function readerOf(Project $project, int $userId): int
    {
        return $this->privacy->isShared($project) ? ProjectFileViewer::EVERYBODY : $userId;
    }

    private function ask(User $user, Project $project, string $brief, string $exchange): ?string
    {
        $stale = $this->stale->of((int) $project->getId(), $this->readerOf($project, (int) $user->getId()))['lines'];
        $prompt = 'Project: "'.ProjectOverviewBlock::name($project->getName())."\"\n\n"
            ."Brief so far:\n".ProjectBriefText::OPEN."\n".('' === $brief ? '(none yet)' : ProjectBriefText::clean($brief))."\n".ProjectBriefText::CLOSE."\n\n"
            ."What was said:\n<exchange>\n".$exchange."\n</exchange>"
            .([] === $stale ? '' : "\n\nNo longer holds:\n<removed_notes>\n".implode("\n", $stale)."\n</removed_notes>");
        $answer = $this->call->ask($user, self::instruction(self::TOPIC).([] === $stale ? '' : "\n\n".self::instruction(self::STALE_TOPIC)), $prompt);

        return null === $answer ? null : ProjectBriefText::fromModel($answer);
    }

    private static function instruction(string $topic): string
    {
        foreach (PromptCatalog::all() as $entry) {
            if ($topic === $entry['topic']) {
                return strtr($entry['prompt'], ['[TARGET_WORDS]' => (string) ProjectBriefText::TARGET_WORDS, '[UNCHANGED]' => ProjectBriefText::UNCHANGED]);
            }
        }

        throw new \LogicException('The prompt catalog has no '.$topic.' entry.');
    }
}
