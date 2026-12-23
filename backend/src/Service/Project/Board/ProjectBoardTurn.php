<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

/**
 * The turn the board's writer works on: whose project and message it is,
 * which answer the changes are logged under, whether the board showed
 * exactly one proposal, and what the person had turned down before.
 */
final readonly class ProjectBoardTurn
{
    public function __construct(
        public int $projectId,
        public int $userId,
        public string $message,
        public int $questionId,
        public int $answerId,
        public \DateTimeZone $zone,
        public bool $onlyProposal,
        /** @var array<string, array<string, true>> the plain titles the person had turned down before the model was asked, by kind */
        public array $turnedDown = [],
        /** How many entries the list "Turned down" held that the model was given. */
        public int $turnedDownShown = 0,
        /** @var list<string> what the person replied when the assistant asked them back */
        public array $replies = [],
    ) {
    }
}
