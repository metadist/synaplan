<?php

declare(strict_types=1);

namespace App\AI\Provider\Concerns;

/**
 * A provider that waits for a render re-arms a short PHP time limit for every
 * poll. Left behind, that limit keeps counting and ends the process in the
 * middle of whatever comes next: the download, the next step of a task, the
 * next job of a worker. This puts the limit from before the wait back.
 */
trait PutsTimeLimitBack
{
    abstract private function extendExecutionTime(int $seconds): void;

    /**
     * @template T
     *
     * @param callable(): T $wait
     *
     * @return T
     */
    private function putTimeLimitBackAfter(callable $wait): mixed
    {
        $before = (int) ini_get('max_execution_time');

        try {
            return $wait();
        } finally {
            // Zero means no limit, which extendExecutionTime() cannot set. A day
            // is longer than any request, command or worker runs.
            $this->extendExecutionTime($before > 0 ? $before : 86400);
        }
    }
}
