<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\AI\Exception\ProviderException;
use App\AI\Service\AiFacade;
use App\Entity\Model;
use App\Entity\User;
use App\Model\ImageFrame;
use App\Service\Exception\NoModelAvailableException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Media\MediaGenerationService;
use App\Service\Media\MediaModelGate;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Tests\Support\OpenAiGatewayDoubles;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;

class MediaGenerationServiceTest extends TestCase
{
    use OpenAiGatewayDoubles;

    private const VIDEO_JOB_ID = 'aabbccdd11223344aabbccdd11223344';
    private const CLIP_BYTES = 16 * 1024 * 1024;

    private AiFacade&MockObject $aiFacade;
    private ModelConfigService&MockObject $modelConfigService;
    private RateLimitService&MockObject $rateLimitService;
    private UserUploadPathBuilder $pathBuilder;
    private EntityManagerInterface&MockObject $em;
    private CacheItemPoolInterface&MockObject $cache;
    private MediaGenerationService $service;
    private string $uploadDir;

    protected function setUp(): void
    {
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);
        $this->rateLimitService = $this->createMock(RateLimitService::class);
        $this->rateLimitService->method('checkCostBudget')->willReturn(['allowed' => true]);
        $this->pathBuilder = new UserUploadPathBuilder();
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->cache = $this->createMock(CacheItemPoolInterface::class);
        $this->uploadDir = sys_get_temp_dir().'/synaplan_test_'.uniqid();
        mkdir($this->uploadDir, 0777, true);

