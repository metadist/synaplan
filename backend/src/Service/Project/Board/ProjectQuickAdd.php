<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\AI\StructuredOutput\Schema\ProjectQuickAddSchema;
use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectException;
use Psr\Clock\ClockInterface;

/**
 * "Add a task …" and "Add a date …" (`00` §0 #100): the person's model
 * reads one typed line, so "call Anna on Friday" gets its day, and several
 * things in one line become several items. They are written by hand like any
 * other (`open`, source `manual`), all of them or none.
 *
 * What was typed is never lost. A task that could not be read (no model, no
 * budget, an answer that does not fit the line) is added as typed. A date
 * needs a day, so there nothing is written and the person is told why.
 */
final readonly class ProjectQuickAdd
{
    public const TEXT_MAX = 500;

    private const KINDS = [ProjectItem::KIND_TASK, ProjectItem::KIND_DATE];

    public function __construct(
        private ProjectItemService $items,
        private ProjectBoardCall $call,
        private ProjectZone $zone,
        private ClockInterface $clock,
    ) {
    }

    public function add(Project $project, User $user, mixed $kind, mixed $text, mixed $timezone = null): ProjectQuickAddResult
    {
        if (!\is_string($kind) || !\in_array($kind, self::KINDS, true)) {
            throw ProjectException::invalid('kind must be one of: '.implode(', ', self::KINDS));
        }
        $line = $this->line($text);
        $zone = $this->zoneOf($project, $timezone);
        // Before the model is asked: a full project costs nothing.
        if (!$this->items->hasRoom($project, 1)) {
            return ProjectQuickAddResult::projectFull();
        }

        $userId = (int) $user->getId();
        $read = $this->read($user, $kind, $line, $zone);
        if (ProjectItem::KIND_DATE === $kind) {
            if (null === $read) {
                return ProjectQuickAddResult::notRead();
            }
            // One thing without a day keeps the whole line back: it stays in the field, complete.
            if ([] === $read || [] !== array_filter($read, static fn (array $body): bool => !isset($body['startAt']))) {
                return ProjectQuickAddResult::dayMissing();
            }
        }

        if (null !== $read && [] !== $read) {
            if (!$this->items->hasRoom($project, \count($read))) {
                return ProjectQuickAddResult::projectFull();
            }
            try {
                return ProjectQuickAddResult::added($this->items->createAll($project, $userId, $read, $zone));
            } catch (ProjectException) {
                // A field of the model's answer breaks a rule (a day that does not exist, an end before the start).
            }
        }

        return ProjectItem::KIND_DATE === $kind
            ? ProjectQuickAddResult::notRead()
            : ProjectQuickAddResult::added($this->items->createAll($project, $userId, [self::asTyped($line)]), true);
    }

    /**
     * The project's own zone; without one the zone of the screen the line
     * was typed on, because its list shows the time in that zone.
     */
    private function zoneOf(Project $project, mixed $timezone): \DateTimeZone
    {
        return null === $project->getTimezone() && \is_string($timezone) && ProjectZone::isValid($timezone)
            ? new \DateTimeZone($timezone)
            : $this->zone->of($project);
    }

    private function line(mixed $text): string
    {
        if (!\is_string($text)) {
            throw ProjectException::invalid('text must be text');
        }
        $line = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $text));
        if ('' === $line) {
            throw ProjectException::invalid('text must not be empty');
        }
        if (mb_strlen($line) > self::TEXT_MAX) {
            throw ProjectException::invalid('text is longer than '.self::TEXT_MAX.' characters');
        }

        return $line;
    }

    /**
     * @return list<array<string, mixed>>|null what the line holds, or null when no usable answer came
     */
    private function read(User $user, string $kind, string $line, \DateTimeZone $zone): ?array
    {
        $reply = $this->call->askFor(
            $user,
            ProjectQuickAddPrompt::instruction($kind),
            ProjectQuickAddPrompt::build($this->clock->now(), $zone, $line),
            ProjectQuickAddSchema::build($kind),
        );
        $read = null === $reply ? null : ProjectBoardReply::typed($reply, $kind);
        if (null === $read) {
            return null;
        }
        $bodies = [];
        foreach ($read as $fields) {
            // A title the line does not carry is the model's own: nothing of that answer is used.
            if (!ProjectBoardEvidence::covers((string) $fields['title'], $line)) {
                return null;
            }
            if (!ProjectBoardEvidence::covers(\is_string($fields['contact'] ?? null) ? $fields['contact'] : '', $line)) {
                unset($fields['contact']);
            }
            // The line is the title and its day; a detail would be the model's words.
            unset($fields['detail']);
            $bodies[] = ['kind' => $kind, ...$fields];
        }

        return $bodies;
    }

    /**
     * @return array<string, mixed>
     */
    private static function asTyped(string $line): array
    {
        $body = ['kind' => ProjectItem::KIND_TASK, 'title' => $line];
        if (mb_strlen($line) > ProjectItemInput::TITLE_MAX) {
            $body['title'] = mb_substr($line, 0, ProjectItemInput::TITLE_MAX - 1).'…';
            $body['detail'] = $line;
        }

        return $body;
    }
}
