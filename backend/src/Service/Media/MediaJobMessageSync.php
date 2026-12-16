<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\AI\Exception\ChatFailureReason;
use App\Repository\MessageRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\File\ThumbnailService;
use App\Service\Message\GeneratedMediaTextRenderer;
use App\Service\Message\PlaceholderReply;
use App\Service\Message\StoredAdminDiagnostics;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Usage\TurnUsageRows;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Keeps the persisted OUT message in sync with a terminal {@see MediaJob}.
 *
 * Two responsibilities:
 *   1. Update the `media_job` meta blob so a reload of the chat shows the same
 *      state Redis already knows (without this, a failed/completed job would
 *      reload as a perpetually "running" banner because the initial detach
 *      meta is the only record on the DB).
 *   2. On COMPLETED, register the generated file as a {@see \App\Entity\File}
 *      and attach it to the message — this is the single channel history
 *      endpoints serialize (`getFiles()`), so without it a reload shows an
 *      empty bubble even though the file is on disk and the job is `done`.
 *
 * Multitask node jobs (the job carries a `nodeId`) are synced differently
 * (#1239): the OUT message of a DAG turn holds the ASSEMBLED reply (poem +
 * connector text), so the single-task text mutation (clear on done / error on
 * failed) would destroy it, and the `media_job` banner meta belongs only to
 * single-task turns. Instead the matching card inside the persisted
 * `task_plan` meta is patched (state/url/error) and the BMESSAGE_TASKS row is
 * healed via the job key — the reload then shows the finished card exactly
 * like a card that completed inside the live turn.
 *
 * Placeholder replies are the exception: the assembler stored a generating
 * token or the degraded fallback because the image was still running. Those
 * may be replaced with the storage marker (or cleared on failure) without
 * touching model-written prose.
 */