        $this->service = new MediaGenerationService(
            $this->aiFacade,
            $this->modelConfigService,
            $this->rateLimitService,
            $this->pathBuilder,
            $this->em,
            new NullLogger(),
            $this->cache,
            new \Symfony\Component\HttpClient\MockHttpClient(),
            new MediaModelGate($this->openAllowList()),
            $this->uploadDir,
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->uploadDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $path = $dir.'/'.$item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function createUser(int $id = 1): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    private function createModel(string $service = 'OpenAI', string $providerId = 'dall-e-3', string $name = 'DALL-E 3'): Model&MockObject
    {
        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn($service);
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getName')->willReturn($name);
        $model->method('getJson')->willReturn(['params' => ['model' => $providerId]]);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn(str_starts_with($providerId, 'veo-') ? 'text2vid' : 'text2pic');

        return $model;
    }

    private function allowRateLimit(): void
    {
        $this->rateLimitService->method('checkLimit')->willReturn([
            'allowed' => true,
            'limit' => 100,
            'used' => 0,
            'remaining' => 100,
        ]);
    }

    public function testStartVideoGenerationSuccess(): void
    {
        $user = $this->createUser(1);
        $this->allowRateLimit();

        $model = $this->createModel('Google', 'veo-3.1', 'Veo 3.1');
        $this->setUpModelResolution(45, $model);
        $this->modelConfigService->expects(self::any())->method('getDefaultModel')->with('TEXT2VID', 1)->willReturn(45);

        $this->aiFacade->expects($this->once())
            ->method('startVideoGeneration')
            ->with(
                'test prompt',
                1,
                $this->callback(function (array $opts): bool {
                    return 'google' === $opts['provider']
                        && 'veo-3.1' === $opts['model']
                        && 8 === $opts['duration']
                        && '16:9' === $opts['aspect_ratio']
                        && array_key_exists('resolution', $opts)
                        && array_key_exists('modelConfig', $opts);
                }),
            )
            ->willReturn([
                'operationName' => 'ops/123',
                'provider' => 'google',
                'model' => 'veo-3.1',
                'duration' => 8,
                // Mock model has no `default_resolution`, so the service must
                // apply the product-wide fallback (1080p) — see
                // MediaGenerationService::DEFAULT_VIDEO_RESOLUTION_FALLBACK.
                'resolution' => '1080p',
            ]);

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->expects($this->once())->method('set')->with($this->callback(function ($data) {
            return 'ops/123' === $data['operationName']
                && 1 === $data['userId']
                && 'test prompt' === $data['prompt']
                && 45 === $data['modelId']
                && '1080p' === $data['resolution'];
        }));
        $cacheItem->expects($this->once())->method('expiresAfter')->with(1200);

        $this->cache->expects($this->once())
            ->method('getItem')
            ->with($this->stringStartsWith('video_job_'))
            ->willReturn($cacheItem);

        $this->cache->expects($this->once())->method('save')->with($cacheItem);

        $result = $this->service->startVideoGeneration($user, 'test prompt');

        $this->assertArrayHasKey('jobId', $result);
        $this->assertSame('processing', $result['status']);
        $this->assertSame('google', $result['provider']);
        $this->assertSame('veo-3.1', $result['model']);
        $this->assertSame('1080p', $result['resolution']);
    }

    public function testStartVideoGenerationForwardsResolutionToProvider(): void
    {
        $user = $this->createUser(1);
        $this->allowRateLimit();

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Google');
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('text2vid');
        $model->method('getProviderId')->willReturn('veo-3.1');
        $model->method('getName')->willReturn('Veo 3.1 Standard');
        $model->method('getJson')->willReturn([
            'pricing_mode' => 'per_second',
            'allowed_resolutions' => ['720p', '1080p', '4K'],
            'default_resolution' => '720p',
            'resolution_prices' => ['720p' => 0.40, '1080p' => 0.40, '4K' => 0.60],
        ]);
        $this->setUpModelResolution(45, $model);

        $this->aiFacade->expects($this->once())
            ->method('startVideoGeneration')
            ->with(
                'cinematic shot',
                1,
                $this->callback(fn (array $opts): bool => '4K' === $opts['resolution']
                    && is_array($opts['modelConfig'])
                    && in_array('4K', $opts['modelConfig']['allowed_resolutions'], true)),
            )
            ->willReturn([
                'operationName' => 'ops/4k',
                'provider' => 'google',
                'model' => 'veo-3.1',
                'duration' => 8,
                'resolution' => '4K',
            ]);

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->expects($this->once())->method('set')->with($this->callback(
            fn (array $data): bool => '4K' === $data['resolution']
        ));
        $cacheItem->expects($this->once())->method('expiresAfter')->with(1200);

        $this->cache->method('getItem')->willReturn($cacheItem);
        $this->cache->expects($this->once())->method('save');

        $result = $this->service->startVideoGeneration($user, 'cinematic shot', 45, '4K');

        $this->assertSame('4K', $result['resolution']);
    }

    public function testStartVideoGenerationRejectsUnsupportedResolutionWhenModelDoesNotDeclareAllowedList(): void
    {
        $user = $this->createUser(1);
        $this->allowRateLimit();

        // Model has neither allowed_resolutions nor default_resolution. The
        // service must still reject values outside the global supported enum
        // (720p/1080p/4K) instead of forwarding "8K" verbatim to the provider,
        // and fall back to the product-wide default (1080p).
        $model = $this->createModel('Google', 'veo-3.1-experimental', 'Veo 3.1 Experimental');
        $this->setUpModelResolution(900, $model);

        $this->aiFacade->expects($this->once())
            ->method('startVideoGeneration')
            ->with(
                'a clip',
                1,
                $this->callback(fn (array $opts): bool => '1080p' === $opts['resolution']),
            )
            ->willReturn([
                'operationName' => 'ops/exp',
                'provider' => 'google',
                'model' => 'veo-3.1-experimental',
                'duration' => 8,
                'resolution' => '1080p',
            ]);

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->expects($this->once())->method('set');
        $cacheItem->expects($this->once())->method('expiresAfter')->with(1200);

        $this->cache->method('getItem')->willReturn($cacheItem);
        $this->cache->expects($this->once())->method('save');

        $result = $this->service->startVideoGeneration($user, 'a clip', 900, '8K');

        $this->assertSame('1080p', $result['resolution']);
    }

    public function testStartVideoGenerationFallsBackToDefaultWhenResolutionUnsupported(): void
    {
        $user = $this->createUser(1);
        $this->allowRateLimit();

        // Veo Lite does not support 4K — when the caller requests it, the
        // service must fall back to the model's `default_resolution` (1080p).
        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Google');
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('text2vid');
        $model->method('getProviderId')->willReturn('veo-3.1-lite-generate-preview');
        $model->method('getName')->willReturn('Veo 3.1 Lite');
        $model->method('getJson')->willReturn([
            'pricing_mode' => 'per_second',
            'allowed_resolutions' => ['720p', '1080p'],
            'default_resolution' => '1080p',
        ]);
        $this->setUpModelResolution(196, $model);

        $this->aiFacade->expects($this->once())
            ->method('startVideoGeneration')
            ->with(
                'a clip',
                1,
                $this->callback(fn (array $opts): bool => '1080p' === $opts['resolution']),
            )
            ->willReturn([
                'operationName' => 'ops/lite',
                'provider' => 'google',
                'model' => 'veo-3.1-lite-generate-preview',
                'duration' => 8,
                'resolution' => '1080p',
            ]);

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->expects($this->once())->method('set');
        $cacheItem->expects($this->once())->method('expiresAfter')->with(1200);

        $this->cache->method('getItem')->willReturn($cacheItem);
        $this->cache->expects($this->once())->method('save');

        $result = $this->service->startVideoGeneration($user, 'a clip', 196, '4K');

        $this->assertSame('1080p', $result['resolution']);
    }

    public function testCheckVideoJobProcessing(): void
    {
        $user = $this->createUser(1);
        $jobId = 'aabbccdd11223344aabbccdd11223344';

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->method('isHit')->willReturn(true);
        $cacheItem->method('get')->willReturn([
            'operationName' => 'ops/123',
            'status' => 'processing',
            'provider' => 'google',
            'model' => 'veo-3.1',
            'duration' => 8,
            'userId' => 1,
            'prompt' => 'test prompt',
            'startedAt' => time() - 10,
        ]);

        $this->cache->expects(self::any())->method('getItem')->with('video_job_'.$jobId)->willReturn($cacheItem);

        $this->aiFacade->expects($this->once())
            ->method('pollVideoOperation')
            ->with('ops/123', 'google', 1)
            ->willReturn(['done' => false, 'videoUri' => null, 'error' => null]);

        $result = $this->service->checkVideoJob($user, $jobId);

        $this->assertSame('processing', $result['status']);
        $this->assertGreaterThanOrEqual(10, $result['elapsed_seconds']);
    }

    public function testCheckVideoJobCompleted(): void
    {
        $user = $this->createUser(1);
        $jobId = 'aabbccdd11223344aabbccdd11223344';

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->method('isHit')->willReturn(true);
        $cacheItem->method('get')->willReturn([
            'operationName' => 'ops/123',
            'status' => 'processing',
            'provider' => 'google',
            'model' => 'veo-3.1',
            'duration' => 8,
            'userId' => 1,
            'prompt' => 'test prompt',
            'startedAt' => time() - 20,
        ]);

        $this->cache->expects($this->exactly(3))
            ->method('getItem')
            ->with('video_job_'.$jobId)
            ->willReturn($cacheItem);

        $this->cache->expects($this->exactly(2))
            ->method('save')
            ->with($cacheItem);

        $this->aiFacade->expects($this->once())
            ->method('pollVideoOperation')
            ->with('ops/123', 'google', 1)
            ->willReturn(['done' => true, 'videoUri' => 'https://example.com/vid.mp4', 'error' => null]);

        $this->aiFacade->expects($this->once())
            ->method('downloadVideoRaw')
            ->with('https://example.com/vid.mp4', 'google')
            ->willReturn('fake-mp4-bytes');

        $this->rateLimitService->expects($this->once())->method('recordUsage');

        $result = $this->service->checkVideoJob($user, $jobId);

        $this->assertSame('completed', $result['status']);
        $this->assertArrayHasKey('file', $result);
        $this->assertSame('video', $result['file']['type']);
        $this->assertStringContainsString('.mp4', $result['file']['url']);
        $this->assertSame('google', $result['provider']);
    }

    public function testCheckVideoJobCompletedReturnsCachedResultWithoutPollingAgain(): void
    {
        $user = $this->createUser(1);
        $jobId = 'aabbccdd11223344aabbccdd11223344';
        $cachedResult = [
            'status' => 'completed',
            'file' => [
                'url' => '/api/v1/files/uploads/test.mp4',
                'type' => 'video',
                'mimeType' => 'video/mp4',
            ],
            'provider' => 'google',
            'model' => 'veo-3.1',
            'elapsed_seconds' => 25,
        ];

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->method('isHit')->willReturn(true);
        $cacheItem->method('get')->willReturn([
            'operationName' => 'ops/123',
            'status' => 'completed',
            'provider' => 'google',
            'model' => 'veo-3.1',
            'duration' => 8,
            'userId' => 1,
            'prompt' => 'test prompt',
            'startedAt' => time() - 25,
            'result' => $cachedResult,
        ]);

        $this->cache->expects($this->once())
            ->method('getItem')
            ->with('video_job_'.$jobId)
            ->willReturn($cacheItem);

        $this->aiFacade->expects($this->never())->method('pollVideoOperation');
        $this->aiFacade->expects($this->never())->method('downloadVideoRaw');
        $this->rateLimitService->expects($this->never())->method('recordUsage');

        $result = $this->service->checkVideoJob($user, $jobId);

        $this->assertSame($cachedResult, $result);
    }

    public function testCheckVideoJobSafetyExceptionTransitionsToFailed(): void
    {
        $user = $this->createUser(1);
        $jobId = 'aabbccdd11223344aabbccdd11223344';

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->method('isHit')->willReturn(true);
        $cacheItem->method('get')->willReturn([
            'operationName' => 'ops/123',
            'status' => 'processing',
            'provider' => 'google',
            'model' => 'veo-3.1',
            'duration' => 8,
            'userId' => 1,
            'prompt' => 'test prompt',
            'startedAt' => time() - 15,
        ]);

        $this->cache->expects($this->exactly(2))
            ->method('getItem')
            ->with('video_job_'.$jobId)
            ->willReturn($cacheItem);

        $this->cache->expects($this->once())->method('save')->with($cacheItem);

        $this->aiFacade->expects($this->once())
            ->method('pollVideoOperation')
            ->willThrowException(new ProviderException('Content blocked: SAFETY', 'google'));

        $this->expectException(ProviderException::class);

        $this->service->checkVideoJob($user, $jobId);
    }

    public function testCheckVideoJobDownloadFailureResetsToProcessing(): void
    {
        $user = $this->createUser(1);
        $jobId = 'aabbccdd11223344aabbccdd11223344';

        $cacheItem = $this->createMock(\Psr\Cache\CacheItemInterface::class);
        $cacheItem->method('isHit')->willReturn(true);
        $cacheItem->method('get')->willReturn([
            'operationName' => 'ops/123',
            'status' => 'processing',
            'provider' => 'google',
            'model' => 'veo-3.1',
            'duration' => 8,
            'userId' => 1,
            'prompt' => 'test prompt',
            'startedAt' => time() - 30,
        ]);

        $this->cache->expects($this->exactly(3))
            ->method('getItem')
            ->with('video_job_'.$jobId)
            ->willReturn($cacheItem);

        $setCallIndex = 0;
        $cacheItem->expects($this->exactly(2))
            ->method('set')
            ->with($this->callback(function ($data) use (&$setCallIndex) {
                ++$setCallIndex;
                if (1 === $setCallIndex) {
                    return 'finalizing' === $data['status'];
                }

                return 'processing' === $data['status'];
            }));

        $this->cache->expects($this->exactly(2))->method('save')->with($cacheItem);

        $this->aiFacade->expects($this->once())
            ->method('pollVideoOperation')
            ->willReturn(['done' => true, 'videoUri' => 'https://example.com/vid.mp4', 'error' => null]);

        $this->aiFacade->expects($this->once())
            ->method('downloadVideoRaw')
            ->willThrowException(new \RuntimeException('Network timeout'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Video download/save failed');

        $this->service->checkVideoJob($user, $jobId);
    }

    public function testAVideoJobIsBilledAtWhatTheProviderCharged(): void
    {
        $this->videoJobInTheCache();
        $this->aiFacade->method('pollVideoOperation')
            ->willReturn(['done' => true, 'videoUri' => 'https://example.com/vid.mp4', 'error' => null, 'provider_cost' => 0.39]);
        $this->aiFacade->method('downloadVideoRaw')->willReturn('fake-mp4-bytes');

        $this->rateLimitService->expects($this->once())
            ->method('recordUsage')
            ->with(
                self::anything(),
                'VIDEOS',
                self::callback(static fn (array $meta): bool => ['duration_seconds' => 5.0, 'resolution' => '720p', 'provider_cost' => 0.39] === $meta['media_usage']),
            );

        $result = $this->service->checkVideoJob($this->createUser(1), self::VIDEO_JOB_ID);

        $this->assertSame('completed', $result['status']);
    }

    public function testAVideoJobKeepsTheChargedAmountWhenItsDownloadIsTriedAgain(): void
    {
        $this->videoJobInTheCache();
        $this->aiFacade->expects($this->once())
            ->method('pollVideoOperation')
            ->willReturn(['done' => true, 'videoUri' => 'https://example.com/vid.mp4', 'error' => null, 'provider_cost' => 0.39]);
        $this->aiFacade->expects($this->exactly(2))
            ->method('downloadVideoRaw')
            ->willReturnOnConsecutiveCalls($this->throwException(new \RuntimeException('Network timeout')), 'fake-mp4-bytes');

        $this->rateLimitService->expects($this->once())
            ->method('recordUsage')
            ->with(
                self::anything(),
                'VIDEOS',
                self::callback(static fn (array $meta): bool => 0.39 === ($meta['media_usage']['provider_cost'] ?? null)),
            );

        try {
            $this->service->checkVideoJob($this->createUser(1), self::VIDEO_JOB_ID);
            self::fail('The first download fails.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Video download/save failed', $e->getMessage());
        }

        // The second look does not ask the provider again: the address and the amount are with the job.
        $this->assertSame('completed', $this->service->checkVideoJob($this->createUser(1), self::VIDEO_JOB_ID)['status']);
    }

    public function testAVideoJobLetsGoOfTheClipBeforeItsFileIsRegistered(): void
    {
        $this->videoJobInTheCache();
        $this->aiFacade->method('pollVideoOperation')
            ->willReturn(['done' => true, 'videoUri' => 'https://example.com/vid.mp4', 'error' => null]);
        // A new string for every call, so that nothing but the service holds the clip.
        $this->aiFacade->method('downloadVideoRaw')->willReturnCallback(static fn (): string => str_repeat('a', self::CLIP_BYTES));

        // Registering the file reads it again to mark it. With the download
        // still in memory, a clip at the size limit would be there twice.
        $held = null;
        $before = memory_get_usage();
        $this->em->method('flush')->willReturnCallback(static function () use (&$held, $before): void {
            $held = memory_get_usage() - $before;
        });

        $this->assertSame('completed', $this->service->checkVideoJob($this->createUser(1), self::VIDEO_JOB_ID)['status']);

        $this->assertNotNull($held, 'The file is registered.');
        $this->assertLessThan(intdiv(self::CLIP_BYTES, 2), $held, 'The clip is still in memory while its file is registered.');
    }

    public function testAVideoJobWithoutAReportedAmountIsBilledAtTheCatalogPrice(): void
    {
        $this->videoJobInTheCache();
        $this->aiFacade->method('pollVideoOperation')
            ->willReturn(['done' => true, 'videoUri' => 'https://example.com/vid.mp4', 'error' => null]);
        $this->aiFacade->method('downloadVideoRaw')->willReturn('fake-mp4-bytes');

        $this->rateLimitService->expects($this->once())
            ->method('recordUsage')
            ->with(
                self::anything(),
                'VIDEOS',
                self::callback(static fn (array $meta): bool => ['duration_seconds' => 5.0, 'resolution' => '720p'] === $meta['media_usage']),
            );

        $this->service->checkVideoJob($this->createUser(1), self::VIDEO_JOB_ID);
    }

    /**
     * A video job of user 1 that is still rendering. The cache keeps what the
     * service stores, so a second look sees the state the first one left.
     */
    private function videoJobInTheCache(): void
    {
        $stored = [
            'operationName' => 'vgen_1',
            'status' => 'processing',
            'provider' => 'loopling',
            'model' => 'happywan',
            'duration' => 5,
            'resolution' => '720p',
            'userId' => 1,
            'prompt' => 'A lake',
            'startedAt' => time() - 20,
            'modelId' => 487,
        ];
        $item = $this->createStub(\Psr\Cache\CacheItemInterface::class);
        $item->method('isHit')->willReturn(true);
        $item->method('get')->willReturnCallback(static function () use (&$stored): array {
            return $stored;
        });
        $item->method('set')->willReturnCallback(static function (array $data) use (&$stored, $item): \Psr\Cache\CacheItemInterface {
            $stored = $data;

            return $item;
        });
        $this->cache->method('getItem')->willReturn($item);
    }

    private function setUpModelResolution(int $modelId, ?Model $model): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects(self::any())->method('find')->with($modelId)->willReturn($model);
        $this->em->expects(self::any())->method('getRepository')->with(Model::class)->willReturn($repo);
    }

    public function testAnExplicitRetiredModelIdFollowsItsSuccessor(): void
    {
        $this->allowRateLimit();
        $retired = $this->createModel('OpenAI', 'gpt-image-1.5', 'gpt-image-1.5');
        $retired->method('isRetired')->willReturn(true);
        $flare = $this->createModel('OpenAI', 'gpt-image-2.5-flare', 'GPT Image 2.5 Flare');
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('find')->willReturnCallback(static fn (int $id): ?Model => match ($id) {
            151 => $retired,
            348 => $flare,
            default => null,
        });
        $this->em->expects(self::any())->method('getRepository')->with(Model::class)->willReturn($repo);
        $this->modelConfigService->expects(self::once())
            ->method('replacementForRetiredModel')
            ->with(151, 'TEXT2PIC', self::anything())
            ->willReturn(348);

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $this->aiFacade->expects(self::once())
            ->method('generateImage')
            ->with('a lighthouse', self::anything(), self::callback(static fn (array $o): bool => 'gpt-image-2.5-flare' === $o['model']))
            ->willReturn(['images' => ['data:image/png;base64,'.base64_encode($pngData)]]);

        $result = $this->service->generate($this->createUser(), 'a lighthouse', 'image', 151);

        self::assertSame('gpt-image-2.5-flare', $result['model']);
    }

    public function testAnExplicitRetiredModelWithoutAUsableSuccessorIsRefused(): void
    {
        $this->allowRateLimit();
        $retired = $this->createModel('OpenAI', 'gpt-image-1', 'gpt-image-1');
        $retired->method('isRetired')->willReturn(true);
        $this->setUpModelResolution(29, $retired);
        $this->modelConfigService->method('replacementForRetiredModel')->willReturn(null);
        $this->aiFacade->expects(self::never())->method('generateImage');

        $this->expectException(NoModelAvailableException::class);

        $this->service->generate($this->createUser(), 'a lighthouse', 'image', 29);
    }

    public function testAPromptOverTheCapIsRefusedBeforeAnyProviderCall(): void
    {
        $this->aiFacade->expects(self::never())->method('generateImage');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('longer than 32000');

        $this->service->generate($this->createUser(), str_repeat('a', MediaGenerationService::MAX_PROMPT_CHARS + 1), 'image');
    }

    public function testEmptyPromptThrowsInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Prompt is required');

        $this->service->generate($this->createUser(), '  ', 'image');
    }

    public function testInvalidTypeThrowsInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Type must be "image" or "video"');

        $this->service->generate($this->createUser(), 'sunset', 'audio');
    }

