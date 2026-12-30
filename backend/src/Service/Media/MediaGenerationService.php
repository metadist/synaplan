<?php

declare(strict_types=1);

namespace App\Service\Media;

use App\AI\Exception\ProviderException;
use App\AI\Service\AiFacade;
use App\Entity\File;
use App\Entity\Model;
use App\Entity\User;
use App\Model\ImageFrame;
use App\Model\ProviderReportedCost;
use App\Service\Egress\HttpBytes;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\NoModelAvailableException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\File\FileHelper;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Message\Capability\SystemCapabilityRegistry;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\SpendAdmission;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class MediaGenerationService implements MediaGenerationServiceInterface
{
    /** The same cap as POST /v1/images/generations. */
    public const MAX_PROMPT_CHARS = 32_000;

    private const CURL_TIMEOUT_SECONDS = 60;
    private const DEFAULT_IMAGE_SIZE = '1024x1024';
    private const DEFAULT_VIDEO_DURATION = 8;
    private const DEFAULT_VIDEO_ASPECT_RATIO = '16:9';
    /**
     * Fallback resolution when neither caller nor model JSON specifies one.
     *
     * 1080p is the product-wide default: it matches what most users expect
     * when they say "make a video" without naming a resolution, and on Veo
     * 3.1 Standard it is priced identically to 720p ($0.40/sec) so the
     * default carries no extra cost for that flagship tier.
     */
    private const DEFAULT_VIDEO_RESOLUTION_FALLBACK = '1080p';

    /**
     * Globally supported video resolutions. Mirrors the public OpenAPI enum on
     * /api/v1/media/generate and /api/v1/media/video/start. Used as the
     * fallback validation set when a model does not declare its own
     * `allowed_resolutions`, so we never forward arbitrary caller input
     * (e.g. "8K") to a provider. Sourced from the mediamaker capability's
     * parameter schema ({@see SystemCapabilityRegistry}) — the single place
     * this enum is declared — so it cannot drift from
     * {@see \App\Service\Message\MessageSorter::SUPPORTED_VIDEO_RESOLUTIONS}
     * or {@see \App\AI\StructuredOutput\Schema\SortClassificationSchema}.
     */
    private const SUPPORTED_VIDEO_RESOLUTIONS = SystemCapabilityRegistry::MEDIAMAKER_VIDEO_RESOLUTIONS;
    private const VIDEO_JOB_TTL_SECONDS = 1200;

    public function __construct(
        private AiFacade $aiFacade,
        private ModelConfigService $modelConfigService,
        private RateLimitService $rateLimitService,
        private UserUploadPathBuilder $userUploadPathBuilder,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        private CacheItemPoolInterface $cache,
        private HttpClientInterface $http,
        private MediaModelGate $modelGate,
        private string $uploadDir = '/var/www/backend/var/uploads',
    ) {
    }

    /**
     * Generate media (image or video) from a text prompt.
     *
     * @return array{success: true, file: array{url: string, type: string, mimeType: string}, provider: string, model: string, resolution?: string, size?: string}
     *
     * @throws \InvalidArgumentException  on bad input
     * @throws RateLimitExceededException when user exceeds quota
     * @throws BudgetExhaustedException   when the account's cost budget is used up
     * @throws NoModelAvailableException  when no model is configured
     * @throws ProviderException          on AI provider failure
     * @throws \RuntimeException          on storage failure
     */
    public function generate(User $user, string $prompt, string $type, ?int $modelId = null, ?string $resolution = null, ?ImageFrame $frame = null): array
    {
        $this->validateInput($prompt, $type);
        $this->checkRateLimit($user, $type);

        $resolved = $this->resolveModel($user, $type, $modelId);
        $provider = $resolved['provider'];
        $modelName = $resolved['modelName'];
        $modelConfig = $resolved['modelConfig'];
        $resolvedModelId = $resolved['modelId'];

        $resolution = 'video' === $type ? $this->normalizeResolution($resolution, $modelConfig) : null;

        $this->logger->info('Media generation request', [
            'user_id' => $user->getId(),
            'type' => $type,
            'provider' => $provider,
            'model' => $modelName,
            'prompt_length' => strlen($prompt),
            'resolution' => $resolution,
        ]);

        $result = $this->callProvider($prompt, $type, $user, $provider, $modelName, $modelConfig, $resolution, $frame);
        $mediaUrl = $this->extractMediaUrl($result, $type);

        if (null === $mediaUrl) {
            throw new \RuntimeException('Provider returned no media');
        }

        $localPath = $this->persistMedia($mediaUrl, $user->getId(), $provider, $type);

        if (null === $localPath) {
            throw new \RuntimeException('Failed to save generated media to disk');
        }

        $mimeType = $this->guessMimeType($localPath, $type);

        // Register a BFILES row so the generated media is resolvable by the
        // serve route (which requires a DB record) and appears in the file
        // world with `source=generated`. Without this, the returned
        // /api/v1/files/uploads/... URL 404s ("File not found in database").
        $this->registerGeneratedFile($user, $localPath, $mimeType);

        $usedResolution = 'video' === $type
            ? ($this->extractResolutionFromResult($result) ?? $resolution)
            : null;

        // The size on disk is what the model rendered, whatever was asked
        // for: it is what the caller is told and what the image is billed as.
        $renderedSize = 'image' === $type ? RenderedImageSize::ofFile($this->uploadDir.'/'.$localPath) : null;

        $this->recordUsage(
            $user,
            $type,
            $provider,
            $modelName,
            $resolvedModelId,
            null,
            $usedResolution,
            'image' === $type ? 'standard' : null,
            'image' === $type ? ($renderedSize ?? self::DEFAULT_IMAGE_SIZE) : null,
            (array) ($result['image' === $type ? 'images' : 'videos'] ?? []),
        );

        $response = [
            'success' => true,
            'file' => [
                'url' => '/api/v1/files/uploads/'.$localPath,
                'type' => $type,
                'mimeType' => $mimeType,
            ],
            'provider' => $result['provider'] ?? $provider ?? 'unknown',
            'model' => $result['model'] ?? $modelName ?? 'unknown',
        ];

        if (null !== $usedResolution) {
            $response['resolution'] = $usedResolution;
        }
        if (null !== $renderedSize) {
            $response['size'] = $renderedSize;
        }

        return $response;
    }

    /**
     * Register a generated media file as a BFILES row so it is (a) resolvable
     * by {@see \App\Controller\StaticUploadController} (which 404s anything not
     * in the DB) and (b) visible in the file world with `source=generated`.
     *
     * Best-effort: a persistence failure must not break generation — the file
     * is already on disk and returned to the caller.
     */
    private function registerGeneratedFile(User $user, string $localPath, string $mimeType): void
    {
        try {
            if (null !== $this->em->getRepository(File::class)->findOneBy(['filePath' => $localPath])) {
                return;
            }

            $absolutePath = $this->uploadDir.'/'.$localPath;
            $fileSize = is_file($absolutePath) ? (int) filesize($absolutePath) : 0;
            $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));

            $file = new File();
            $file->setUserId($user->getId());
            $file->setFilePath($localPath);
            $file->setFileType($extension);
            $file->setFileName(basename($localPath));
            $file->setFileSize($fileSize);
            $file->setFileMime($mimeType);
            $file->setStatus('generated');
            $file->setSource('generated');

            $this->em->persist($file);
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to register generated media as a file', [
                'user_id' => $user->getId(),
                'path' => $localPath,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function generateFromImages(User $user, string $prompt, array $imagePaths, ?int $modelId = null): array
    {
        if ('' === trim($prompt)) {
            throw new \InvalidArgumentException('Prompt is required');
        }

        if (empty($imagePaths) || \count($imagePaths) > 2) {
            throw new \InvalidArgumentException('1 or 2 images are required');
        }

        foreach ($imagePaths as $path) {
            if (!file_exists($path)) {
                throw new \InvalidArgumentException('Uploaded image not found: '.basename($path));
            }
        }

        $this->checkRateLimit($user, 'image');

        $resolved = $this->resolveModel($user, 'pic2pic', $modelId);
        $provider = $resolved['provider'];
        $modelName = $resolved['modelName'];
        $modelConfig = $resolved['modelConfig'];
        $resolvedModelId = $resolved['modelId'];

        $this->logger->info('Pic2pic generation request', [
            'user_id' => $user->getId(),
            'provider' => $provider,
            'model' => $modelName,
            'image_count' => \count($imagePaths),
            'prompt_length' => \strlen($prompt),
        ]);

        $result = $this->aiFacade->generateImage($prompt, $user->getId(), [
            'provider' => $provider,
            'model' => $modelName,
            'modelConfig' => $modelConfig,
            'images' => $imagePaths,
            'quality' => 'high',
            'size' => self::DEFAULT_IMAGE_SIZE,
        ]);

        $mediaUrl = $this->extractMediaUrl($result, 'image');

        if (null === $mediaUrl) {
            throw new \RuntimeException('Provider returned no media');
        }

        $localPath = $this->persistMedia($mediaUrl, $user->getId(), $provider, 'image');

        if (null === $localPath) {
            throw new \RuntimeException('Failed to save generated media to disk');
        }

        $mimeType = $this->guessMimeType($localPath, 'image');

        $this->registerGeneratedFile($user, $localPath, $mimeType);

        // pic2pic uses high quality (see generateImage call above). The edit
        // leaves the size to the model, so bill the size it rendered (#2404).
        $renderedSize = $result['images'][0]['size'] ?? null;
        $billedSize = RenderedImageSize::billingKey(is_string($renderedSize) ? $renderedSize : null) ?? self::DEFAULT_IMAGE_SIZE;
        $this->recordUsage($user, 'image', $provider, $modelName, $resolvedModelId, null, null, 'high', $billedSize, $result['images'] ?? []);

        // Clean up temporary upload files
        foreach ($imagePaths as $tmpPath) {
            if (file_exists($tmpPath) && str_contains($tmpPath, sys_get_temp_dir())) {
                @unlink($tmpPath);
            }
        }

        return [
            'success' => true,
            'file' => [
                'url' => '/api/v1/files/uploads/'.$localPath,
                'type' => 'image',
                'mimeType' => $mimeType,
            ],
            'provider' => $result['provider'] ?? $provider ?? 'unknown',
            'model' => $result['model'] ?? $modelName ?? 'unknown',
        ];
    }

    public function startVideoGeneration(User $user, string $prompt, ?int $modelId = null, ?string $resolution = null): array
    {
        if ('' === trim($prompt)) {
            throw new \InvalidArgumentException('Prompt is required');
        }

        $this->checkRateLimit($user, 'video');

        $resolved = $this->resolveModel($user, 'video', $modelId);
        $provider = $resolved['provider'];
        $modelName = $resolved['modelName'];
        $modelConfig = $resolved['modelConfig'];
        $resolvedModelId = $resolved['modelId'];

        $effectiveResolution = $this->normalizeResolution($resolution, $modelConfig);

        $this->logger->info('Starting async video generation', [
            'user_id' => $user->getId(),
            'provider' => $provider,
            'model' => $modelName,
            'resolution' => $effectiveResolution,
        ]);

        $operationData = $this->aiFacade->startVideoGeneration($prompt, $user->getId(), [
            'provider' => $provider,
            'model' => $modelName,
            'modelConfig' => $modelConfig,
            'duration' => self::DEFAULT_VIDEO_DURATION,
            'aspect_ratio' => self::DEFAULT_VIDEO_ASPECT_RATIO,
            'resolution' => $effectiveResolution,
        ]);

        $jobId = bin2hex(random_bytes(16));

        $item = $this->cache->getItem('video_job_'.$jobId);
        $item->set([
            'operationName' => $operationData['operationName'],
            'status' => 'processing',
            'provider' => $operationData['provider'],
            'model' => $operationData['model'],
            'duration' => $operationData['duration'],
            'resolution' => $operationData['resolution'],
            'userId' => $user->getId(),
            'prompt' => $prompt,
            'startedAt' => time(),
            'modelId' => $resolvedModelId,
        ]);
        $item->expiresAfter(max(self::VIDEO_JOB_TTL_SECONDS, ($operationData['deadline_at'] ?? 0) - time()));
        $this->cache->save($item);

        return [
            'jobId' => $jobId,
            'status' => 'processing',
            'provider' => $operationData['provider'],
            'model' => $operationData['model'],
            'resolution' => $operationData['resolution'],
        ];
    }

    public function checkVideoJob(User $user, string $jobId): array
    {
        if (1 !== preg_match('/^[a-f0-9]{32}$/', $jobId)) {
            throw new \InvalidArgumentException('Invalid job ID format');
        }

        $item = $this->cache->getItem('video_job_'.$jobId);
        if (!$item->isHit()) {
            throw new \InvalidArgumentException('Video job not found or expired');
        }

        /** @var array<string, mixed> $jobData */
        $jobData = $item->get();

        if ($jobData['userId'] !== $user->getId()) {
            throw new \InvalidArgumentException('Video job not found or expired');
        }

        $elapsed = time() - $jobData['startedAt'];
        $status = is_string($jobData['status'] ?? null) ? $jobData['status'] : 'processing';

        if ('completed' === $status && isset($jobData['result']) && is_array($jobData['result'])) {
            return $jobData['result'];
        }

        if ('failed' === $status && isset($jobData['error']) && is_string($jobData['error'])) {
            return [
                'status' => 'failed',
                'error' => $jobData['error'],
                'elapsed_seconds' => $elapsed,
            ];
        }

        if ('finalizing' === $status) {
            return ['status' => 'processing', 'elapsed_seconds' => $elapsed];
        }

        if (isset($jobData['videoUri'])) {
            // If we already have the URI from a previous poll but download failed, reuse it
            $result = ['done' => true, 'videoUri' => $jobData['videoUri'], 'error' => null];
        } else {
            try {
                $result = $this->aiFacade->pollVideoOperation($jobData['operationName'], $jobData['provider'], $user->getId());
            } catch (ProviderException $e) {
                $jobData['status'] = 'failed';
                $jobData['error'] = $e->getMessage();
                $this->storeVideoJobState($jobId, $jobData);

                throw $e;
            }

            if (!$result['done']) {
                return ['status' => 'processing', 'elapsed_seconds' => $elapsed];
            }

            if ($result['error']) {
                $jobData['status'] = 'failed';
                $jobData['error'] = $result['error'];
                $this->storeVideoJobState($jobId, $jobData);

                return [
                    'status' => 'failed',
                    'error' => $result['error'],
                    'elapsed_seconds' => $elapsed,
                ];
            }
        }

        $jobData['status'] = 'finalizing';
        $jobData['videoUri'] = $result['videoUri'];
        // Kept with the job: a download that is tried again no longer has the poll's answer.
        $jobData['providerCost'] ??= $result[ProviderReportedCost::USAGE_KEY] ?? null;
        $this->storeVideoJobState($jobId, $jobData);

        try {
            // No variable holds the clip here: saveRawVideo() lets go of it before the file is registered.
            $localPath = $this->saveRawVideo($this->aiFacade->downloadVideoRaw($result['videoUri'], $jobData['provider']), $user, $jobData['provider']);
        } catch (\Throwable $e) {
            $jobData['status'] = 'processing';
            $this->storeVideoJobState($jobId, $jobData);

            throw new \RuntimeException('Video download/save failed: '.$e->getMessage(), 0, $e);
        }

        if (null === $localPath) {
            $jobData['status'] = 'processing';
            $this->storeVideoJobState($jobId, $jobData);

            throw new \RuntimeException('Failed to save generated video to disk');
        }

        $this->recordUsage(
            $user,
            'video',
            $jobData['provider'],
            $jobData['model'],
            $jobData['modelId'] ?? null,
            (float) ($jobData['duration'] ?? self::DEFAULT_VIDEO_DURATION),
            isset($jobData['resolution']) && is_string($jobData['resolution']) ? $jobData['resolution'] : null,
            items: [[ProviderReportedCost::USAGE_KEY => $jobData['providerCost']]],
        );
        $completedResult = $this->buildCompletedVideoJobResult($jobData['provider'], $jobData['model'], $localPath, $elapsed);
        $jobData['status'] = 'completed';
        $jobData['result'] = $completedResult;
        $this->storeVideoJobState($jobId, $jobData);

        return $completedResult;
    }

    private function validateInput(string $prompt, string $type): void
    {
        if ('' === trim($prompt)) {
            throw new \InvalidArgumentException('Prompt is required');
        }
        if (mb_strlen($prompt) > self::MAX_PROMPT_CHARS) {
            throw new \InvalidArgumentException(sprintf('Prompt is longer than %d characters.', self::MAX_PROMPT_CHARS));
        }

        if (!\in_array($type, ['image', 'video'], true)) {
            throw new \InvalidArgumentException('Type must be "image" or "video"');
        }
    }

    private function checkRateLimit(User $user, string $type): void
    {
        $action = 'image' === $type ? 'IMAGES' : 'VIDEOS';
        SpendAdmission::admit($this->rateLimitService, $user, $action);
    }

    /**
     * @return array{provider: ?string, modelName: ?string, modelConfig: array<string, mixed>, modelId: int}
     */
    private function resolveModel(User $user, string $type, ?int $modelId): array
    {
        $capability = match ($type) {
            'pic2pic' => 'PIC2PIC',
            'video' => 'TEXT2VID',
            default => 'TEXT2PIC',
        };
        $namedByUserId = null !== $modelId ? $user->getId() : null;
        $modelId ??= $this->modelConfigService->getDefaultModel($capability, $user->getId())
            ?? throw new NoModelAvailableException('No model available for '.$type.' generation');
        $model = $this->em->getRepository(Model::class)->find($modelId)
            ?? throw new NoModelAvailableException('Model not found: '.$modelId);

        // An id the provider shut down follows the retirement record (its
        // catalog successor) instead of failing at the provider.
        if ($model->isRetired()) {
            $replacementId = $this->modelConfigService->replacementForRetiredModel($modelId, $capability, $user->getId());
            $replacement = null !== $replacementId ? $this->em->getRepository(Model::class)->find($replacementId) : null;
            if (null === $replacement) {
                throw new NoModelAvailableException(sprintf('The selected model (%s) has been retired by its provider and no replacement is available. Choose another model in Settings.', $model->getName()));
            }
            $model = $replacement;
            $modelId = $replacementId;
        }
        $this->modelGate->assertUsable($model, $type, $namedByUserId);

        return [
            'provider' => strtolower($model->getService()),
            'modelName' => $model->getProviderId() ?: $model->getName(),
            'modelConfig' => $model->getJson(),
            'modelId' => $modelId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function callProvider(
        string $prompt,
        string $type,
        User $user,
        ?string $provider,
        ?string $modelName,
        array $modelConfig,
        ?string $resolution = null,
        ?ImageFrame $frame = null,
    ): array {
        if ('video' === $type) {
            return $this->aiFacade->generateVideo($prompt, $user->getId(), [
                'provider' => $provider,
                'model' => $modelName,
                'modelConfig' => $modelConfig,
                'duration' => self::DEFAULT_VIDEO_DURATION,
                'aspect_ratio' => self::DEFAULT_VIDEO_ASPECT_RATIO,
                'resolution' => $resolution,
            ]);
        }

        return $this->aiFacade->generateImage($prompt, $user->getId(), [
            'provider' => $provider,
            'model' => $modelName,
            'modelConfig' => $modelConfig,
            'quality' => 'standard',
            'style' => 'vivid',
            'size' => self::DEFAULT_IMAGE_SIZE,
            ...($frame?->options() ?? []),
        ]);
    }

    /**
     * Validate a caller-supplied resolution and fall back to the model's
     * default (or the global fallback) when invalid/missing.
     *
     * Validation enum:
     *   - When the model declares `allowed_resolutions`, that list is authoritative.
     *   - Otherwise the global SUPPORTED_VIDEO_RESOLUTIONS set is used so that
     *     arbitrary values (e.g. "8K") are never forwarded to providers.
     *
     * @param array<string, mixed> $modelConfig
     */
    private function normalizeResolution(?string $requested, array $modelConfig): string
    {
        $allowed = is_array($modelConfig['allowed_resolutions'] ?? null)
            ? array_values(array_filter($modelConfig['allowed_resolutions'], 'is_string'))
            : [];

        $effectiveAllowed = [] !== $allowed ? $allowed : self::SUPPORTED_VIDEO_RESOLUTIONS;

        if (null !== $requested && '' !== $requested && !in_array($requested, $effectiveAllowed, true)) {
            $this->logger->warning('Requested video resolution not allowed, falling back', [
                'requested' => $requested,
                'allowed' => $effectiveAllowed,
                'model_specific' => [] !== $allowed,
            ]);
            $requested = null;
        }

        if (null !== $requested && '' !== $requested) {
            return $requested;
        }

        $default = $modelConfig['default_resolution'] ?? null;
        if (is_string($default) && '' !== $default && in_array($default, $effectiveAllowed, true)) {
            return $default;
        }

        return [] !== $allowed ? $allowed[0] : self::DEFAULT_VIDEO_RESOLUTION_FALLBACK;
    }

    /**
     * Pull the effective resolution out of a video provider result.
     *
     * AiFacade::generateVideo() exposes the resolution at the top level, but some
     * provider payloads also nest it inside the first videos[] item. The first
     * videos[] entry can also legitimately be a plain URL string (see
     * extractMediaUrl), so we must guard before indexing it.
     *
     * @param array<string, mixed> $result
     */
    private function extractResolutionFromResult(array $result): ?string
    {
        $top = $result['resolution'] ?? null;
        if (\is_string($top) && '' !== $top) {
            return $top;
        }

        $first = $result['videos'][0] ?? null;
        if (\is_array($first)) {
            $nested = $first['resolution'] ?? null;
            if (\is_string($nested) && '' !== $nested) {
                return $nested;
            }
        }

        return null;
    }

    private function extractMediaUrl(array $result, string $type): ?string
    {
        $items = 'video' === $type
            ? ($result['videos'] ?? [])
            : ($result['images'] ?? []);

        if (empty($items)) {
            return null;
        }

        $first = $items[0];

        if (\is_string($first)) {
            return $first;
        }

        if (isset($first['url'])) {
            return $first['url'];
        }

        if (isset($first['b64_json'])) {
            $mime = $first['content_type'] ?? ('video' === $type ? 'video/mp4' : 'image/png');

            return 'data:'.$mime.';base64,'.$first['b64_json'];
        }

        return $first['data'] ?? null;
    }

    private function saveRawVideo(string $content, User $user, string $provider): ?string
    {
        $filename = $this->buildFilename((int) $user->getId(), $provider, 'mp4');
        $relativePath = $this->buildRelativePath((int) $user->getId(), $filename);
        $absolutePath = $this->uploadDir.'/'.$relativePath;

        if (!FileHelper::ensureParentDirectory($absolutePath)) {
            return null;
        }

        if (false === FileHelper::writeFile($absolutePath, $content)) {
            return null;
        }
        // Registering the file reads it again to mark it ({@see ContentCredentialsMark}).
        // A clip can be 256 MiB, so the copy in memory goes first.
        unset($content);
        $this->registerGeneratedFile($user, $relativePath, $this->guessMimeType($relativePath, 'video'));

        return $relativePath;
    }

    /**
     * @param array<string, mixed> $jobData
     */
    private function storeVideoJobState(string $jobId, array $jobData): void
    {
        $item = $this->cache->getItem('video_job_'.$jobId);
        $item->set($jobData);
        $item->expiresAfter(self::VIDEO_JOB_TTL_SECONDS);
        $this->cache->save($item);
    }

    /**
     * @return array{status: string, file: array{url: string, type: string, mimeType: string}, provider: string, model: string, elapsed_seconds: int}
     */
    private function buildCompletedVideoJobResult(string $provider, string $model, string $localPath, int $elapsed): array
    {
        return [
            'status' => 'completed',
            'file' => [
                'url' => '/api/v1/files/uploads/'.$localPath,
                'type' => 'video',
                'mimeType' => 'video/mp4',
            ],
            'provider' => $provider,
            'model' => $model,
            'elapsed_seconds' => $elapsed,
        ];
    }

    private function persistMedia(string $mediaUrl, int $userId, ?string $provider, string $type): ?string
    {
        if (str_starts_with($mediaUrl, 'data:')) {
            return $this->saveDataUrl($mediaUrl, $userId, $provider ?? 'unknown');
        }

        return $this->downloadAndSave($mediaUrl, $userId, $provider ?? 'unknown', $type);
    }

    private function saveDataUrl(string $dataUrl, int $userId, string $provider): ?string
    {
        if (!preg_match('#^data:([^;]+);base64,(.+)$#', $dataUrl, $matches)) {
            return null;
        }

        $mimeType = $matches[1];
        $content = base64_decode($matches[2], true);
        if (false === $content) {
            return null;
        }

        $extension = FileHelper::getExtensionFromMimeType($mimeType);
        $filename = $this->buildFilename($userId, $provider, $extension);
        $relativePath = $this->buildRelativePath($userId, $filename);
        $absolutePath = $this->uploadDir.'/'.$relativePath;

        if (!FileHelper::ensureParentDirectory($absolutePath)) {
            return null;
        }

        if (false === FileHelper::writeFile($absolutePath, $content)) {
            return null;
        }

        return $relativePath;
    }

    private function downloadAndSave(string $url, int $userId, string $provider, string $type): ?string
    {
        try {
            $content = (new HttpBytes($this->http))->download($url, self::CURL_TIMEOUT_SECONDS);
        } catch (\Exception $e) {
            $this->logger->error('Media download failed', [
                'url' => FileHelper::redactUrlForLogging($url),
                'http_code' => 0,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->buffer($content) ?: ('video' === $type ? 'video/mp4' : 'image/png');
        $extension = FileHelper::getExtensionFromMimeType($mimeType, 'video' === $type ? 'mp4' : 'png');

        $filename = $this->buildFilename($userId, $provider, $extension);
        $relativePath = $this->buildRelativePath($userId, $filename);
        $absolutePath = $this->uploadDir.'/'.$relativePath;

        if (!FileHelper::ensureParentDirectory($absolutePath)) {
            return null;
        }

        if (false === FileHelper::writeFile($absolutePath, $content)) {
            return null;
        }

        return $relativePath;
    }

    private function buildFilename(int $userId, string $provider, string $extension): string
    {
        return StoredMediaName::build($userId, $provider, $extension);
    }

    private function buildRelativePath(int $userId, string $filename): string
    {
        $userBase = $this->userUploadPathBuilder->buildUserBaseRelativePath($userId);

        return $userBase.'/'.date('Y').'/'.date('m').'/'.$filename;
    }

    private function guessMimeType(string $path, string $type): string
    {
        $ext = pathinfo($path, PATHINFO_EXTENSION);

        return match ($ext) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            default => 'video' === $type ? 'video/mp4' : 'image/png',
        };
    }

    private function recordUsage(
        User $user,
        string $type,
        ?string $provider,
        ?string $modelName,
        ?int $modelId = null,
        ?float $durationSeconds = null,
        ?string $resolution = null,
        ?string $quality = null,
        ?string $size = null,
        array $items = [],
    ): void {
        $action = 'image' === $type ? 'IMAGES' : 'VIDEOS';

        \App\Service\Usage\LegacyUsageWriter::record($this->rateLimitService, $user, $action, [
            'provider' => $provider ?? 'unknown',
            'model' => $modelName ?? 'unknown',
            'model_id' => $modelId,
            'media_usage' => MediaUsageFields::of($type, $durationSeconds ?? (float) self::DEFAULT_VIDEO_DURATION, $resolution, $quality, $size, $items),
        ]);
    }
}
