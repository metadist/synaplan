<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Run;

use App\Service\Run\RunUnitBus;
use Symfony\Component\Messenger\Exception\TransportException;

/** Records what a test queued instead of queueing it. */
final class RecordingRunUnitBus implements RunUnitBus
{
    /** @var list<array{runId: string, unit: string, seq: int, delayMs: int}> */
    public array $queued = [];

    /** How many of the next calls the queue does not answer. */
    public int $silent = 0;

    public function dispatch(string $runId, string $unit, int $seq, int $delayMs): void
    {
        if ($this->silent > 0) {
            --$this->silent;

            throw new TransportException('read error on connection');
        }
        $this->queued[] = ['runId' => $runId, 'unit' => $unit, 'seq' => $seq, 'delayMs' => $delayMs];
    }
}