    public function testRateLimitExceededThrowsDedicatedException(): void
    {
        $this->rateLimitService->method('checkLimit')->willReturn([
            'allowed' => false,
            'limit' => 10,
            'used' => 10,
            'remaining' => 0,
        ]);

        $this->expectException(RateLimitExceededException::class);
        $this->expectExceptionMessage('Rate limit exceeded');

        $this->service->generate($this->createUser(), 'sunset', 'image');
    }

    public function testNoDefaultModelThrowsDedicatedException(): void
    {
        $this->allowRateLimit();
        $this->modelConfigService->method('getDefaultModel')->willReturn(null);

        $this->expectException(NoModelAvailableException::class);

        $this->service->generate($this->createUser(), 'sunset', 'image');
    }

    public function testModelNotFoundThrowsDedicatedException(): void
    {
        $this->allowRateLimit();
        $this->setUpModelResolution(999, null);

        $this->expectException(NoModelAvailableException::class);
        $this->expectExceptionMessage('Model not found: 999');

        $this->service->generate($this->createUser(), 'sunset', 'image', 999);
    }

    public function testSuccessfulImageGenerationWithDataUrl(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel();
        $this->setUpModelResolution(42, $model);

        $pngHeader = base64_encode("\x89PNG\r\n\x1a\n".str_repeat("\0", 100));
        $this->aiFacade->method('generateImage')->willReturn([
            'images' => ['data:image/png;base64,'.$pngHeader],
            'provider' => 'openai',
            'model' => 'dall-e-3',
        ]);

        $result = $this->service->generate($this->createUser(), 'a sunset', 'image', 42);

        self::assertTrue($result['success']);
        self::assertSame('image', $result['file']['type']);
        self::assertSame('image/png', $result['file']['mimeType']);
        self::assertStringStartsWith('/api/v1/files/uploads/', $result['file']['url']);
        self::assertSame('openai', $result['provider']);
    }

