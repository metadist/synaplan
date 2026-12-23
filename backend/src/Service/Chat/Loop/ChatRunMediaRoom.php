<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\User;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobCanceller;
use App\Service\Media\MediaJobConfig;
use App\Service\Media\MediaJobService;
use App\Service\RateLimitService;

/**
 * Whether an account may start one more media job now, and how a run's job
 * stands. Nothing here counts per run: a run makes as many files as its
 * person asked for. Two things of the account decide. The operator's
 * setting for jobs at the same time, and what the plan has left: a job
 * counts against the plan only when it ends, so the jobs still being made
 * are held against it and a run never starts more than the plan pays for.
 * A run that meets either waits for a job to end instead of giving up.
 */
final readonly class ChatRunMediaRoom
{
    /** The plan limit a kind counts against. */
    private const ACTIONS = [MediaJob::TYPE_IMAGE => 'IMAGES', MediaJob::TYPE_VIDEO => 'VIDEOS', MediaJob::TYPE_AUDIO => 'AUDIOS'];

    public function __construct(
        private MediaJobService $jobs,
        private MediaJobConfig $config,
        private RateLimitService $limits,
        private MediaJobCanceller $canceller,
    ) {
    }

    public function free(User $user, string $kind): bool
    {
        $active = $this->jobs->findActiveForUser((int) $user->getId(), \PHP_INT_MAX);
        if (\count($active) >= $this->config->maxActiveJobsPerUser()) {
            return false;
        }
        $beingMade = \count(array_filter($active, static fn (MediaJob $job): bool => $kind === $job->getType()));

        // With none being made the plan's own check answers, and says why when it refuses.
        return 0 === $beingMade || $beingMade < $this->left($user, $kind);
    }

    /** The job, when it still exists and belongs to this account. */
    public function job(int $userId, string $jobKey): ?MediaJob
    {
        return $this->jobs->findForUser($jobKey, $userId);
    }

    /**
     * Stops a job that has not ended: a film's render at its provider too,
     * so it is not rendered on and not charged. A job that already ended
     * stays as it is.
     */
    public function cancel(int $userId, string $jobKey): void
    {
        $job = $this->job($userId, $jobKey);
        if (null !== $job) {
            $this->canceller->cancel($job);
        }
    }

    /** How many more files of this kind the plan pays for now: the tighter of its hourly and monthly limit. */
    private function left(User $user, string $kind): int
    {
        $check = $this->limits->checkLimit($user, self::ACTIONS[$kind] ?? 'IMAGES');
        $left = \is_int($check['remaining'] ?? null) ? $check['remaining'] : \PHP_INT_MAX;
        $hourly = \is_array($check['hourly'] ?? null) ? ($check['hourly']['remaining'] ?? null) : null;

        return max(0, \is_int($hourly) ? min($left, $hourly) : $left);
    }
}
