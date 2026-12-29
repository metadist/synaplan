<?php

declare(strict_types=1);

namespace App\Service\CloudWatch;

use App\Service\SavedTask\SavedTaskDisabledException;

/**
 * How a watched file is listed when the start of its task threw.
 *
 * A start that is refused is a decision: the owner turned the task off, the
 * agent is paused or archived, Saved Tasks are off for the account. Such a
 * file is listed as not started, and it is no part of the failures that stop
 * a watch. Two cases are failed runs instead: a refusal because failed runs
 * turned the task off, and every error that is no refusal at all (a database
 * that is gone, a bug in a step). An outage must not look like a task its
 * owner turned off.
 */
final class RefusedStart
{
    private function __construct()
    {
    }

    /**
     * @param bool $pausedByFailures whether failed runs turned the task of the watch off
     */
    public static function isAFailedRun(\Throwable $error, bool $pausedByFailures): bool
    {
        if (!$error instanceof SavedTaskDisabledException) {
            return true;
        }

        return SavedTaskDisabledException::TASK_OFF === $error->reason && $pausedByFailures;
    }
}