    public function testSuccessfulImageGenerationWithB64Json(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel();
        $this->setUpModelResolution(42, $model);

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $b64 = base64_encode($pngData);
        $this->aiFacade->method('generateImage')->willReturn([
            'images' => [['b64_json' => $b64, 'content_type' => 'image/png']],
            'provider' => 'openai',
            'model' => 'gpt-image-1.5',
        ]);

        $result = $this->service->generate($this->createUser(), 'a sunset', 'image', 42);

        self::assertTrue($result['success']);
        self::assertSame('image/png', $result['file']['mimeType']);
    }

    public function testTwoGenerationsInTheSameSecondAreStoredUnderDifferentNames(): void
    {
        $this->allowRateLimit();
        $this->setUpModelResolution(42, $this->createModel());

        $bytes = static fn (int $number): string => "\x89PNG\r\n\x1a\n".'image '.$number;
        $made = 0;
        $this->aiFacade->method('generateImage')->willReturnCallback(
            static function () use (&$made, $bytes): array {
                return ['images' => ['data:image/png;base64,'.base64_encode($bytes(++$made))], 'provider' => 'openai', 'model' => 'dall-e-3'];
            },
        );

        // The clock has one-second steps, so a pair that straddles a tick proves
        // nothing about the name; such a pair is made again.
        do {
            $second = time();
            $first = $this->service->generate($this->createUser(), 'a sunset', 'image', 42);
            $other = $this->service->generate($this->createUser(), 'a sunset', 'image', 42);
        } while (time() !== $second);

        $firstUrl = $first['file']['url'];
        $otherUrl = $other['file']['url'];
        self::assertNotSame($firstUrl, $otherUrl, 'the second file must not take the name of the first');
        self::assertStringContainsString('_'.$second.'_', $firstUrl);
        self::assertStringContainsString('_'.$second.'_', $otherUrl);

        $prefix = '/api/v1/files/uploads/';
        self::assertSame($bytes($made - 1), file_get_contents($this->uploadDir.'/'.substr($firstUrl, strlen($prefix))), 'the first file is still the first image');
        self::assertSame($bytes($made), file_get_contents($this->uploadDir.'/'.substr($otherUrl, strlen($prefix))));
    }

