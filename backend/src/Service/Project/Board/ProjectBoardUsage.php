<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Project;
use App\Repository\ProjectBoardOpensRepository;
use App\Repository\ProjectItemLogRepository;
use App\Service\Project\ProjectsConfig;
use Psr\Clock\ClockInterface;

/**
 * The numbers the board is judged by: whether what the AI wrote was right,
 * whether its proposals are useful, and whether people come back. Counts
 * over the whole install, without content and without names.
 */
final readonly class ProjectBoardUsage
{
    /** Percent of the changes the AI wrote that may be taken back, at most. */
    public const UNDONE_BELOW = 10;
    /** Percent of the answered proposals that should get a yes, at least. */
    public const ACCEPTED_ABOVE = 60;

    public function __construct(
        private ProjectBoardOpensRepository $opens,
        private ProjectItemLogRepository $logs,
        private ProjectsConfig $config,
        private ClockInterface $clock,
    ) {
    }

    public function opened(Project $project): void
    {
        $this->opens->record((int) $project->getId(), $this->clock->now());
    }

    /**
     * @param int $since Unix seconds, 0 for everything
     *
     * @return array{
     *     enabled: bool,
     *     changes: array{written: int, undone: int, removed: int},
     *     proposals: array{accepted: int, rejected: int, waiting: int},
     *     opens: array{times: int, projects: int},
     *     thirdWeek: array{withBoard: array{projects: int, used: int}, withoutBoard: array{projects: int, used: int}},
     *     goals: array{undoneBelow: int, acceptedAbove: int},
     * }
     */
    public function numbers(int $since): array
    {
        $from = new \DateTimeImmutable('@'.$since);

        return [
            'enabled' => $this->config->isBoardEnabled(),
            ...ProjectBoardRates::of($this->logs->eventsSince($from)),
            'opens' => $this->opens->totals($from),
            'thirdWeek' => $this->opens->thirdWeek($this->clock->now()),
            'goals' => ['undoneBelow' => self::UNDONE_BELOW, 'acceptedAbove' => self::ACCEPTED_ABOVE],
        ];
    }
}
