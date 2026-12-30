<?php

declare(strict_types=1);

namespace App\Message;

/**
 * One file of a watch that runs a task has settled: start the task on it, off
 * the sweep that found it. Carries the id of the watch item.
 */
final readonly class RunTaskOnWatchedFile
{
    public function __construct(public int $itemId)
    {
    }
}
