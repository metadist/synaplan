<?php

declare(strict_types=1);

namespace App\Service\Run;

/**
 * Another worker holds the unit now. This one must say nothing more about the
 * run: its checkpoint would be refused, and the other one finishes the unit.
 */
final class RunClaimLost extends \RuntimeException
{
    public function __construct(string $runId)
    {
        parent::__construct(sprintf('The claim on a unit of run %s was lost.', $runId));
    }
}
