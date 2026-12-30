<?php

declare(strict_types=1);

namespace App\AI\Provider;

use App\AI\Catalog\Attribute\AsAiProvider;
use App\AI\Catalog\DescribesProviderInterface;
use App\AI\Catalog\ProviderBranding;
use App\AI\Catalog\ProviderCapability;
use App\AI\Catalog\ProviderDescriptor;
use App\AI\Catalog\ProviderDialects;
use App\AI\Catalog\ProviderEndpoint;
use App\AI\Catalog\ProviderKeyPresentation;
use App\AI\Catalog\ProviderKeySpec;
use App\AI\Catalog\ProviderKeyValidation;
use App\AI\Catalog\ProviderPricing;
use App\AI\Credential\ProviderKeyStore;
use App\AI\Exception\ProviderCancelledException;
use App\AI\Exception\ProviderException;
use App\AI\Interface\SupportsAsyncVideo;
use App\AI\Interface\SupportsInlineReferenceImage;
use App\AI\Provider\Concerns\PutsTimeLimitBack;
use App\AI\Provider\Loopling\LooplingApi;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * loopling: text-to-video and image-to-video with several video models
 * behind one key, at https://loopling.ai/v1.
 *
 * What differs from the other video providers:
 *   - A render is submitted under an `Idempotency-Key`. A media job passes
 *     its own key (`job_key`), so a job that a worker submits twice still
 *     starts and pays for one render ({@see LooplingApi::submit()}).
 *   - A render names the latest moment it can end (`deadline_at`). The wait
 *     follows it instead of a fixed limit, for six hours at most
 *     ({@see SupportsAsyncVideo::MAX_WAIT_SECONDS}).
 *   - The finished render names what it was charged. That amount is billed,
 *     the catalog price is the estimate.
 *   - A local first frame is uploaded and named by its file id.
 *
 * Each request carries `metadata.client = synaplan` and nothing about the
 * person who asked.
 *
 * @see https://loopling.ai/developers
 */
#[AsAiProvider]
final class LooplingProvider implements DescribesProviderInterface, SupportsAsyncVideo, SupportsInlineReferenceImage
{
    use PutsTimeLimitBack;

    public const PROVIDER_NAME = 'loopling';

    private const ENV_VAR = 'LOOPLING_API_KEY';
    private const CONSOLE_URL = 'https://loopling.ai/developers/keys';
    private const DEFAULT_VIDEO_MODEL = 'happywan';

    private const DEFAULT_DURATION = 8;
    private const DEFAULT_RESOLUTION = '720p';
    private const DEFAULT_ESTIMATED_SECONDS = 180;

    /** `deadline_at` can move later, so the wait ends a minute after it. */
    private const DEADLINE_GRACE_SECONDS = 60;
    /** Only until an answer names a deadline. */
    private const FALLBACK_DEADLINE_SECONDS = 3600;

    /** The API asks for a tenth of its estimate between two status requests, 5 seconds at least. */
    private const POLL_AFTER_MIN_SECONDS = 5;
    private const POLL_AFTER_MAX_SECONDS = 15;

    private const TIMEOUT_DOWNLOAD_SECONDS = 120;

    private const MAX_IMAGE_BYTES = 20 * 1024 * 1024;
    private const IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/heic', 'image/heif'];

