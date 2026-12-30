<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Model\ProjectFolder;
use App\Service\Project\Board\ProjectNotes;

/**
 * What a chat in a project adds to a turn: the knowledge folder, pinned on
 * the server, the instructions block of the system prompt, and the block
 * that says what the project is and holds ({@see ProjectOverviewBlock}).
 */
final readonly class ProjectTurnContext
{
    /** The processing option that marks a turn of a chat in a project. */
    public const TURN_OPTION = 'project_chat';

    /** The processing option that carries this object to where the answering model is known. */
    public const CONTEXT_OPTION = 'project_context';

    /** What the project is, holds and remembers, its notes and its board, in this order. */
    public string $overview;

    public function __construct(
        public string $groupKey,
        public string $name,
        public ?string $instructions,
        private string $project = '',
        public ?ProjectNotes $notes = null,
        private string $board = '',
        /** The project's id; 0 where only its texts matter. */
        public int $projectId = 0,
        /** The project has a board: a step after each answer writes to it, its calendar among it. */
        public bool $boardOn = false,
        /** The project's folder where the chat's readers see a part of it, or it lies in another account; null when it is the person's own. */
        public ?ProjectFolder $folder = null,
    ) {
        $this->overview = $project.($notes?->block() ?? '').$board;
    }

    /** Whether the project is this person's own: only then may a run add to it. */
    public function isOwnOf(int $userId): bool
    {
        return null === $this->folder || $this->folder->ownerId === $userId;
    }

    /** The same context with as many notes as go along with a model of this context window in tokens. */
    public function within(?int $window): self
    {
        return null === $this->notes ? $this : new self($this->groupKey, $this->name, $this->instructions, $this->project, $this->notes->within($window), $this->board, $this->projectId, $this->boardOn, $this->folder);
    }

    /**
     * A turn's options with the overview fitted to the model that answers.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function fitted(array $options, ?int $window): array
    {
        $project = $options[self::CONTEXT_OPTION] ?? null;
        if ($project instanceof self) {
            $options['project_overview'] = $project->within($window)->overview;
        }

        return $options;
    }
}
