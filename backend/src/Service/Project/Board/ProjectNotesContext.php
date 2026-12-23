<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Prompt\PromptCatalog;
use App\Repository\ProjectItemRepository;
use App\Service\Context\TokenEstimator;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsConfig;

/**
 * What a turn of a project chat is told of the project's notes. They are
 * read from the board at the start of the turn, so a new chat knows a note
 * written a moment ago and no longer knows one that was deleted (G23).
 *
 * Only confirmed notes are shown, never a proposal, and a note of a
 * private chat is shown to its author only. They have a budget of their
 * own, apart from the other items ({@see ProjectBoardContext}).
 */
final readonly class ProjectNotesContext
{
    public const TOPIC = 'tools:project_notes';

    public function __construct(
        private ProjectsAccess $access,
        private ProjectsConfig $config,
        private ProjectItemRepository $items,
        private TokenEstimator $estimator,
    ) {
    }

    /** The block for a turn of `$viewerId`; empty when the board is off for that person or there is no note. */
    public function block(Project $project, int $viewerId): string
    {
        if (!$this->access->allowsBoardOwner($viewerId)) {
            return '';
        }
        $projectId = (int) $project->getId();
        $limit = $this->config->notesInPrompt();
        $notes = $this->items->notesForAnswer($projectId, $viewerId, $limit);
        if ([] === $notes) {
            return '';
        }
        $total = \count($notes) < $limit ? \count($notes) : $this->items->countNotesForAnswer($projectId, $viewerId);

        return ProjectNotesBlock::render(self::intro(), $notes, $total, $this->config->notesPromptMaxTokens(), $this->estimator);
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