    public function testB64JsonWithoutContentTypeDefaultsToPng(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel();
        $this->setUpModelResolution(42, $model);

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $b64 = base64_encode($pngData);
        $this->aiFacade->method('generateImage')->willReturn([
            'images' => [['b64_json' => $b64]],
        ]);

        $result = $this->service->generate($this->createUser(), 'a sunset', 'image', 42);

        self::assertTrue($result['success']);
        self::assertSame('image/png', $result['file']['mimeType']);
    }

    public function testProviderExceptionPropagates(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel();
        $this->setUpModelResolution(42, $model);

        $this->aiFacade->method('generateImage')
            ->willThrowException(new ProviderException('API quota exhausted', 'openai'));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('API quota exhausted');

        $this->service->generate($this->createUser(), 'sunset', 'image', 42);
    }

    public function testEmptyProviderResultThrowsRuntime(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel();
        $this->setUpModelResolution(42, $model);

        $this->aiFacade->method('generateImage')->willReturn([
            'images' => [],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Provider returned no media');

        $this->service->generate($this->createUser(), 'sunset', 'image', 42);
    }

    public function testATextOnlyImageReplyReachesTheCallerAsTheProviderException(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel('Google', 'gemini-3.1-flash-image', 'Nano Banana 2');
        $this->setUpModelResolution(371, $model);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pic2pic_test_');
        file_put_contents($tmpFile, "\x89PNG\r\n\x1a\n".str_repeat("\0", 50));
        $noImage = ProviderException::noImage('google', 'gemini-3.1-flash-image', '10', 'STOP');
        $this->aiFacade->method('generateImage')->willThrowException($noImage);
        $this->rateLimitService->expects(self::never())->method('recordUsage');

        try {
            $this->service->generateFromImages($this->createUser(), 'Wie viele Fenster?', [$tmpFile], 371);
            self::fail('Expected the provider exception');
        } catch (ProviderException $e) {
            self::assertSame($noImage, $e);
            self::assertSame('10', $e->getContext()['text_response'] ?? null);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testVideoGenerationCallsCorrectFacadeMethod(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel('Google', 'veo-3.1', 'Veo 3.1');
        $this->setUpModelResolution(45, $model);

        $this->aiFacade->expects(self::once())
            ->method('generateVideo')
            ->willReturn([
                'videos' => ['data:video/mp4;base64,'.base64_encode('fake-mp4')],
                'provider' => 'google',
                'model' => 'veo-3.1',
                'resolution' => '1080p',
            ]);
        $this->aiFacade->expects(self::never())->method('startVideoGeneration');

        $result = $this->service->generate($this->createUser(), 'a timelapse', 'video', 45);

        self::assertTrue($result['success']);
        self::assertSame('video', $result['file']['type']);
        self::assertStringContainsString('/api/v1/files/uploads/', $result['file']['url']);
        self::assertArrayNotHasKey('jobId', $result);
        self::assertSame('1080p', $result['resolution']);
    }

    public function testGenerateVideoExposesUsedResolutionInResponseEvenWhenVideosArrayIsStringUrl(): void
    {
        // Regression for Copilot review: $result['videos'][0] can be a plain URL
        // string. We must not array-index it for resolution; the top-level
        // $result['resolution'] from AiFacade::generateVideo() is the source of
        // truth. The endpoint must surface the actually-used resolution back to
        // the client.
        $this->allowRateLimit();
        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Google');
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('text2vid');
        $model->method('getProviderId')->willReturn('veo-3.1');
        $model->method('getName')->willReturn('Veo 3.1 Standard');
        $model->method('getJson')->willReturn([
            'pricing_mode' => 'per_second',
            'allowed_resolutions' => ['720p', '1080p', '4K'],
            'default_resolution' => '720p',
        ]);
        $this->setUpModelResolution(45, $model);

        $this->aiFacade->expects(self::once())
            ->method('generateVideo')
            ->willReturn([
                'videos' => ['data:video/mp4;base64,'.base64_encode('fake-mp4')],
                'provider' => 'google',
                'model' => 'veo-3.1',
                'resolution' => '1080p',
            ]);

        $result = $this->service->generate($this->createUser(), 'a wide shot', 'video', 45, '1080p');

        self::assertSame('1080p', $result['resolution']);
        self::assertSame('video', $result['file']['type']);
    }

    /**
     * @param list<mixed>          $videos
     * @param array<string, mixed> $expected
     */
    #[DataProvider('videosOfARequest')]
    public function testAVideoMadeInTheRequestIsBilledAtWhatTheProviderCharged(array $videos, array $expected): void
    {
        $this->allowRateLimit();
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn('loopling');
        $model->method('getProviderId')->willReturn('happywan');
        $model->method('getName')->willReturn('HappyWan');
        $model->method('getJson')->willReturn(['default_resolution' => '720p', 'allowed_resolutions' => ['480p', '720p']]);
        $model->method('getActive')->willReturn(1);
        $model->method('getTag')->willReturn('text2vid');
        $this->setUpModelResolution(487, $model);
        $this->aiFacade->method('generateVideo')->willReturn(['videos' => $videos, 'provider' => 'loopling', 'model' => 'happywan', 'resolution' => '720p']);

        $this->rateLimitService->expects(self::once())
            ->method('recordUsage')
            ->with(self::anything(), 'VIDEOS', self::callback(static fn (array $meta): bool => $expected === $meta['media_usage']));

        $this->service->generate($this->createUser(), 'A lake', 'video', 487);
    }

    /**
     * @return iterable<string, array{list<mixed>, array<string, mixed>}>
     */
    public static function videosOfARequest(): iterable
    {
        $address = 'data:video/mp4;base64,'.base64_encode('fake-mp4');
        $catalogPrice = ['duration_seconds' => 8.0, 'resolution' => '720p'];

        yield 'the provider names what it charged' => [[['url' => $address, 'duration' => 8, 'resolution' => '720p', 'provider_cost' => 0.39]], $catalogPrice + ['provider_cost' => 0.39]];
        yield 'the provider names no amount' => [[['url' => $address, 'duration' => 8, 'resolution' => '720p']], $catalogPrice];
        yield 'the video is only its address' => [[$address], $catalogPrice];
    }

    public function testGenerateImageDoesNotIncludeResolutionInResponse(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel();
        $this->setUpModelResolution(42, $model);

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $this->aiFacade->method('generateImage')->willReturn([
            'images' => ['data:image/png;base64,'.base64_encode($pngData)],
        ]);

        $result = $this->service->generate($this->createUser(), 'sunset', 'image', 42);

        self::assertArrayNotHasKey('resolution', $result);
    }

    public function testRecordsUsageAfterSuccess(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel();
        $this->setUpModelResolution(42, $model);

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $this->aiFacade->method('generateImage')->willReturn([
            'images' => ['data:image/png;base64,'.base64_encode($pngData)],
        ]);

        $this->rateLimitService->expects(self::once())
            ->method('recordUsage')
            ->with(
                self::anything(),
                'IMAGES',
                self::callback(fn (array $meta) => 'openai' === $meta['provider'] && 42 === $meta['model_id']),
            );

        $this->service->generate($this->createUser(), 'sunset', 'image', 42);
    }

    // ==================== Pic2pic Tests ====================

    public function testPic2picEmptyPromptThrowsInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Prompt is required');

        $this->service->generateFromImages($this->createUser(), '  ', ['/tmp/a.png']);
    }

    public function testPic2picNoImagesThrowsInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('1 or 2 images are required');

        $this->service->generateFromImages($this->createUser(), 'combine these', []);
    }

    public function testPic2picTooManyImagesThrowsInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('1 or 2 images are required');

        $this->service->generateFromImages($this->createUser(), 'combine these', ['/tmp/a.png', '/tmp/b.png', '/tmp/c.png']);
    }

    public function testPic2picMissingImageFileThrowsInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Uploaded image not found/i');

        $this->service->generateFromImages($this->createUser(), 'combine', ['/tmp/nonexistent_pic2pic_test.png']);
    }