    private readonly LooplingApi $api;
    private readonly FinishedVideoDownload $download;

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly ?string $apiKey = null,
        private readonly string $uploadDir = '/var/www/backend/var/uploads',
        private readonly ?ProviderKeyStore $keyStore = null,
        private readonly ClockInterface $clock = new Clock(),
    ) {
        $this->api = new LooplingApi($httpClient);
        $this->download = new FinishedVideoDownload($httpClient, $clock);
    }

    public static function descriptor(): ProviderDescriptor
    {
        return new ProviderDescriptor(
            name: self::PROVIDER_NAME,
            displayName: 'loopling',
            capabilities: [ProviderCapability::VideoGeneration],
            endpoints: [ProviderEndpoint::api(LooplingApi::BASE_URL)],
            key: ProviderKeySpec::platform(
                envVar: self::ENV_VAR,
                consoleUrl: self::CONSOLE_URL,
                // The model list is public and answers any key; the account read does not.
                validation: ProviderKeyValidation::bearer(LooplingApi::BASE_URL.'/me'),
                listOrder: 21,
                servesChat: false,
                fieldDescription: 'loopling API key — text-to-video and image-to-video (HappyWan, Seedance, PixVerse)',
                configSection: ProviderKeyPresentation::SECTION_MEDIA,
                configOrder: 3,
            ),
            dialects: new ProviderDialects(),
            defaults: null,
            pricing: ProviderPricing::none(),
            liveVoiceSessions: null,
            branding: new ProviderBranding(icon: 'mdi:movie-open-outline', helpKey: self::PROVIDER_NAME),
        );
    }

    // ==================== METADATA ====================

    public function getName(): string
    {
        return self::PROVIDER_NAME;
    }

    public function getDisplayName(): string
    {
        return 'loopling';
    }

    public function getDescription(): string
    {
        return 'Text-to-video and image-to-video with several video models';
    }

    public function getCapabilities(): array
    {
        return ['video_generation'];
    }

    public function getDefaultModels(): array
    {
        return ['video_generation' => self::DEFAULT_VIDEO_MODEL];
    }

    public function getStatus(): array
    {
        return $this->isAvailable()
            ? ['healthy' => true]
            : ['healthy' => false, 'error' => 'API key not configured'];
    }

    public function isAvailable(): bool
    {
        return null !== $this->resolveApiKey();
    }

    public function getRequiredEnvVars(): array
    {
        return [
            self::ENV_VAR => [
                'required' => true,
                'hint' => 'Get your API key from '.self::CONSOLE_URL,
            ],
        ];
    }

    // ==================== VIDEO ====================

    /**
     * Submit a render and wait for it. Used where a render stays in the
     * request (an incognito turn) or in a saved task; a chat turn goes
     * through {@see startVideoOperation()} and the media job.
     *
     * @param array<string, mixed> $options
     *
     * @return list<array{url: string, duration: int, resolution: string, provider_cost?: float}>
     */
    public function generateVideo(string $prompt, array $options = []): array
    {
        $operation = $this->startVideoOperation($prompt, $options);
        $handle = $this->decodeOperation($operation['operationName']);
        $progressCallback = is_callable($options['progress_callback'] ?? null) ? $options['progress_callback'] : null;
        $cancelCheck = is_callable($options['cancel_check'] ?? null) ? $options['cancel_check'] : null;

        return $this->putTimeLimitBackAfter(function () use ($operation, $handle, $options, $progressCallback, $cancelCheck): array {
            $deadline = $operation['deadline_at'];
            $wait = $operation['poll_after_seconds'];

            for ($attempt = 1; $this->now() < $deadline; ++$attempt) {
                // A render takes minutes and max_execution_time is wall-clock
                // under FrankenPHP, so every round gets a short budget of its own.
                $this->extendExecutionTime($wait + 60);

                if (null !== $cancelCheck && $cancelCheck()) {
                    $this->cancelVideoOperation($operation['operationName'], $options);

                    throw new ProviderCancelledException('loopling video generation cancelled', self::PROVIDER_NAME, ['generation_id' => $handle['id']]);
                }

                // Two status requests stay a whole pause apart, and the last one
                // is at the deadline: a pause that would leave less than another
                // one before the deadline runs up to it instead.
                $left = $deadline - $this->now();
                $this->pause($left < 2 * $wait ? max(0, $left) : $wait);
                if ($this->now() > $deadline) {
                    // The cancel check came back late. No status request starts after the deadline.
                    break;
                }
                $result = $this->pollVideoOperationOnce($operation['operationName'], $options);
                $deadline = max($deadline, $result['deadline_at'] ?? 0);

                if (null !== $progressCallback) {
                    $progressCallback([
                        'status' => $result['status'],
                        'attempt' => $attempt,
                        'elapsed_seconds' => $this->now() - $handle['started_at'],
                        'percent' => $result['percent'],
                        'request_id' => $handle['id'],
                    ]);
                }

                if (!$result['done']) {
                    continue;
                }
                if (null === $result['videoUri']) {
                    throw new ProviderException('loopling: '.($result['error'] ?? 'no video returned'), self::PROVIDER_NAME, ['generation_id' => $handle['id']]);
                }

                $video = ['url' => $result['videoUri'], 'duration' => $handle['duration'], 'resolution' => $handle['resolution']];

                return [isset($result['provider_cost']) ? $video + ['provider_cost' => $result['provider_cost']] : $video];
            }

            throw new ProviderException(sprintf('loopling video generation timed out after %d seconds', $this->now() - $handle['started_at']), self::PROVIDER_NAME, ['generation_id' => $handle['id']]);
        });
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{operationName: string, model: string, duration: int, resolution: string, deadline_at: int, poll_after_seconds: int}
     */
    public function startVideoOperation(string $prompt, array $options = []): array
    {
        $key = $this->requireApiKey();
        $modelConfig = is_array($options['modelConfig'] ?? null) ? $options['modelConfig'] : [];
        $resolution = $this->resolution($options, $modelConfig);
        $body = $this->requestBody($key, $prompt, $resolution, $options, $modelConfig);
        $idempotencyKey = $this->idempotencyKey($options);

        // Logged before the request: if no answer comes back, this key is the
        // only name the render has.
        $this->logger->info('loopling: submitting a video', [
            'model' => $body['model'],
            'duration' => $body['duration'],
            'resolution' => $body['resolution'],
            'has_first_frame' => isset($body['first_frame_url']),
            'idempotency_key' => $idempotencyKey,
        ]);

        $generation = $this->api->submit($key, $body, $idempotencyKey, fn () => $this->pause(self::POLL_AFTER_MIN_SECONDS));
        $estimate = $generation['estimated_seconds'] ?? null;
        $estimate = is_numeric($estimate) && $estimate > 0 ? (int) $estimate : self::DEFAULT_ESTIMATED_SECONDS;
        $startedAt = $this->now();

        return [
            'operationName' => json_encode([
                'id' => $generation['id'],
                'duration' => $body['duration'],
                'resolution' => $resolution,
                'started_at' => $startedAt,
                'estimated_seconds' => $estimate,
            ], \JSON_THROW_ON_ERROR),
            'model' => $body['model'],
            'duration' => $body['duration'],
            'resolution' => $resolution,
            'deadline_at' => $this->deadlineOf($generation, $startedAt) ?? $startedAt + self::FALLBACK_DEADLINE_SECONDS,
            'poll_after_seconds' => $this->pollAfter($estimate),
        ];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{done: bool, videoUri: ?string, error: ?string, status: string, percent: ?int, deadline_at?: int, poll_after_seconds?: int, provider_cost?: float}
     */
    public function pollVideoOperationOnce(string $operationName, array $options = []): array
    {
        $handle = $this->decodeOperation($operationName);
        $generation = $this->api->generation($this->requireApiKey(), $handle['id']);
        if (null === $generation) {
            // The render goes on without us, so this is not a failure. The
            // deadline ends the wait if no answer ever comes.
            $this->logger->warning('loopling: a status request was not answered', ['generation_id' => $handle['id']]);

            return ['done' => false, 'videoUri' => null, 'error' => null, 'status' => 'running', 'percent' => null];
        }
        $status = (string) $generation['status'];

        if ('succeeded' === $status) {
            $url = $generation['video']['url'] ?? null;
            $hasUrl = is_string($url) && '' !== $url;
            $result = [
                'done' => true,
                'videoUri' => $hasUrl ? $url : null,
                'error' => $hasUrl ? null : 'the finished video has no download address',
                'status' => $status,
                'percent' => 100,
            ];
            $charged = $generation['usd_payg_charged'] ?? null;

            return is_int($charged) || is_float($charged) ? $result + ['provider_cost' => (float) $charged] : $result;
        }

        if (in_array($status, ['failed', 'cancelled'], true)) {
            $failure = LooplingApi::failure(is_array($generation['error'] ?? null)
                ? $generation['error']
                : ['message' => sprintf('The video was %s.', $status)]);
            if (isset($failure->getContext()['block_reason'])) {
                throw $failure;
            }

            return ['done' => true, 'videoUri' => null, 'error' => $failure->getMessage(), 'status' => $status, 'percent' => null];
        }

        $result = [
            'done' => false,
            'videoUri' => null,
            'error' => null,
            'status' => $status,
            'percent' => $this->percent($generation['progress'] ?? null, $handle),
            'poll_after_seconds' => $this->pollAfter($handle['estimated_seconds']),
        ];
        $deadline = $this->deadlineOf($generation, $handle['started_at']);

        return null !== $deadline ? $result + ['deadline_at' => $deadline] : $result;
    }

    /**
     * The result is a signed link, so it is read without the key.
     *
     * @param array<string, mixed> $options
     */
    public function downloadVideoRaw(string $videoUri, array $options = []): string
    {
        return $this->download->fetch($videoUri, self::PROVIDER_NAME, 'loopling', self::TIMEOUT_DOWNLOAD_SECONDS);
    }

    /**
     * Works until the model has started on the render. After that the render
     * runs to its end and is charged, so the log says which of the two it was.
     *
     * @param array<string, mixed> $options
     */
    public function cancelVideoOperation(string $operationName, array $options = []): void
    {
        try {
            $id = $this->decodeOperation($operationName)['id'];
            $status = $this->api->cancel($this->requireApiKey(), $id);
        } catch (ProviderException $e) {
            $this->logger->warning('loopling: cancel request failed', ['error' => $e->getMessage()]);

            return;
        }

        $this->logger->info(200 === $status
            ? 'loopling: the video was cancelled and is not charged'
            : 'loopling: the video was not cancelled; it is charged if it finishes', ['generation_id' => $id, 'status' => $status]);
    }

    // ==================== HELPERS: REQUEST ====================

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $modelConfig
     *
     * @return array{model: string, prompt: string, duration: int, resolution: string, metadata: array{client: string}, first_frame_url?: string, aspect_ratio?: string}
     */
    private function requestBody(#[\SensitiveParameter] string $key, string $prompt, string $resolution, array $options, array $modelConfig): array
    {
        $model = $options['model'] ?? null;
        $body = [
            'model' => is_string($model) && '' !== trim($model) ? trim($model) : self::DEFAULT_VIDEO_MODEL,
            'prompt' => $prompt,
            // Always sent: not every model has a default length.
            'duration' => $this->duration($options, $modelConfig),
            // The catalog writes 4K, the API 4k.
            'resolution' => strtolower($resolution),
            'metadata' => ['client' => 'synaplan'],
        ];

        $firstFrame = $this->firstFrame($key, $options);
        if (null !== $firstFrame) {
            // The frame sets the shape. The caller's 16:9 default would crop it.
            return $body + ['first_frame_url' => $firstFrame];
        }

        $aspectRatio = $options['aspect_ratio'] ?? null;

        return is_string($aspectRatio) && '' !== $aspectRatio ? $body + ['aspect_ratio' => $aspectRatio] : $body;
    }

    /**
     * A web address goes to the API as it is. A local upload is sent there
     * first, so no public link to it is needed.
     *
     * @param array<string, mixed> $options
     */
    private function firstFrame(#[\SensitiveParameter] string $key, array $options): ?string
    {
        $image = $options['image_url'] ?? null;
        if (!is_string($image) || '' === $image) {
            $image = is_array($options['images'] ?? null) ? reset($options['images']) : null;
        }
        if (!is_string($image) || '' === $image) {
            return null;
        }
        if (str_starts_with($image, 'https://') || str_starts_with($image, 'http://')) {
            return $image;
        }

        $path = str_starts_with($image, '/') ? $image : $this->uploadDir.'/'.$image;
        if (!is_file($path)) {
            throw new ProviderException('The first frame was not found on the server.', self::PROVIDER_NAME);
        }
        if ((int) filesize($path) > self::MAX_IMAGE_BYTES) {
            throw new ProviderException(sprintf('The first frame is larger than %d MiB.', self::MAX_IMAGE_BYTES / 1024 / 1024), self::PROVIDER_NAME);
        }

        $mimeType = mime_content_type($path) ?: '';
        if (!in_array($mimeType, self::IMAGE_MIME_TYPES, true)) {
            throw new ProviderException(sprintf('loopling does not take a first frame of type %s.', $mimeType), self::PROVIDER_NAME);
        }

        return $this->api->uploadImage($key, $path, $mimeType);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $modelConfig
     */
    private function duration(array $options, array $modelConfig): int
    {
        $wanted = $options['duration'] ?? null;
        $seconds = (int) (is_numeric($wanted) ? $wanted : $modelConfig['default_duration'] ?? self::DEFAULT_DURATION);
        if (is_numeric($modelConfig['max_duration'] ?? null)) {
            $seconds = min($seconds, (int) $modelConfig['max_duration']);
        }

        return max($seconds, (int) ($modelConfig['min_duration'] ?? 1));
    }

    /**
     * Only a resolution the catalog row prices is requested, so a clip is
     * never estimated at another resolution's rate.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $modelConfig
     */
    private function resolution(array $options, array $modelConfig): string
    {
        $prices = $modelConfig['resolution_prices'] ?? null;
        $priced = is_array($prices) ? array_map(strval(...), array_keys($prices)) : [];
        $default = is_string($modelConfig['default_resolution'] ?? null) ? $modelConfig['default_resolution'] : self::DEFAULT_RESOLUTION;
        $wanted = $options['resolution'] ?? null;

        return is_string($wanted) && in_array($wanted, $priced, true) ? $wanted : $default;
    }

    /**
     * The media job's own key when there is one: it is stored before the
     * submit, so a job that is submitted again asks for the same render.
     *
     * @param array<string, mixed> $options
     */
    private function idempotencyKey(array $options): string
    {
        $jobKey = $options[self::OPT_JOB_KEY] ?? null;

        return is_string($jobKey) && 1 === preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $jobKey) ? $jobKey : bin2hex(random_bytes(16));
    }

    // ==================== HELPERS: STATE ====================

    /**
     * @return array{id: string, duration: int, resolution: string, started_at: int, estimated_seconds: int}
     */
    private function decodeOperation(string $operationName): array
    {
        $handle = json_decode($operationName, true);
        if (!is_array($handle) || !is_string($handle['id'] ?? null) || '' === $handle['id']) {
            throw new ProviderException('Invalid loopling video operation handle', self::PROVIDER_NAME);
        }

        return [
            'id' => $handle['id'],
            'duration' => (int) ($handle['duration'] ?? self::DEFAULT_DURATION),
            'resolution' => (string) ($handle['resolution'] ?? self::DEFAULT_RESOLUTION),
            'started_at' => (int) ($handle['started_at'] ?? $this->now()),
            'estimated_seconds' => max(1, (int) ($handle['estimated_seconds'] ?? self::DEFAULT_ESTIMATED_SECONDS)),
        ];
    }

    /**
     * The progress the API reports, else the share of its own estimate that
     * has passed.
     *
     * @param array{started_at: int, estimated_seconds: int, ...} $handle
     */
    private function percent(mixed $reported, array $handle): int
    {
        if (is_int($reported) || is_float($reported)) {
            return max(0, min(99, (int) $reported));
        }

        return max(1, min(95, intdiv(($this->now() - $handle['started_at']) * 100, $handle['estimated_seconds'])));
    }

    private function pollAfter(int $estimatedSeconds): int
    {
        return max(self::POLL_AFTER_MIN_SECONDS, min(self::POLL_AFTER_MAX_SECONDS, intdiv($estimatedSeconds, 10)));
    }

    /**
     * When to stop waiting, or null when the answer names no deadline. Never
     * later than {@see SupportsAsyncVideo::MAX_WAIT_SECONDS} after the submit,
     * so a deadline that keeps moving cannot hold a request or a worker for
     * good.
     *
     * @param array<string, mixed> $generation
     */
    private function deadlineOf(array $generation, int $startedAt): ?int
    {
        $deadline = is_string($generation['deadline_at'] ?? null) ? strtotime($generation['deadline_at']) : false;

        return false !== $deadline ? min($deadline + self::DEADLINE_GRACE_SECONDS, $startedAt + self::MAX_WAIT_SECONDS) : null;
    }

    private function resolveApiKey(): ?string
    {
        $key = null !== $this->apiKey && '' !== $this->apiKey ? $this->apiKey : $this->keyStore?->getKey(self::PROVIDER_NAME);

        return null !== $key && '' !== $key ? $key : null;
    }

    private function requireApiKey(): string
    {
        return $this->resolveApiKey() ?? throw ProviderException::missingApiKey(self::PROVIDER_NAME, self::ENV_VAR);
    }

    private function pause(int $seconds): void
    {
        $this->clock->sleep($seconds);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function extendExecutionTime(int $seconds): void
    {
        if (\function_exists('set_time_limit')) {
            set_time_limit(max(30, $seconds));
        }
    }
}
