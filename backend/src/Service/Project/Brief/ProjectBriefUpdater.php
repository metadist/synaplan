<?php

declare(strict_types=1);

namespace App\Service\Project\Brief;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\User;
use App\Prompt\PromptCatalog;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\ProjectBriefRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectOverviewBlock;
use Psr\Clock\ClockInterface;

/**
 * Keeps a project's brief: after an answer in one of its chats the brief
 * is brought up to date, and when a chat of the project is deleted it is
 * written again from the chats that are left.
 *
 * Nothing here reaches the answer. No model, no budget, a failed call or
 * an answer that is not a brief: the brief stays as it is. Two updates
 * that start from the same version cannot both be written; the second
 * starts again from the brief the first one wrote.
 */
final readonly class ProjectBriefUpdater
{
    public const TOPIC = 'tools:project_brief';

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
        private ClockInterface $clock,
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
            $current = $this->briefs->current($projectId);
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
        if (null === $this->briefs->current($projectId)) {
            return;
        }
        $parts = [];
        /** @var list<Chat> $chats */
        $chats = $this->chats->findBy(['userId' => $userId, 'projectId' => $projectId], ['id' => 'DESC'], self::REBUILD_CHATS);
        foreach (array_reverse($chats) as $chat) {
            $exchange = $this->exchange($userId, (int) $chat->getId(), self::REBUILD_MESSAGES, self::REBUILD_CHARS);
            if (null !== $exchange) {
                $parts[] = $exchange;
            }
        }
        $text = [] === $parts ? null : $this->ask($user, $project, '', implode("\n\n--- next chat ---\n\n", $parts));
        $this->briefs->replaceAll($projectId, $text ?? '', $this->clock->now()->getTimestamp());
    }

    /** What a person and the assistant said in a chat, oldest first; null when the person said nothing. */
    private function exchange(int $userId, int $chatId, int $messages, int $chars): ?string
    {
        $lines = [];
        $personSpoke = false;
        /** @var Message $message */
        foreach ($this->messages->findChatHistory($userId, $chatId, $messages, $chars) as $message) {
            if ('' === trim($message->getText())) {
                continue;
            }
            $fromPerson = 'IN' === $message->getDirection();
            $personSpoke = $personSpoke || $fromPerson;
            $lines[] = ProjectBriefText::line($fromPerson, $message->getText());
        }

        return $personSpoke ? implode("\n", $lines) : null;
    }

    private function ask(User $user, Project $project, string $brief, string $exchange): ?string
    {
        $prompt = 'Project: "'.ProjectOverviewBlock::name($project->getName())."\"\n\n"
            ."Brief so far:\n".ProjectBriefText::OPEN."\n".('' === $brief ? '(none yet)' : ProjectBriefText::clean($brief))."\n".ProjectBriefText::CLOSE."\n\n"
            ."What was said:\n<exchange>\n".$exchange."\n</exchange>";
        $answer = $this->call->ask($user, self::instruction(), $prompt);

        return null === $answer ? null : ProjectBriefText::fromModel($answer);
    }

    private static function instruction(): string
    {
        foreach (PromptCatalog::all() as $entry) {
            if (self::TOPIC === $entry['topic']) {
                return strtr($entry['prompt'], ['[TARGET_WORDS]' => (string) ProjectBriefText::TARGET_WORDS, '[UNCHANGED]' => ProjectBriefText::UNCHANGED]);
            }
        }

        throw new \LogicException('The prompt catalog has no '.self::TOPIC.' entry.');
    }
}