    public function testPic2picPassesImagesToFacadeViaOptions(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel('OpenAI', 'gpt-image-1.5', 'GPT Image 1.5');
        $this->setUpModelResolution(151, $model);

        // Create real temp files
        $tmpFile1 = tempnam(sys_get_temp_dir(), 'pic2pic_test_');
        $tmpFile2 = tempnam(sys_get_temp_dir(), 'pic2pic_test_');
        file_put_contents($tmpFile1, "\x89PNG\r\n\x1a\n".str_repeat("\0", 50));
        file_put_contents($tmpFile2, "\x89PNG\r\n\x1a\n".str_repeat("\0", 50));

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $this->aiFacade->expects(self::once())
            ->method('generateImage')
            ->with(
                'put object from image 1 into scene of image 2',
                self::anything(),
                self::callback(fn (array $opts) => isset($opts['images']) && 2 === \count($opts['images'])),
            )
            ->willReturn([
                'images' => ['data:image/png;base64,'.base64_encode($pngData)],
                'provider' => 'openai',
                'model' => 'gpt-image-1.5',
            ]);

        $result = $this->service->generateFromImages(
            $this->createUser(),
            'put object from image 1 into scene of image 2',
            [$tmpFile1, $tmpFile2],
            151,
        );

        self::assertTrue($result['success']);
        self::assertSame('image', $result['file']['type']);
        self::assertSame('image/png', $result['file']['mimeType']);
        self::assertSame('openai', $result['provider']);

        @unlink($tmpFile1);
        @unlink($tmpFile2);
    }

