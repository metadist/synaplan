<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\AI\Exception\ChatFailureReason;
use App\AI\Interface\SupportsAsyncVideo;
use App\Service\Message\StoredAdminDiagnostics;
use Psr\Log\LoggerInterface;

/**
 * Owns the lifecycle of {@see MediaJob} records: creation, state transitions,
 * heartbeats and the client-facing status projection.
 *
 * This is the single place that knows the rules of the job state machine, so
 * the worker, the reaper and the HTTP layer all transition jobs the same way
 * and always through a terminal state (the whole point of the job record).
 * Persistence/indexing is delegated to {@see MediaJobStore} (Redis).
 */
final class MediaJobService
{
    /**
     * Hard per-type lifetime ceilings (seconds). Past this the reaper marks the
     * job timed_out regardless of provider state — the "no job runs forever"
     * rail. Generous enough for legitimate 4K renders, finite by design.
     */
    private const DEADLINE_SECONDS = [
        MediaJob::TYPE_VIDEO => 1200, // 20 min
        MediaJob::TYPE_IMAGE => 240,  // 4 min
        MediaJob::TYPE_AUDIO => 600,  // 10 min
    ];

    private const DEFAULT_DEADLINE_SECONDS = 900;

    /** The rail for a render whose provider names its own deadline ({@see extendDeadline()}). */
    private const MAX_DEADLINE_SECONDS = SupportsAsyncVideo::MAX_WAIT_SECONDS;

