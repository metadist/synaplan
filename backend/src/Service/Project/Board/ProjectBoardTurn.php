<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

/**
 * The turn the board's writer works on: whose project and message it is,
 * which answer the changes are logged under, and whether the board showed
 * exactly one proposal.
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
    ) {
    }
}