final readonly class MediaJobMessageSync
{
    public function __construct(
        private MessageRepository $messageRepository,
        private MediaJobService $mediaJobService,
        private GeneratedFileRegistrar $fileRegistrar,
        private MediaJobRealtimeNotifier $realtimeNotifier,
        private MediaJobUsageRecorder $usageRecorder,
        private TaskPlanStore $taskPlanStore,
        private ThumbnailService $thumbnailService,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private EventDispatcherInterface $events,
    ) {
    }

    public function syncTerminalState(MediaJob $job): void
    {
        if (!$job->isTerminal()) {
            return;
        }
        if (null !== $job->chatRun()) {
            $this->settleForRun($job);

            return;
        }

        $messageId = $job->getMessageId();
        if (null === $messageId) {
            return;
        }

        $message = $this->messageRepository->find($messageId);
        if (null === $message) {
            return;
        }

        $status = $this->mediaJobService->toStatusArray($job);

        // Direction guard (#1218): media, meta and text belong on the OUT bubble.
        // A job starts bound to the IN message and is rebound to OUT by
        // StreamController; a render that ends before that must neither touch
        // the IN row (the prompt would be lost, the image pinned to the user)
        // nor publish realtime (the client would patch the user bubble). The
        // client's job poll resolves the OUT banner; billing still runs.
        if ('IN' === $message->getDirection()) {
            $this->logger->info('MediaJobMessageSync: skipped terminal mutation + realtime push on IN message (awaiting rebind)', [
                'job_key' => $job->getJobKey(),
                'message_id' => $messageId,
                'state' => $status['state'],
            ]);
            $this->usageRecorder->record($job);

            return;
        }

        $this->persistFailureNotice($message, $job);

        $nodeId = $job->getNodeId();
        if (null !== $nodeId && '' !== $nodeId) {
            $this->syncMultitaskNodeJob($job, $message, $status['state']);
        } else {
            $mediaJobMeta = [
                'job_id' => $job->getJobKey(),
                'type' => $job->getType(),
                'state' => $status['state'],
            ];
            if (null !== ($publicError = $this->publicError($job)) && '' !== $publicError) {
                $mediaJobMeta['error'] = $publicError;
            }
            $reason = $job->getOptions()[MediaJob::OPT_ERROR_REASON] ?? null;
            if (is_string($reason) && null !== ChatFailureReason::tryFrom($reason)) {
                $mediaJobMeta['error_reason'] = $reason;
            }

            $message->setMeta(
                'media_job',
                (string) json_encode($mediaJobMeta, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)
            );

            $this->writeEndText($job, $message);
            if (MediaJob::STATUS_COMPLETED === $job->getStatus()) {
                $prompt = trim((string) $job->getPrompt());
                if ('' !== $prompt) {
                    $message->setMeta('media_prompt', $prompt);
                }
                $this->attachGeneratedFile($job, $message);
            }
        }

        // Bill the user for a successful render (no-op for non-completed states;
        // idempotent). Detached jobs never ran the inline billing path, so this
        // is where async media usage is recorded (Sprint E, #1146).
        $chargedCost = $this->chargedCost($job);

        // Usage taximeter: persist the billed render in the message's
        // ai_usage_extra meta so the "models used" session list includes the
        // media model after the async completion — live (via the client's
        // post-completion reconcile) and after a reload. When billing already
        // happened on an earlier sync (e.g. while the job was still bound to
        // the IN message), the recorder returns null and the charged cost is
        // read from the stash it left on the job options.
        if (MediaJob::STATUS_COMPLETED === $job->getStatus() && null !== $chargedCost) {
            $this->appendUsageExtraMeta($message, $job, $chargedCost);
        }

        $this->em->flush();

        $this->logger->info('MediaJobMessageSync: updated message meta for terminal job', [
            'job_key' => $job->getJobKey(),
            'message_id' => $messageId,
            'state' => $status['state'],
        ]);

        // Push the terminal state to the owner so the banner resolves instantly
        // (best-effort; the persisted state above + the client poll are the
        // fallback if realtime is disabled/unreachable).
        $this->realtimeNotifier->publishUpdate($job);

        $this->events->dispatch(new MediaJobTerminalEvent($job, $messageId));
    }

    /**
     * The answer's text once the job ended: the error, the stored file with
     * any note about where it could not be saved, or, when it was cancelled
     * and nothing was made, no note about saving it.
     */
    private function writeEndText(MediaJob $job, \App\Entity\Message $message): void
    {
        $note = $job->getOptions()[MediaJob::OPT_FOLDER_NOTE] ?? null;
        $note = is_string($note) && '' !== $note ? $note : null;
        if (MediaJob::STATUS_FAILED === $job->getStatus() || MediaJob::STATUS_TIMED_OUT === $job->getStatus()) {
            $errorText = $this->publicError($job);
            if (null !== $errorText && '' !== trim($errorText)) {
                $message->setText($errorText);
            }
        } elseif (MediaJob::STATUS_CANCELLED === $job->getStatus() && null !== $note) {
            $message->setText(GeneratedMediaTextRenderer::generatingMarker($job->getType()));
        } elseif (MediaJob::STATUS_COMPLETED === $job->getStatus()) {
            $message->setText(GeneratedMediaTextRenderer::storageMarker($job->getType()).(null !== $note ? "\n\n".$note : ''));
        }
    }

    /**
     * The user-facing sentence stays on the job error. The reason drives the
     * red notice; the raw dump is message meta and is returned only to admins.
     * A multitask node keeps that dump off the assembled reply and on the card.
     */
    private function publicError(MediaJob $job): ?string
    {
        $error = $job->getError();
        if (null === $error || '' === $error) {
            return $error;
        }

        return StoredAdminDiagnostics::userText($error);
    }

    private function persistFailureNotice(\App\Entity\Message $message, MediaJob $job): void
    {
        if (MediaJob::STATUS_FAILED !== $job->getStatus() && MediaJob::STATUS_TIMED_OUT !== $job->getStatus()) {
            return;
        }

        $reason = $job->getOptions()[MediaJob::OPT_ERROR_REASON] ?? null;
        if (!is_string($reason) || null === ChatFailureReason::tryFrom($reason)) {
            $reason = MediaJob::STATUS_TIMED_OUT === $job->getStatus()
                ? ChatFailureReason::Timeout->value
                : ChatFailureReason::Unknown->value;
        }

        $debug = $job->getOptions()[MediaJob::OPT_ERROR_DEBUG] ?? null;
        $debug = is_string($debug) && '' !== $debug ? $debug : null;
        if (null === $debug) {
            $stored = $job->getError();
            if (is_string($stored) && '' !== $stored) {
                $debug = StoredAdminDiagnostics::split($stored)['debug'];
            }
        }
        $nodeId = $job->getNodeId();
        if (null !== $nodeId && '' !== $nodeId) {
            if (null !== $debug) {
                $this->rememberNodeDebug($message, $nodeId, $debug);
            }

            return;
        }

        $message->setMeta('error_reason', $reason);
        if (null !== $debug) {
            $message->setMeta('error_debug', $debug);
        }
    }

    private function rememberNodeDebug(\App\Entity\Message $message, string $nodeId, string $debug): void
    {
        $raw = $message->getMeta('node_error_debug');
        $map = is_string($raw) && '' !== $raw ? json_decode($raw, true) : [];
        if (!is_array($map)) {
            $map = [];
        }
        $map[$nodeId] = $debug;
        $message->setMeta(
            'node_error_debug',
            (string) json_encode($map, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Append the completed render to the message's `ai_usage_extra` meta (the
     * taximeter's per-turn auxiliary usage list). Idempotent per job key so a
     * retried sync never duplicates the entry.
     */
    private function appendUsageExtraMeta(\App\Entity\Message $message, MediaJob $job, string $chargedCost): void
    {
        $raw = $message->getMeta('ai_usage_extra');
        $entries = null !== $raw && '' !== $raw ? json_decode($raw, true) : [];
        if (!is_array($entries)) {
            $entries = [];
        }

        foreach ($entries as $entry) {
            if (is_array($entry) && ($entry['jobId'] ?? null) === $job->getJobKey()) {
                return;
            }
        }

        $entries[] = self::usageRow($job, $chargedCost);

        $message->setMeta('ai_usage_extra', (string) json_encode($entries));
    }

    /**
     * Card is the DAG media surface. Replace the body only when it is still a
     * placeholder (generating token / degraded fallback / empty) — never a
     * composed answer that already mentions the image.
     */
    private function syncMultitaskNodeJob(MediaJob $job, \App\Entity\Message $message, string $state): void
    {
        $this->syncTaskPlanCard($job, $message, $state);
        if (MediaJob::STATUS_COMPLETED === $job->getStatus()) {
            $this->attachGeneratedFile($job, $message);
            $this->replacePlaceholderReply(
                $message,
                GeneratedMediaTextRenderer::storageMarker($job->getType()),
                $job,
            );

            return;
        }
        if (in_array($job->getStatus(), [
            MediaJob::STATUS_FAILED,
            MediaJob::STATUS_TIMED_OUT,
            MediaJob::STATUS_CANCELLED,
        ], true)) {
            $this->replacePlaceholderReply($message, '', $job);
        }
    }

    private function replacePlaceholderReply(\App\Entity\Message $message, string $replacement, MediaJob $job): void
    {
        if (!PlaceholderReply::isPlaceholder($message->getText())) {
            return;
        }
        $message->setText($replacement);
        if ('' === $replacement) {
            return;
        }
        $prompt = trim((string) $job->getPrompt());
        if ('' !== $prompt) {
            $message->setMeta('media_prompt', $prompt);
        }
    }

    /**
     * Patch the terminal outcome of an async media node into the OUT message's
     * persisted `task_plan` render meta and the BMESSAGE_TASKS row (#1239).
     *
     * The DAG turn persisted the card as 'running' (the job outlives the
     * request); without this heal a reload keeps showing the skeleton/spinner
     * even though the render finished. The card is matched by nodeId — the
     * plan validator guarantees node ids are unique within a plan.
     */
    private function syncTaskPlanCard(MediaJob $job, \App\Entity\Message $message, string $state): void
    {
        $jobResult = $job->getResult();
        $file = is_array($jobResult['file'] ?? null) ? $jobResult['file'] : null;
        $fileUrl = null !== $file && is_string($file['url'] ?? null) && '' !== $file['url']
            ? $file['url']
            : null;
        $fileType = null !== $file && is_string($file['type'] ?? null) && '' !== $file['type']
            ? $file['type']
            : $job->getType();
        $this->taskPlanStore->updateStatusByJobKey($job->getJobKey(), $state, [
            'url' => $fileUrl,
            'type' => $fileType,
            'error' => $this->publicError($job),
        ]);

        $raw = $message->getMeta('task_plan');
        if (null === $raw || '' === $raw) {
            return;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_array($decoded['cards'] ?? null)) {
            return;
        }

        $patched = false;
        foreach ($decoded['cards'] as &$card) {
            if (!is_array($card) || ($card['nodeId'] ?? null) !== $job->getNodeId()) {
                continue;
            }
            $card['state'] = $state;
            $publicError = $this->publicError($job);
            if (null !== $publicError && '' !== $publicError) {
                $card['error'] = $publicError;
            }
            if (null !== $fileUrl) {
                // Stored as the public upload URL — the frontend mapper's
                // buildUploadUrl() passes that form through unchanged.
                $card['url'] = $fileUrl;
                $card['type'] = $fileType;
            }
            $patched = true;
            break;
        }
        unset($card);

        if (!$patched) {
            return;
        }

        $message->setMeta(
            'task_plan',
            (string) json_encode($decoded, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)
        );

        $this->logger->info('MediaJobMessageSync: healed task card for terminal node job', [
            'job_key' => $job->getJobKey(),
            'message_id' => $message->getId(),
            'node_id' => $job->getNodeId(),
            'state' => $state,
        ]);
    }

    /**
     * Register the file the worker wrote during finalize as a `File` entity and
     * link it to the message. Without this, a reload would still show an empty
     * bubble: the live poll picks up `result.file.url` and adds the part on the
     * client, but that part is lost on refresh because nothing connects it to
     * the message row in the DB.
     */
    /**
     * A job a chat run started: its file joins the run's message, the job is
     * billed, and the run hears of it through the terminal event. The
     * message's text belongs to the run and is left alone; a message of
     * another account or chat takes nothing.
     */
    /**
     * Bills a finished render once and returns what it cost: from this
     * recording, or from the stash an earlier sync left on the job.
     */
    private function chargedCost(MediaJob $job): ?string
    {
        $recorded = $this->usageRecorder->record($job);
        $stashed = $job->getOptions()['_usage_charged_cost'] ?? null;

        return $recorded->chargedCost ?? (is_string($stashed) ? $stashed : null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function usageRow(MediaJob $job, string $chargedCost): array
    {
        $provider = strtolower(trim($job->getProvider()));
        $model = trim((string) $job->getModel());
        if ('' !== $provider && '' !== $model) {
            $modelKey = $provider.':'.$model;
        } else {
            $modelKey = '' !== $model ? $model : ('' !== $provider ? $provider : 'unknown');
        }

        return [
            'promptTokens' => 0,
            'completionTokens' => 0,
            'totalTokens' => 0,
            'cost' => $chargedCost,
            'modelKey' => $modelKey,
            'kind' => strtoupper($job->getType()),
            'jobId' => $job->getJobKey(),
        ];
    }

    private function settleForRun(MediaJob $job): void
    {
        $run = $job->chatRun();
        if (null !== $run && $run['incognito']) {
            if (MediaJob::STATUS_COMPLETED === $job->getStatus()) {
                $this->keepForIncognito($job);
            }
            $this->usageRecorder->record($job);
            $this->em->flush();
            $this->events->dispatch(new MediaJobTerminalEvent($job, 0));

            return;
        }
        $message = null === $run ? null : $this->messageRepository->find($run['message']);
        $ours = null !== $message && $message->getUserId() === $job->getUserId() && $message->getChatId() === $job->getChatId();
        if ($ours && MediaJob::STATUS_COMPLETED === $job->getStatus()) {
            $this->attachFile($job, $message);
        }
        $chargedCost = $this->chargedCost($job);
        if ($ours && MediaJob::STATUS_COMPLETED === $job->getStatus() && null !== $chargedCost) {
            // A row of its own: the run or the stream may write the answer's other rows at the same time.
            $owner = 'job:'.$job->getJobKey();
            if (!TurnUsageRows::has($message, $owner)) {
                TurnUsageRows::put($message, $owner, self::usageRow($job, $chargedCost));
            }
        }
        $this->em->flush();
        $this->events->dispatch(new MediaJobTerminalEvent($job, $ours ? (int) $message->getId() : 0));
    }

    /**
     * The file of an incognito run's job joins no message: it stays
     * ephemeral and runs out like the session, unless the run takes it into
     * the session and keeps it alive.
     */
    private function keepForIncognito(MediaJob $job): void
    {
        $relativePath = self::relativePath($job);
        if (null === $relativePath) {
            return;
        }
        $file = $this->fileRegistrar->register($job->getUserId(), $relativePath, $job->getType(), provider: self::provider($job), ephemeral: true, fileText: self::spokenText($job), model: self::model($job));
        if (null === $file) {
            return;
        }
        $file->setEphemeral(true);
        $file->setExpiresAt(time() + IncognitoSessions::LIFETIME_SECONDS);
        if (MediaJob::TYPE_VIDEO === $job->getType() && null === $file->getThumbPath()) {
            $thumbnailPath = $this->thumbnailService->generateThumbnail($relativePath);
            if (null !== $thumbnailPath) {
                $file->setThumbPath($thumbnailPath);
            }
        }
    }

    private function attachGeneratedFile(MediaJob $job, \App\Entity\Message $message): void
    {
        $relativePath = $this->attachFile($job, $message);
        if (null === $relativePath) {
            return;
        }

        // Mirror the synchronous media path (StreamController) by also setting
        // the legacy file columns. The history formatter exposes generated
        // media through the `file` field (BFILE/BFILEPATH/BFILETYPE), and the
        // frontend mapper builds the video/image/audio part from that field —
        // NOT from the `files[]` relation (which it only renders for audio).
        // Setting these makes a page reload show the video through the exact
        // same proven path as a normally-generated clip.
        $message->setFile(1);
        $message->setFilePath($relativePath);
        $message->setFileType($job->getType());
    }

    /**
     * Registers the job's file and adds it to the message, with a poster for
     * a video. Returns the file's path inside the upload directory, or null
     * when there was nothing to add.
     */
    private function attachFile(MediaJob $job, \App\Entity\Message $message): ?string
    {
        $relativePath = self::relativePath($job);
        if (null === $relativePath) {
            return null;
        }

        // Idempotency: if the message already has a generated file at this
        // path, we're done — avoids creating a duplicate File row on a retried
        // sync (e.g. the reaper firing on a job the worker already completed).
        foreach ($message->getFiles() as $existing) {
            if ($existing->getFilePath() === $relativePath) {
                return null;
            }
        }

        // #1251: async TTS stores a GENERIC BFILETYPE ('audio') and, without the
        // spoken script, a later "what was said?" follow-up / knowledge-base add
        // falls through to Whisper/Tika and records the MP3 duration instead of
        // the text. The synchronous MediaGenerationHandler path already persists
        // the prompt as BFILETEXT; mirror that here for the detached job path so
        // both channels behave the same. Only audio carries usable source text.
        $file = $this->fileRegistrar->register(
            $job->getUserId(),
            $relativePath,
            $job->getType(),
            $message->getId(),
            self::provider($job),
            fileText: self::spokenText($job),
            model: self::model($job),
        );
        if (null === $file) {
            $this->logger->warning('MediaJobMessageSync: failed to register generated file', [
                'job_key' => $job->getJobKey(),
                'message_id' => $message->getId(),
                'path' => $relativePath,
            ]);

            return null;
        }

        $message->addFile($file);

        // Video poster: generate the ffmpeg frame and persist it on the file row
        // so the Generated grid can serve it via GET /api/v1/files/{id}/thumb
        // (#1499). The inline MediaGenerationHandler path already does this; the
        // detached worker path must mirror it or async-generated videos (the
        // common case for video) never get a poster. Best-effort — a missing
        // poster degrades gracefully to a type icon in the grid. The flush at the
        // end of syncTerminalState() persists BTHUMBPATH.
        if (MediaJob::TYPE_VIDEO === $job->getType() && null === $file->getThumbPath()) {
            $thumbnailPath = $this->thumbnailService->generateThumbnail($relativePath);
            if (null !== $thumbnailPath) {
                $file->setThumbPath($thumbnailPath);
            }
        }

        return $relativePath;
    }

    /**
     * The provider that made the job's file: what the worker reports it ran,
     * else what the job asked for; null when neither is known.
     */
    private static function provider(MediaJob $job): ?string
    {
        return self::known($job->getResult()['provider'] ?? null) ?? self::known($job->getProvider());
    }

    /**
     * The model that made the job's file, named as the inline path names it,
     * so Files says who made it and the AI mark signs with it, not with "model".
     */
    private static function model(MediaJob $job): ?string
    {
        $name = self::known($job->getResult()['model'] ?? null) ?? self::known($job->getModel());

        return self::known(ContentCredentialsMark::modelLabel(self::provider($job), $name));
    }

    /** A name the job really knows; the job default "unknown" is none. */
    private static function known(mixed $name): ?string
    {
        $name = \is_string($name) ? trim($name) : '';

        return '' === $name || 'unknown' === strtolower($name) ? null : $name;
    }

    /**
     * The worker stores the URL as `/api/v1/files/uploads/<relative_path>`;
     * the part after the route prefix is the path inside the upload directory.
     */
    private static function relativePath(MediaJob $job): ?string
    {
        $result = $job->getResult();
        $url = is_array($result['file'] ?? null) ? (string) ($result['file']['url'] ?? '') : '';
        $prefix = '/api/v1/files/uploads/';
        if ('' === $url || !str_starts_with($url, $prefix)) {
            return null;
        }

        return substr($url, strlen($prefix));
    }

    /** The spoken script of a speech job; other media carry no source text. */
    private static function spokenText(MediaJob $job): ?string
    {
        if (MediaJob::TYPE_AUDIO !== $job->getType()) {
            return null;
        }
        $prompt = $job->getPrompt();

        return null !== $prompt && '' !== trim($prompt) ? $prompt : null;
    }
}
