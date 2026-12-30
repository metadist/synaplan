<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Prompt\PromptCatalog;
use App\Repository\ProjectItemRepository;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;

/**
 * What a turn of a project chat is told of the project's notes. They are
 * read from the board at the start of the turn, so a new chat knows a note
 * written a moment ago and no longer knows one that was deleted (G23).
 *
 * Only confirmed notes are shown, never a proposal, and a note of a
 * private chat is shown to its author only. How many go along depends on
 * the answering model ({@see ProjectNotes}).
 */
final readonly class ProjectNotesContext
{
    public const TOPIC = 'tools:project_notes';

    public function __construct(
        private ProjectsAccess $access,
        private ProjectsConfig $config,
        private ProjectItemRepository $items,
    ) {
    }

    /** The notes for a turn of `$viewerId`; null when the board is off in the project or there is no note. */
    public function notes(Project $project, int $viewerId): ?ProjectNotes
    {
        if (!$this->access->allowsBoardOwner($project->getUserId())) {
            return null;
        }

        return ProjectNotes::of(self::intro(), $this->items->notesForAnswer((int) $project->getId(), $viewerId), $this->config->notesPromptMaxTokens());
    }

    public static function intro(): string
    {
        foreach (PromptCatalog::all() as $entry) {
            if (self::TOPIC === $entry['topic']) {
                return $entry['prompt'];
            }
        }

        throw new \LogicException('The prompt catalog has no '.self::TOPIC.' entry.');
    }
}
