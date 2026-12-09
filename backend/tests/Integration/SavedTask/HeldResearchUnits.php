<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Service\Research\Run\ResearchUnitBus;

/**
 * Keeps research steps back until release(), so a task pauses before its
 * research ends, as it does when the steps run on a worker.
 */
final class HeldResearchUnits implements ResearchUnitBus
{
    /** @var list<array{string, string, int}> */
    private array $units = [];
    private bool $holding = true;

    public function __construct(private readonly ResearchUnitBus $queue)
    {
    }

    public function dispatch(string $runId, string $unit, int $seq, int $delayMs): void
    {
        if ($this->holding) {
            $this->units[] = [$runId, $unit, $seq];

            return;
        }
        $this->queue->dispatch($runId, $unit, $seq, $delayMs);
    }

    public function held(): int
    {
        return count($this->units);
    }

    public function release(): void
    {
        $this->holding = false;
        foreach ($this->units as [$runId, $unit, $seq]) {
            $this->queue->dispatch($runId, $unit, $seq, 0);
        }
        $this->units = [];
    }
}
