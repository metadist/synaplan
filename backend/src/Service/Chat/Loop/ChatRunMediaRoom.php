<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobConfig;
use App\Service\Media\MediaJobService;

/**
 * Whether an account may start one more media job now, and how a run's job
 * stands. The ceiling is the operator's per-account setting for jobs at the
 * same time; a run that meets it waits for room instead of giving up.
 */
final readonly class ChatRunMediaRoom
{
    public function __construct(
        private MediaJobService $jobs,
        private MediaJobConfig $config,
    ) {
    }

    public function free(int $userId): bool
    {
        return $this->jobs->countActiveForUser($userId) < $this->config->maxActiveJobsPerUser();
    }

    /** The job, when it still exists and belongs to this account. */
    public function job(int $userId, string $jobKey): ?MediaJob
    {
        return $this->jobs->findForUser($jobKey, $userId);
    }

    /** Stops a job that has not ended. A job that already ended stays as it is. */
    public function cancel(int $userId, string $jobKey): void
    {
        $job = $this->job($userId, $jobKey);
        if (null !== $job && !$job->isTerminal()) {
            $this->jobs->markCancelled($job);
        }
    }
}
