<?php

declare(strict_types=1);

namespace App\AI\Interface;

/**
 * A video provider that supports a non-blocking submit → poll → download
 * lifecycle, so a long render can be advanced in short steps by a background
 * worker instead of blocking the request that started it.
 *
 * This is what makes the Redis-backed media-job system possible: the worker
 * submits once, polls once per cycle (re-arming nothing, holding no
 * connection), and finalizes — never the multi-minute blocking loop that used
 * to time out inside the FrankenPHP request.
 *
 * Credentials note: some providers (e.g. Veo) authenticate from a platform key
 * and ignore `$options`; others (e.g. Higgsfield) resolve per-user OR platform
 * credentials from `$options` on every call. The worker therefore re-injects
 * credentials (via {@see \App\AI\Service\AiFacade}) into `$options` for poll,
 * download and cancel — not just submit. The `operationName` returned by
 * {@see startVideoOperation()} is an opaque handle (for some providers a JSON
 * blob) that the same provider knows how to interpret in the later calls.
 */
interface SupportsAsyncVideo extends VideoGenerationProviderInterface
{
    /**
     * Option of {@see startVideoOperation()}: the media job's random key, stored
     * with the job before the submit. A provider that takes an idempotency key
     * sends it, so a job that is submitted twice pays for one render.
     */
    public const OPT_JOB_KEY = 'job_key';

    /**
     * The longest a render is waited for, counted from its submit, whatever
     * deadline the provider names. It holds for the media job and for a
     * provider that waits inside the request.
     */
    public const MAX_WAIT_SECONDS = 21600; // 6 h

    /**
     * Submit a render and return immediately with an opaque handle.
     *
     * `deadline_at` (unix time) is the latest moment the render can end, for a
     * provider that names one: the job then waits that long, and at most
     * {@see MAX_WAIT_SECONDS}. `poll_after_seconds` is the shortest pause the
     * provider asks for between two polls.
     *
     * @param array<string, mixed> $options provider options (prompt extras,
     *                                      reference image, resolution,
     *                                      credentials, …)
     *
     * @return array{operationName: string, model?: string, duration?: int, resolution?: ?string, deadline_at?: int, poll_after_seconds?: int}
     */
    public function startVideoOperation(string $prompt, array $options = []): array;

    /**
     * Poll a previously-submitted render exactly once (non-blocking).
     *
     * `provider_cost` is what the provider charged for the finished render, in
     * US dollars ({@see \App\Model\ProviderReportedCost}).
     *
     * @param string               $operationName opaque handle from {@see startVideoOperation()}
     * @param array<string, mixed> $options       re-injected credentials etc
     *
     * @return array{done: bool, videoUri: ?string, error: ?string, status?: ?string, percent?: ?int, deadline_at?: int, poll_after_seconds?: int, provider_cost?: float}
     */
    public function pollVideoOperationOnce(string $operationName, array $options = []): array;

    /**
     * Download the produced video as raw bytes.
     *
     * @param array<string, mixed> $options re-injected credentials etc
     */
    public function downloadVideoRaw(string $videoUri, array $options = []): string;

    /**
     * Best-effort: ask the provider to cancel an in-flight render so we stop
     * billing for output nobody is waiting for. Must not throw.
     *
     * @param array<string, mixed> $options re-injected credentials etc
     */
    public function cancelVideoOperation(string $operationName, array $options = []): void;
}
