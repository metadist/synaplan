<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\Repository\UserRepository;
use App\Service\RateLimitService;
use App\Service\Usage\RecordedUsage;
use Psr\Log\LoggerInterface;

/**
 * Records billable usage for a detached media job at its terminal state
 * (Release 4.0, Sprint E — issue #1146).
 *
 * The synchronous chat path bills the moment the provider charges us; a
 * detached job never ran that code, so without this an async render would
 * bypass quota/billing entirely. We bill ONLY on `completed` (a render the
 * provider actually produced) — failed / timed-out / cancelled jobs are never
 * billed, which automatically honours the provider refund rules (e.g.
 * Higgsfield refunds failed/nsfw and cancel-while-queued). Recording is
 * idempotent: the row is written by the one sync that takes the job's
 * {@see MediaJobBillingReceipt}, so a re-sync can never double-charge. (The
 * `_usage_recorded` flag on the job covers one object that is synced twice;
 * the store does not keep it once the job is finished.) It never throws, so a
 * billing hiccup can't break completion.
 */
final readonly class MediaJobUsageRecorder
{
    public function __construct(
        private RateLimitService $rateLimitService,
        private UserRepository $userRepository,
        private MediaJobService $jobService,
        private LoggerInterface $logger,
        private MediaJobBillingReceipt $receipts,
    ) {
    }

    /**
     * What the job was charged when its row was written, in this sync or in
     * an earlier one; null when it has no row.
     */
    public function chargedCost(MediaJob $job): ?string
    {
        $stashed = $job->getOptions()['_usage_charged_cost'] ?? null;

        return is_string($stashed) ? $stashed : $this->receipts->chargedCost($job);
    }

    public function record(MediaJob $job): ?RecordedUsage
    {
        if (MediaJob::STATUS_COMPLETED !== $job->getStatus()) {
            return null;
        }

        $options = $job->getOptions();
        if (!empty($options['_usage_recorded'])) {
            return null;
        }

        $userId = $job->getUserId();
        if ($userId <= 0) {
            return null;
        }

        $user = $this->userRepository->find($userId);
        if (null === $user) {
            return null;
        }

        $action = match ($job->getType()) {
            MediaJob::TYPE_VIDEO => 'VIDEOS',
            MediaJob::TYPE_AUDIO => 'AUDIOS',
            default => 'IMAGES',
        };
        $mediaUsage = is_array($options['media_usage'] ?? null) ? $options['media_usage'] : [];

        // Taken before the row is written: a second sync of this job, from
        // another process or a moment later, finds the receipt and writes none.
        if (!$this->receipts->claim($job)) {
            return null;
        }

        try {
            $recorded = \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, $action, [
                'provider' => $job->getProvider(),
                'model' => $job->getModel() ?? 'unknown',
                'model_id' => $job->getModelId(),
                'media_usage' => $mediaUsage,
            ]);
        } catch (\Throwable $e) {
            // Never let a billing-record hiccup break the terminal sync; give
            // the receipt back so a later retry can still bill.
            $this->receipts->release($job);
            $this->logger->error('MediaJobUsageRecorder: failed to record usage', [
                'job_key' => $job->getJobKey(),
                'action' => $action,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        // The receipt keeps the charged cost, so a later (re-)sync of the
        // message can still write the taximeter usage meta even though billing
        // already happened (e.g. job billed while bound to the IN message, meta
        // written after the rebind to the OUT message).
        $this->receipts->settle($job, $recorded->chargedCost);
        $options['_usage_recorded'] = true;
        $options['_usage_charged_cost'] = $recorded->chargedCost;
        $job->setOptions($options);
        $this->jobService->save($job);

        return $recorded;
    }
}
