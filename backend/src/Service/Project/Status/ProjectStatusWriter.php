<?php

declare(strict_types=1);

namespace App\Service\Project\Status;

use App\AI\StructuredOutput\Schema\ProjectStatusSchema;
use App\Entity\Project;
use App\Entity\User;
use App\Realtime\Notifier\ProjectStatusNotifier;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\Project\Board\ProjectBoardCall;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectsAccess;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Writes the status on top of a project's Overview: two or three
 * sentences from one call of the model of a project's side calls, paid by
 * the person who made the last change.
 *
 * Only the message of the project's newest change is acted on, so ten
 * changes in a row make one call. It reads the open tasks and dates and
 * the newest decisions that everyone in the project sees, never an item
 * only its author sees. A project with nothing to say gets no status and
 * no call. No model, no room in the budget, a failed call or a text that
 * cannot be read: the status stays as it is.
 *
 * It is written in the language of the page that asked for it. After a
 * change no page asks, so it keeps the language it has; the first one is
 * in the account's language.
 */
final readonly class ProjectStatusWriter
{
    /** As many open items as an answer in the chat is told of. */
    private const MAX_OPEN = 40;

    private const DECISIONS = 3;

    public function __construct(
        private ProjectRepository $projects,
        private ProjectItemRepository $items,
        private ProjectItemLogRepository $logs,
        private UserRepository $users,
        private ProjectsAccess $access,
        private ProjectZone $zone,
        private ProjectBoardCall $call,
        private ProjectStatusNotifier $notifier,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    public function afterChange(int $projectId, int $userId, int $logId): void
    {
        $project = $this->projects->findById($projectId);
        $user = $this->users->find($userId);
        if (null === $project || !$user instanceof User || !$this->access->allowsBoardOwner($project->getUserId())) {
            return;
        }
        // A later change has its own message, and that one writes.
        if ($this->logs->latestIdOf($projectId, ProjectStatusTrigger::ACTIONS) !== $logId) {
            return;
        }
        $this->write($project, $user);
    }

    /**
     * Someone opened the project and its status is of an earlier day: the
     * same text would say "is due tomorrow" of a day that has come. Two
     * people who open it at the same moment pay for one call. A status in
     * another language than the page is written anew however young it is.
     */
    public function whenOpened(int $projectId, int $userId, ?string $language = null): void
    {
        $project = $this->projects->findById($projectId);
        $user = $this->users->find($userId);
        if (null === $project || !$user instanceof User || !$this->access->allowsBoardOwner($project->getUserId())) {
            return;
        }
        $at = $project->getStatusAt();
        $foreign = ProjectStatusText::isForeignTo($project->getStatusText(), $language);
        if (!$foreign && null !== $at && $at->getTimestamp() > $this->clock->now()->getTimestamp() - ProjectStatusRefresh::FRESH_SECONDS) {
            return;
        }
        $this->write($project, $user, $language);
    }

    private function write(Project $project, User $user, ?string $language = null): void
    {
        $language ??= ProjectStatusText::languageOf($project->getStatusText()) ?? $user->getLocale();
        $projectId = (int) $project->getId();
        $open = $this->items->openForStatus($projectId, self::MAX_OPEN);
        $decisions = $this->items->latestDecisions($projectId, self::DECISIONS);
        if ([] === $open) {
            // Nothing is open: there is no next step to write about.
            $this->store($project, null);

            return;
        }

        $zone = $this->zone->of($project);
        $input = ProjectStatusPrompt::of($project->getName(), $open, $decisions, $zone, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $answer = $this->call->askFor($user, ProjectStatusPrompt::instruction($language), $input['prompt'], ProjectStatusSchema::build());
        $text = null === $answer ? null : $this->read($answer, $input['uuids'], $zone);
        if (null !== $text) {
            $this->store($project, ProjectStatusText::inLanguage($text, $language));
        }
    }

    /**
     * @param array<int, string> $uuids
     */
    private function read(string $answer, array $uuids, \DateTimeZone $zone): ?string
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        $json = false === $start || false === $end ? null : json_decode(substr($answer, $start, $end - $start + 1), true);
        $written = \is_array($json) ? ($json['status'] ?? null) : null;

        return \is_string($written) ? ProjectStatusText::stored($written, $uuids, $zone) : null;
    }

    private function store(Project $project, ?string $text): void
    {
        if (null === $text && null === $project->getStatusText()) {
            return;
        }
        $project->writeStatus($text, \DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->em->flush();
        $this->notifier->wrote($project->getUuid(), $project->getUserId());
    }
}
