<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Service\Infrastructure\RedisService;

/**
 * The receipt of a media job's usage row: who may write it, and what it cost.
 *
 * The job's own snapshot cannot hold this. A finished snapshot refuses every
 * later write ({@see MediaJobStore::save()}), so a mark set after the job
 * completed was never stored, and every later sync of the job from the store
 * (the status poll of its owner is one) wrote the row again. The receipt is a
 * key of its own, taken in one atomic step before the row is written: of a
 * worker and a poll that sync the same job at once, one writes the row.
 *
 * The receipt is taken once and not handed on. A process that is killed
 * between taking it and writing the row leaves the job without a row: the
 * operator loses one charge, and no account is ever charged twice. A receipt
 * that could be taken over after a while would turn the other half of that
 * moment (the row is written, the receipt not yet settled) into a second
 * charge. Both halves can only be closed by a usage row that names its job
 * under a unique key, which the usage table does not have.
 */
final readonly class MediaJobBillingReceipt
{
    private const PREFIX = 'mediajob:billed:';

    /** Longer than a finished job stays in the store (one hour): no sync of the job comes after its receipt is gone, settled or not. */
    private const TTL_SECONDS = 7200;

    private const CLAIMED = 'claimed';
    private const COST = 'cost:';

    public function __construct(
        private RedisService $redis,
    ) {
    }

    /**
     * True for the one caller that may write the usage row of this job. False
     * when another has it, and when the store did not answer: a row is never
     * written without a receipt.
     */
    public function claim(MediaJob $job): bool
    {
        return true === $this->redis->trySetIfAbsent(self::key($job), self::CLAIMED, self::TTL_SECONDS);
    }

    /** The row was not written after all: a later sync may try again. */
    public function release(MediaJob $job): void
    {
        $this->redis->delete(self::key($job));
    }

    /** The row is written, at this cost. */
    public function settle(MediaJob $job, string $chargedCost): void
    {
        $this->redis->set(self::key($job), self::COST.$chargedCost, self::TTL_SECONDS);
    }

    /** What the job was charged, once its row is written; null before that. */
    public function chargedCost(MediaJob $job): ?string
    {
        $value = $this->redis->get(self::key($job));

        return null !== $value && str_starts_with($value, self::COST) ? substr($value, \strlen(self::COST)) : null;
    }

    private static function key(MediaJob $job): string
    {
        return self::PREFIX.$job->getJobKey();
    }
}