    public function testPic2picBillsTheSizeTheModelRendered(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel('OpenAI', 'gpt-image-1.5', 'GPT Image 1.5');
        $this->setUpModelResolution(151, $model);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pic2pic_test_');
        file_put_contents($tmpFile, "\x89PNG\r\n\x1a\n".str_repeat("\0", 50));

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $this->aiFacade->method('generateImage')->willReturn([
            'images' => [['url' => 'data:image/png;base64,'.base64_encode($pngData), 'size' => '1536x1024']],
            'provider' => 'openai',
            'model' => 'gpt-image-1.5',
        ]);

        $this->rateLimitService->expects(self::once())
            ->method('recordUsage')
            ->with(
                self::anything(),
                'IMAGES',
                self::callback(static fn (array $meta): bool => ['images' => 1.0, 'quality' => 'high', 'size' => '1536x1024'] === $meta['media_usage']),
            );

        $this->service->generateFromImages($this->createUser(), 'add muntins to the left window', [$tmpFile], 151);

        @unlink($tmpFile);
    }

    public function testPic2picWithSingleImage(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel('Google', 'gemini-3.1-flash-image-preview', 'Nano Banana 2');
        $this->setUpModelResolution(173, $model);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pic2pic_test_');
        file_put_contents($tmpFile, "\x89PNG\r\n\x1a\n".str_repeat("\0", 50));

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $this->aiFacade->expects(self::once())
            ->method('generateImage')
            ->with(
                'transform this into watercolor',
                self::anything(),
                self::callback(fn (array $opts) => isset($opts['images']) && 1 === \count($opts['images'])),
            )
            ->willReturn([
                'images' => ['data:image/png;base64,'.base64_encode($pngData)],
                'provider' => 'google',
                'model' => 'gemini-3.1-flash-image-preview',
            ]);

        $result = $this->service->generateFromImages(
            $this->createUser(),
            'transform this into watercolor',
            [$tmpFile],
            173,
        );

        self::assertTrue($result['success']);
        self::assertSame('google', $result['provider']);

        @unlink($tmpFile);
    }