    public function __construct(
        private readonly MediaJobStore $store,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Stage a new job in `queued`. The caller is expected to dispatch the
     * advancer (see MediaJobDispatcher) after this returns.
     *
     * @param array<string, mixed> $params {
     *                                     userId:int, type:string, provider:string,
     *                                     prompt?:?string, modelId?:?int, model?:?string,
     *                                     chatId?:?int, messageId?:?int, nodeId?:?string, trackId?:?string,
     *                                     inputRef?:?string, options?:array<string,mixed>
     *                                     }
     */
    public function create(array $params): MediaJob
    {
        $type = is_string($params['type'] ?? null) ? $params['type'] : MediaJob::TYPE_VIDEO;

        $job = new MediaJob();
        $job->setUserId((int) ($params['userId'] ?? 0))
            ->setType($type)
            ->setProvider(is_string($params['provider'] ?? null) ? $params['provider'] : 'unknown')
            ->setPrompt(isset($params['prompt']) && is_string($params['prompt']) ? $params['prompt'] : null)
            ->setModelId(isset($params['modelId']) ? (int) $params['modelId'] : null)
            ->setModel(isset($params['model']) && is_string($params['model']) ? $params['model'] : null)
            ->setChatId(isset($params['chatId']) ? (int) $params['chatId'] : null)
            ->setMessageId(isset($params['messageId']) ? (int) $params['messageId'] : null)
            ->setNodeId(isset($params['nodeId']) && is_string($params['nodeId']) ? $params['nodeId'] : null)
            ->setTrackId(isset($params['trackId']) && is_string($params['trackId']) ? $params['trackId'] : null)
            ->setInputRef(isset($params['inputRef']) && is_string($params['inputRef']) ? $params['inputRef'] : null)
            ->setDeadlineAt(time() + $this->deadlineSecondsFor($type));

        if (isset($params['options']) && is_array($params['options'])) {
            /** @var array<string, mixed> $options */
            $options = $params['options'];
            // Strip request-scoped callables (progress_callback, cancel_check) and
            // any other non-JSON-serializable value before the job is persisted to
            // Redis. Without this a closure reaches json_encode in MediaJobStore,
            // the snapshot serializes wrong/empty, and find() later returns null —
            // the job silently vanishes mid-render (observed: "advancer gave up
            // while the provider succeeded").
            $job->setOptions($this->sanitizeOptions($options));
        }

        $this->store->save($job);

        $this->logger->info('MediaJob created', [
            'job_key' => $job->getJobKey(),
            'type' => $job->getType(),
            'provider' => $job->getProvider(),
            'user_id' => $job->getUserId(),
            'message_id' => $job->getMessageId(),
            'node_id' => $job->getNodeId(),
            'deadline_at' => $job->getDeadlineAt(),
        ]);

        return $job;
    }

    public function findByKey(string $jobKey): ?MediaJob
    {
        return $this->store->find($jobKey);
    }

    /**
     * Look up a job by key, enforcing ownership. Returns null for both
     * "not found" and "not yours" so callers cannot probe other users' jobs.
     */
    public function findForUser(string $jobKey, int $userId): ?MediaJob
    {
        $job = $this->store->find($jobKey);
        if (null === $job || $job->getUserId() !== $userId) {
            return null;
        }

        return $job;
    }

    public function save(MediaJob $job): void
    {
        $this->store->save($job);
    }

    /**
     * Re-open a wrongly-failed video job so the advancer can re-poll its provider
     * operation and finalize it if the provider actually completed it.
     *
     * Recovery for the failure mode where a transient poll error failed the job
     * while the provider (e.g. Google Veo) kept rendering and succeeded. Only
     * applies to terminal failed/timed_out jobs that still hold a provider
     * operation handle ({@see MediaJob::getProviderRef()}); image/audio jobs have
     * no handle to re-poll and are not eligible. Returns false when not eligible.
     *
     * Resets the deadline so the re-poll has a fresh window, clears the error and
     * the transient-failure streak, and drives the job back to `running`.
     */
    public function reopenForRecovery(MediaJob $job): bool
    {
        if (!in_array($job->getStatus(), [MediaJob::STATUS_FAILED, MediaJob::STATUS_TIMED_OUT], true)) {
            return false;
        }

        $providerRef = $job->getProviderRef();
        if (null === $providerRef || '' === $providerRef) {
            return false;
        }

        $options = $job->getOptions();
        unset($options['_transientFailures'], $options['_lastError']);
        $job->setOptions($options);

        $job->setError(null)
            ->setFinishedAt(null)
            ->setDeadlineAt(time() + $this->deadlineSecondsFor($job->getType()))
            ->setStatus(MediaJob::STATUS_RUNNING);
        $this->store->save($job);

        $this->logger->info('MediaJob re-opened for recovery', [
            'job_key' => $job->getJobKey(),
            'provider' => $job->getProvider(),
            'provider_ref' => $providerRef,
        ]);

        return true;
    }

    /**
     * Point a job at the assistant (OUT) message the user actually sees.
     *
     * The chat detach path creates the job inside the media handler, which only
     * has the INCOMING user message — the OUTGOING assistant message (the one
     * that carries the `media_job` meta and renders the banner) is persisted
     * later by StreamController. Without rebinding, the worker would sync the
     * wrong (incoming) message on completion and the visible bubble would stay
     * stuck on "running" forever.
     *
     * Terminal jobs are rebound too (#1239): a fast render can complete while
     * still bound to the IN message, where the terminal sync is deliberately
     * skipped (#1218 direction guard). Returning the job lets the caller run a
     * second-chance {@see MediaJobMessageSync::syncTerminalState()} against the
     * fresh OUT binding — otherwise the finished media never reaches the bubble
     * and the task card spins forever. Returns null when the job is unknown.
     */
    public function rebindMessage(string $jobKey, int $messageId): ?MediaJob
    {
        $job = $this->store->find($jobKey);
        if (null === $job) {
            return null;
        }
        if ($job->getMessageId() === $messageId) {
            return $job;
        }

        $job->setMessageId($messageId);
        $this->store->save($job);

        $this->logger->info('MediaJob rebound to outgoing message', [
            'job_key' => $jobKey,
            'message_id' => $messageId,
            'terminal' => $job->isTerminal(),
        ]);

        return $job;
    }

    public function markSubmitting(MediaJob $job): void
    {
        if (null === $job->getStartedAt()) {
            $job->setStartedAt(time());
        }
        $job->setStatus(MediaJob::STATUS_SUBMITTING);
        $this->store->save($job);
    }

    public function markRunning(MediaJob $job, ?string $providerRef = null): void
    {
        if (null !== $providerRef) {
            $job->setProviderRef($providerRef);
        }
        if (null === $job->getStartedAt()) {
            $job->setStartedAt(time());
        }
        $job->setStatus(MediaJob::STATUS_RUNNING);
        $this->store->save($job);
    }

    public function updateProgress(MediaJob $job, ?int $percent, ?string $providerStatus): void
    {
        if (null !== $percent) {
            $job->setPercent($percent);
        }
        if (null !== $providerStatus) {
            $job->setProviderStatus($providerStatus);
        }
        $job->heartbeat();
        $this->store->save($job);
    }

    public function markFinalizing(MediaJob $job): void
    {
        $job->setStatus(MediaJob::STATUS_FINALIZING);
        $this->store->save($job);
    }

    /**
     * @param array<string, mixed> $result completed file descriptor
     */
    public function markCompleted(MediaJob $job, array $result): bool
    {
        if ($this->adoptFreshMessageBinding($job)) {
            return false;
        }
        $job->setResult($result)
            ->setPercent(100)
            ->setError(null)
            ->setFinishedAt(time())
            ->setStatus(MediaJob::STATUS_COMPLETED);
        if (!$this->persist($job)) {
            return false;
        }

        $this->logger->info('MediaJob completed', [
            'job_key' => $job->getJobKey(),
            'elapsed_seconds' => $job->getElapsedSeconds(),
        ]);

        return true;
    }

    public function markFailed(MediaJob $job, string $error): bool
    {
        if ($this->adoptFreshMessageBinding($job)) {
            return false;
        }
        $this->ensureFailureReason($job, ChatFailureReason::Unknown->value);
        $job->setError($this->truncateError($error))
            ->setFinishedAt(time())
            ->setStatus(MediaJob::STATUS_FAILED);
        if (!$this->persist($job)) {
            return false;
        }

        $this->logger->warning('MediaJob failed', [
            'job_key' => $job->getJobKey(),
            'error' => $job->getError(),
            'elapsed_seconds' => $job->getElapsedSeconds(),
        ]);

        return true;
    }

    public function markCancelled(MediaJob $job): bool
    {
        if ($this->adoptFreshMessageBinding($job)) {
            return false;
        }
        $job->setFinishedAt(time())
            ->setStatus(MediaJob::STATUS_CANCELLED);
        if (!$this->persist($job)) {
            return false;
        }

        return true;
    }

    public function markTimedOut(MediaJob $job, string $reason): bool
    {
        if ($this->adoptFreshMessageBinding($job)) {
            return false;
        }
        $this->ensureFailureReason($job, ChatFailureReason::Timeout->value);
        $job->setError($this->truncateError($reason))
            ->setFinishedAt(time())
            ->setStatus(MediaJob::STATUS_TIMED_OUT);
        if (!$this->persist($job)) {
            return false;
        }

        $this->logger->warning('MediaJob timed out', [
            'job_key' => $job->getJobKey(),
            'reason' => $reason,
            'elapsed_seconds' => $job->getElapsedSeconds(),
        ]);

        return true;
    }

    /**
     * Store the job unless a terminal snapshot already won the race.
     * On a loss the in-memory job adopts that snapshot.
     */
    private function persist(MediaJob $job): bool
    {
        $winner = $this->store->save($job);
        if (null === $winner) {
            return true;
        }

        $this->copyStoredOutcome($job, $winner);
        $this->logger->info('MediaJob kept the stored outcome', [
            'job_key' => $job->getJobKey(),
            'status' => $winner->getStatus(),
        ]);

        return false;
    }

    /**
     * Re-adopt the stored message binding before a terminal save (#1239).
     *
     * The worker holds its MediaJob object in memory for the whole render.
     * When StreamController rebinds the job to the freshly persisted OUT
     * message DURING that render, the worker's terminal save would overwrite
     * the rebind with its stale IN-message id — the terminal sync then hits
     * the IN row, is (correctly) skipped by the #1218 direction guard, and the
     * bubble/task card never resolves. Refreshing the binding right before the
     * terminal transition makes the last write carry the freshest target.
     * (A rebind landing inside the refresh→save window is still lost, but the
     * window is milliseconds instead of the whole render.)
     *
     * Returns true when the stored job is already terminal. The in-memory job
     * is aligned to that outcome and the caller must not write a new one:
     * a slow render used to finish after the reaper had timed it out and
     * silently flip the chat to completed (#2308).
     */
    private function adoptFreshMessageBinding(MediaJob $job): bool
    {
        $stored = $this->store->find($job->getJobKey());
        if (null === $stored) {
            return false;
        }
        $storedMessageId = $stored->getMessageId();
        if (null !== $storedMessageId && $storedMessageId !== $job->getMessageId()) {
            $this->logger->info('MediaJob adopting rebound message id at terminal transition', [
                'job_key' => $job->getJobKey(),
                'stale_message_id' => $job->getMessageId(),
                'message_id' => $storedMessageId,
            ]);
            $job->setMessageId($storedMessageId);
        }

        if (!$stored->isTerminal()) {
            return false;
        }

        $this->copyStoredOutcome($job, $stored);
        $this->logger->info('MediaJob kept its terminal outcome', [
            'job_key' => $job->getJobKey(),
            'status' => $stored->getStatus(),
        ]);

        return true;
    }

    private function copyStoredOutcome(MediaJob $job, MediaJob $stored): void
    {
        $storedMessageId = $stored->getMessageId();
        if (null !== $storedMessageId && $storedMessageId !== $job->getMessageId()) {
            $job->setMessageId($storedMessageId);
        }
        $job->setStatus($stored->getStatus())
            ->setError($stored->getError())
            ->setFinishedAt($stored->getFinishedAt());
        if (null !== $stored->getResult()) {
            $job->setResult($stored->getResult());
        }

        // The user sentence above is the winner's. The red notice reads the
        // reason and provider dump from options, so those must be the winner's
        // too — including when the winner stored neither.
        $options = $job->getOptions();
        $storedOptions = $stored->getOptions();
        foreach ([MediaJob::OPT_ERROR_REASON, MediaJob::OPT_ERROR_DEBUG] as $key) {
            if (array_key_exists($key, $storedOptions)) {
                $options[$key] = $storedOptions[$key];
            } else {
                unset($options[$key]);
            }
        }
        $job->setOptions($options);
    }

    public function heartbeat(MediaJob $job): void
    {
        $job->heartbeat();
        $this->store->save($job);
    }

    /**
     * @return list<MediaJob>
     */
    public function findStale(int $heartbeatCutoff, int $limit = 100): array
    {
        return $this->store->findStale($heartbeatCutoff, $limit);
    }

    /**
     * @return list<MediaJob>
     */
    public function findByMessage(int $messageId): array
    {
        return $this->store->findByMessage($messageId);
    }

    /**
     * Seconds an active job may sit `queued`/`submitting` before we surface a
     * worker-down hint to the UI. Generous enough for cold-start cache warmup,
     * tight enough that a silent worker outage shows up in well under a minute.
     */
    public const STALL_QUEUED_SECONDS = 45;

    /**
     * Map an internal job to the card-friendly state vocabulary the frontend
     * already understands (running/done/failed/cancelled), plus the live
     * progress fields and the produced file when complete.
     *
     * @return array{
     *     job_id:string, status:string, state:string, type:string,
     *     percent:?int, provider_status:?string, elapsed_seconds:int,
     *     error:?string, error_reason:?string, file:?array<string,mixed>, finished:bool,
     *     created_at:int, updated_at:int, deadline_at:?int,
     *     max_wait_seconds:int, remaining_seconds:?int,
     *     stalled:bool, stall_reason:?string
     * }
     */
    public function toStatusArray(MediaJob $job): array
    {
        $result = $job->getResult();
        $file = is_array($result['file'] ?? null) ? $result['file'] : null;
        $deadlineAt = $job->getDeadlineAt();
        $now = time();
        $remainingSeconds = null !== $deadlineAt ? max(0, $deadlineAt - $now) : null;

        [$stalled, $stallReason] = $this->detectStall($job, $now);

        return [
            'job_id' => $job->getJobKey(),
            'status' => $job->getStatus(),
            'state' => $this->clientState($job->getStatus()),
            'type' => $job->getType(),
            'percent' => $job->getPercent(),
            'provider_status' => $job->getProviderStatus(),
            'elapsed_seconds' => $job->getElapsedSeconds(),
            'error' => $this->publicError($job),
            'error_reason' => $this->failureReason($job),
            'file' => $file,
            'finished' => $job->isTerminal(),
            'created_at' => $job->getCreated(),
            'updated_at' => $job->getUpdated(),
            'deadline_at' => $deadlineAt,
            'max_wait_seconds' => max($this->deadlineSecondsFor($job->getType()), (int) $deadlineAt - $job->getCreated()),
            'remaining_seconds' => $remainingSeconds,
            'stalled' => $stalled,
            'stall_reason' => $stallReason,
        ];
    }

    /**
     * Detect the "worker isn't picking jobs up" signal: a non-terminal job that
     * has been `queued` (or a video job stuck in `submitting`) for longer than
     * {@see STALL_QUEUED_SECONDS} without ever transitioning to `running`.
     * Image and audio stay in `submitting` while the provider renders, so that
     * status is not a stall. Returns [stalled, reason] where the reason is a
     * short i18n key the frontend maps to localized copy.
     *
     * @return array{0:bool, 1:?string}
     */
    private function detectStall(MediaJob $job, int $now): array
    {
        if ($job->isTerminal()) {
            return [false, null];
        }

        // Image and audio stay in `submitting` for the whole provider call.
        // That is the render, not a job sitting in the queue (#2308). Only a
        // job that has not been picked up, or a video submit that never
        // returned, is a stalled worker.
        $awaitingWorker = MediaJob::STATUS_QUEUED === $job->getStatus()
            || (MediaJob::STATUS_SUBMITTING === $job->getStatus() && MediaJob::TYPE_VIDEO === $job->getType());
        if ($awaitingWorker) {
            $age = $now - $job->getCreated();
            if ($age >= self::STALL_QUEUED_SECONDS) {
                return [true, 'queue_worker_down'];
            }
        }

        return [false, null];
    }

    public function deadlineSecondsFor(string $type): int
    {
        return self::DEADLINE_SECONDS[$type] ?? self::DEFAULT_DEADLINE_SECONDS;
    }

    /**
     * Let a job wait as long as its provider says the render can take. The
     * deadline only ever moves later. The caller saves the job.
     */
    public function extendDeadline(MediaJob $job, ?int $deadlineAt): void
    {
        $latest = min($deadlineAt ?? 0, $job->getCreated() + self::MAX_DEADLINE_SECONDS);
        if ($latest > ($job->getDeadlineAt() ?? PHP_INT_MAX)) {
            $job->setDeadlineAt($latest);
        }
    }

    /**
     * Drive an overdue active job to `timed_out`. Returns true when the job
     * was transitioned (callers should sync the assistant message).
     */
    public function enforceDeadline(MediaJob $job, string $userMessage): bool
    {
        if ($job->isTerminal() || !$job->isPastDeadline()) {
            return false;
        }

        $this->markTimedOut($job, $userMessage);

        return true;
    }

    /**
     * Active jobs whose platform deadline has passed — including jobs whose
     * worker is still heartbeating but the advancer never timed them out.
     *
     * @return list<MediaJob>
     */
    public function findPastDeadline(int $limit = 100): array
    {
        return $this->store->findPastDeadline($limit);
    }

    /**
     * Active jobs owned by one user, newest first — backs the global Jobs tray.
     * O(that user's jobs) via the per-user Redis index.
     *
     * @return list<MediaJob>
     */
    public function findActiveForUser(int $userId, int $limit = 200): array
    {
        $jobs = $this->store->findActiveForUser($userId, $limit);
        usort($jobs, static fn (MediaJob $a, MediaJob $b): int => $b->getCreated() <=> $a->getCreated());

        return $jobs;
    }

    /** Number of in-flight jobs a user currently has — backs the concurrency limit. */
    public function countActiveForUser(int $userId): int
    {
        return $this->store->countActiveForUser($userId);
    }

    public function langFromJob(MediaJob $job): string
    {
        $lang = $job->getOptions()['lang'] ?? null;

        return is_string($lang) && '' !== $lang ? $lang : 'en';
    }

    private function clientState(string $status): string
    {
        return match ($status) {
            MediaJob::STATUS_COMPLETED => 'done',
            MediaJob::STATUS_FAILED, MediaJob::STATUS_TIMED_OUT => 'failed',
            MediaJob::STATUS_CANCELLED => 'cancelled',
            default => 'running',
        };
    }

    /**
     * Recursively drop values that cannot survive a JSON round-trip (closures,
     * resources, objects), keeping scalars, nulls, and nested arrays of those.
     * Guarantees the persisted Redis snapshot never corrupts on a stray callable.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function sanitizeOptions(array $options): array
    {
        $clean = [];
        foreach ($options as $key => $value) {
            if (null === $value) {
                $clean[$key] = null;
                continue;
            }
            $sanitized = $this->sanitizeValue($value);
            if (null !== $sanitized) {
                $clean[$key] = $sanitized;
            }
        }

        return $clean;
    }

    private function sanitizeValue(mixed $value): mixed
    {
        if (is_scalar($value)) {
            return $value;
        }

        if (is_array($value)) {
            $clean = [];
            foreach ($value as $k => $v) {
                if (null === $v) {
                    $clean[$k] = null;
                    continue;
                }
                $sanitized = $this->sanitizeValue($v);
                if (null !== $sanitized) {
                    $clean[$k] = $sanitized;
                }
            }

            return $clean;
        }

        // Closure, resource, or any object — not JSON-serializable, drop it.
        return null;
    }

    /**
     * A caller may already have stored a precise reason. Otherwise the
     * terminal transition still names one, so the red notice can render.
     */
    private function ensureFailureReason(MediaJob $job, string $fallback): void
    {
        $options = $job->getOptions();
        $current = $options[MediaJob::OPT_ERROR_REASON] ?? null;
        if (is_string($current) && null !== ChatFailureReason::tryFrom($current)) {
            return;
        }

        $options[MediaJob::OPT_ERROR_REASON] = $fallback;
        $job->setOptions($options);
    }

    private function failureReason(MediaJob $job): ?string
    {
        $raw = $job->getOptions()[MediaJob::OPT_ERROR_REASON] ?? null;
        if (!is_string($raw)) {
            return null;
        }

        return ChatFailureReason::tryFrom($raw)?->value;
    }

    /**
     * Older failures appended the provider dump to the stored sentence.
     * Poll and realtime only ever carry the sentence.
     */
    private function publicError(MediaJob $job): ?string
    {
        $error = $job->getError();
        if (null === $error || '' === $error) {
            return $error;
        }

        return StoredAdminDiagnostics::userText($error);
    }

    private function truncateError(string $error): string
    {
        $error = trim($error);
        if (mb_strlen($error) <= 2000) {
            return $error;
        }

        return mb_substr($error, 0, 1997).'...';
    }
}
