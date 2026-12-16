<?php

declare(strict_types=1);

namespace App\AI\Provider\Concerns;

/**
 * Code that works for long re-arms a short PHP time limit for every part: a
 * poll for a render, a window of chunks to index. Left behind, that limit keeps
 * counting and ends the process in the middle of whatever comes next: the
 * download, the next step of a task, the next job of a worker, or a worker that
 * only waits. This puts the limit from before back.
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
            $this->putTimeLimitBack($before);
        }
    }

    private function putTimeLimitBack(int $before): void
    {
        // Zero means no limit, which extendExecutionTime() cannot set. A day
        // is longer than any request or task runs.
        $this->extendExecutionTime($before > 0 ? $before : 86400);
    }
}