    public function testPic2picUsesPic2picCapabilityFallback(): void
    {
        $this->allowRateLimit();

        // Mock the fallback to return Nano Banana 2 (190)
        $this->modelConfigService->expects(self::once())
            ->method('getDefaultModel')
            ->with('PIC2PIC', self::anything())
            ->willReturn(190);

        $model = $this->createModel('Google', 'gemini-3.1-flash-image-preview', 'Nano Banana 2');
        $this->setUpModelResolution(190, $model);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pic2pic_test_');
        file_put_contents($tmpFile, "\x89PNG\r\n\x1a\n".str_repeat("\0", 50));

        $pngData = "\x89PNG\r\n\x1a\n".str_repeat("\0", 100);
        $this->aiFacade->expects(self::once())
            ->method('generateImage')
            ->willReturn([
                'images' => ['data:image/png;base64,'.base64_encode($pngData)],
                'provider' => 'google',
                'model' => 'gemini-3.1-flash-image-preview',
            ]);

        $result = $this->service->generateFromImages(
            $this->createUser(),
            'transform this into watercolor',
            [$tmpFile],
            null, // No model ID provided, should trigger fallback
        );

        self::assertTrue($result['success']);
        self::assertSame('google', $result['provider']);

        @unlink($tmpFile);
    }

    public function testPic2picProviderExceptionPropagates(): void
    {
        $this->allowRateLimit();
        $model = $this->createModel();
        $this->setUpModelResolution(42, $model);

        $tmpFile = tempnam(sys_get_temp_dir(), 'pic2pic_test_');
        file_put_contents($tmpFile, "\x89PNG\r\n\x1a\n".str_repeat("\0", 50));

        $this->aiFacade->method('generateImage')
            ->willThrowException(new ProviderException('Content policy violation', 'openai'));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Content policy violation');

        try {
            $this->service->generateFromImages($this->createUser(), 'combine', [$tmpFile], 42);
        } finally {
            @unlink($tmpFile);
        }
    }

    // ==================== Size and aspect ratio ====================

    /** A real 3x2 PNG, so the stored file can be measured. */
    private function pngDataUrl(int $width = 3, int $height = 2): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    public function testWithoutAFrameTheProviderGetsTheSquareDefaultAndNoRatio(): void
    {
        $this->allowRateLimit();
        $this->setUpModelResolution(42, $this->createModel());

        $this->aiFacade->expects(self::once())
            ->method('generateImage')
            ->with('sunset', 1, self::callback(static fn (array $o): bool => '1024x1024' === $o['size'] && !array_key_exists('aspect_ratio', $o)))
            ->willReturn(['images' => [$this->pngDataUrl()]]);

        $this->service->generate($this->createUser(), 'sunset', 'image', 42);
    }

    public function testARequestedSizeReachesTheProviderWithItsRatio(): void
    {
        $this->allowRateLimit();
        $this->setUpModelResolution(42, $this->createModel());

        $this->aiFacade->expects(self::once())
            ->method('generateImage')
            ->with('sunset', 1, self::callback(static fn (array $o): bool => '1024x1536' === $o['size'] && '2:3' === $o['aspect_ratio']))
            ->willReturn(['images' => [$this->pngDataUrl()]]);

        $this->service->generate($this->createUser(), 'sunset', 'image', 42, null, ImageFrame::ofSize('1024x1536'));
    }

    public function testAutoReachesTheProviderAsAuto(): void
    {
        $this->allowRateLimit();
        $this->setUpModelResolution(42, $this->createModel());

        $this->aiFacade->expects(self::once())
            ->method('generateImage')
            ->with('sunset', 1, self::callback(static fn (array $o): bool => 'auto' === $o['size'] && !array_key_exists('aspect_ratio', $o)))
            ->willReturn(['images' => [$this->pngDataUrl()]]);

        $this->service->generate($this->createUser(), 'sunset', 'image', 42, null, ImageFrame::ofSize('auto'));
    }

    public function testTheAnswerAndTheBillCarryTheSizeOfTheStoredFileNotTheRequestedOne(): void
    {
        $this->allowRateLimit();
        $this->setUpModelResolution(42, $this->createModel());
        $this->aiFacade->method('generateImage')->willReturn(['images' => [$this->pngDataUrl(30, 40)]]);

        $this->rateLimitService->expects(self::once())
            ->method('recordUsage')
            ->with(
                self::anything(),
                'IMAGES',
                self::callback(static fn (array $meta): bool => ['images' => 1.0, 'quality' => 'standard', 'size' => '30x40'] === $meta['media_usage']),
            );

        $result = $this->service->generate($this->createUser(), 'sunset', 'image', 42, null, ImageFrame::ofSize('1024x1536'));

        self::assertSame('30x40', $result['size']);
    }

    public function testAFileThatCannotBeMeasuredHasNoSizeAndIsBilledAsTheDefault(): void
    {
        $this->allowRateLimit();
        $this->setUpModelResolution(42, $this->createModel());
        $this->aiFacade->method('generateImage')->willReturn([
            'images' => ['data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\n".str_repeat("\0", 100))],
        ]);

        $this->rateLimitService->expects(self::once())
            ->method('recordUsage')
            ->with(self::anything(), 'IMAGES', self::callback(static fn (array $meta): bool => '1024x1024' === $meta['media_usage']['size']));

        $result = $this->service->generate($this->createUser(), 'sunset', 'image', 42);

        self::assertArrayNotHasKey('size', $result);
    }
}
