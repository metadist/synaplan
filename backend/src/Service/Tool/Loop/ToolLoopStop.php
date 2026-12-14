<?php

declare(strict_types=1);

namespace App\Service\Tool\Loop;

/**
 * Why an agent tool loop ended. `Iterations`, `Deadline`, `Budget` and
 * `Disconnected` come from the loop itself; every other reason is the
 * adapter's.
 */
enum ToolLoopStop: string
{
    /** The model answered without asking for a Synaplan tool. */
    case Answered = 'answered';
    /** The turn holds calls only the client can run. */
    case ClientTools = 'client_tools';
    /** The upstream turn failed. */
    case Failed = 'failed';
    /** The adapter ended the run for a reason of its own wire. */
    case Halted = 'halted';
    case Iterations = 'iterations';
    case Deadline = 'deadline';
    /** The account's cost budget ran out between two rounds. */
    case Budget = 'budget';
    /** The client closed the connection between two rounds. */
    case Disconnected = 'disconnected';

    public function isLimit(): bool
    {
        return \in_array($this, [self::Iterations, self::Deadline, self::Budget, self::Disconnected], true);
    }
}
