<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Message\Handler;

use App\AI\Service\AiFacade;
use App\Entity\Model;
use App\Entity\User;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\File\ConversationFile;
use App\Service\File\ConversationFileCatalog;
use App\Service\File\ThumbnailService;
use App\Service\Media\GeneratedFileRegistrar;
use App\Service\Media\MediaCancellationStore;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobConfig;
use App\Service\Media\MediaJobDispatcher;
use App\Service\Media\MediaJobMessageSync;
use App\Service\Media\MediaJobService;
use App\Service\Memory\MemoryExtractionDispatcher;
use App\Service\Memory\PendingMemoryExtraction;
use App\Service\Message\Handler\Media\MediaDownloader;
use App\Service\Message\Handler\MediaGenerationHandler;
use App\Service\Message\MediaPromptExtractor;
use App\Service\Message\PerfPipelineFlag;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Tests\Support\MediaGenerationHandlerFactory;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\NativeType;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sprint B: when MEDIA.ASYNC_JOBS_ENABLED and the provider supports async video,
 * MediaGenerationHandler must detach to MediaJobService and return a running
 * placeholder without calling the blocking generateVideo() path.
 */
final class MediaGenerationHandlerAsyncDetachTest extends TestCase
{
    private AiFacade&MockObject $aiFacade;
    private MediaJobConfig&MockObject $mediaJobConfig;
    private MediaJobService&MockObject $mediaJobService;
    private MediaJobDispatcher&MockObject $mediaJobDispatcher;
    private MediaJobMessageSync&MockObject $mediaJobMessageSync;
    private MediaPromptExtractor&MockObject $promptExtractor;
    private ModelConfigService&MockObject $modelConfigService;
    private EntityManagerInterface&MockObject $em;
    private RateLimitService&MockObject $rateLimitService;
    private ConversationFileCatalog&MockObject $conversationFileCatalog;
    private MediaGenerationHandler $handler;

    protected function setUp(): void
    {
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->mediaJobConfig = $this->createMock(MediaJobConfig::class);
        $this->mediaJobService = $this->createMock(MediaJobService::class);
        $this->mediaJobDispatcher = $this->createMock(MediaJobDispatcher::class);
        $this->mediaJobMessageSync = $this->createMock(MediaJobMessageSync::class);
        $this->promptExtractor = $this->createMock(MediaPromptExtractor::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->rateLimitService = $this->createMock(RateLimitService::class);
        $this->conversationFileCatalog = $this->createMock(ConversationFileCatalog::class);

        // Per-user concurrency ceiling. `countActiveForUser` is left to PHPUnit's
        // int default (0) for existing detach paths; the limit test overrides it.
        $this->mediaJobConfig->method('maxActiveJobsPerUser')->willReturn(16);

        $this->handler = MediaGenerationHandlerFactory::build([
            'ai' => $this->aiFacade,
            'models' => $this->modelConfigService,
            'em' => $this->em,
            'extractor' => $this->promptExtractor,
            'downloader' => new MediaDownloader(\Symfony\Component\HttpClient\HttpClient::create()),
            'thumbnails' => $this->createMock(ThumbnailService::class),
            'limits' => $this->rateLimitService,
            'memory' => new PendingMemoryExtraction(
                new MemoryExtractionDispatcher($this->createMock(MessageBusInterface::class), new NullLogger()),
                $this->createMock(PerfPipelineFlag::class),
                new NullLogger(),
                \App\Tests\Support\ProjectWallStub::open(),
            ),
            'cancellation' => $this->createMock(MediaCancellationStore::class),
            'jobConfig' => $this->mediaJobConfig,
            'jobs' => $this->mediaJobService,
            'jobDispatcher' => $this->mediaJobDispatcher,
            'jobSync' => $this->mediaJobMessageSync,
            'registrar' => $this->createMock(GeneratedFileRegistrar::class),
            'gate' => new PremiumFeatureGate(new BillingService('', new StripePriceMap([]))),
            'catalog' => $this->conversationFileCatalog,
            'uploadDir' => sys_get_temp_dir(),
            'publicBaseUrl' => 'https://app.example.test',
            'folders' => null,
            'chat' => null,
        ]);
    }

    public function testAsyncFlagOnDetachesVideoWithoutBlockingProvider(): void
    {
        $message = $this->messageStub();
        $this->bootstrapVideoModel();

        $this->promptExtractor->method('extract')->willReturn([
            'prompt' => 'a cat surfing',
            'media_type' => 'video',
        ]);

        $this->modelConfigService->method('getEffectiveUserIdForMessage')->willReturn(7);
        $this->modelConfigService->method('getDefaultModel')->willReturn(42);

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);

        $this->mediaJobConfig->expects(self::any())->method('isAsyncJobsEnabled')->with(7)->willReturn(true);
        $this->aiFacade->expects(self::any())->method('supportsAsyncVideo')->with('higgsfield')->willReturn(true);

        $job = new MediaJob('job-detach-1');
        $this->mediaJobService->expects(self::once())
            ->method('create')
            ->with(self::callback(static function (array $params): bool {
                return MediaJob::TYPE_VIDEO === ($params['type'] ?? null)
                    && 'higgsfield' === ($params['provider'] ?? null)
                    && 'a cat surfing' === ($params['prompt'] ?? null);
            }))
            ->willReturn($job);

        $this->mediaJobDispatcher->expects(self::once())->method('dispatch')->with($job)->willReturn(true);
        $this->aiFacade->expects(self::never())->method('generateVideo');

        $result = $this->handler->handle(
            $message,
            [],
            ['topic' => 'tools:vid', 'language' => 'en'],
        );

        self::assertSame('running', $result['metadata']['media_job']['state'] ?? null);
        self::assertSame('job-detach-1', $result['metadata']['media_job']['job_id'] ?? null);
        self::assertSame('video', $result['metadata']['media_type'] ?? null);
        self::assertSame('__VIDEO_GENERATING__', $result['content'] ?? null);
    }

    public function testRejectsWhenPerUserConcurrencyLimitReached(): void
    {
        $message = $this->messageStub();
        $this->bootstrapVideoModel();

        $this->promptExtractor->method('extract')->willReturn(['prompt' => 'a cat', 'media_type' => 'video']);
        $this->modelConfigService->method('getEffectiveUserIdForMessage')->willReturn(7);
        $this->modelConfigService->method('getDefaultModel')->willReturn(42);
        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->mediaJobConfig->expects(self::any())->method('isAsyncJobsEnabled')->with(7)->willReturn(true);
        $this->aiFacade->expects(self::any())->method('supportsAsyncVideo')->with('higgsfield')->willReturn(true);

        // At the ceiling: no job is created and the provider is never called.
        $this->mediaJobService->expects(self::any())->method('countActiveForUser')->with(7)->willReturn(16);
        $this->mediaJobService->expects(self::never())->method('create');
        $this->mediaJobDispatcher->expects(self::never())->method('dispatch');
        $this->aiFacade->expects(self::never())->method('generateVideo');

        $result = $this->handler->handle($message, [], ['topic' => 'tools:vid', 'language' => 'en']);

        self::assertNotEmpty($result['content'] ?? null, 'the limit message must be surfaced to the user');
        self::assertArrayNotHasKey('media_job', $result['metadata'] ?? []);
        self::assertNotEmpty($result['metadata']['error'] ?? null);
    }

    public function testDispatchFailureFailsTheJobSynchronouslyAndSurfacesError(): void
    {
        $message = $this->messageStub();
        $this->bootstrapVideoModel();

        $this->promptExtractor->method('extract')->willReturn([
            'prompt' => 'a cat surfing',
            'media_type' => 'video',
        ]);

        $this->modelConfigService->method('getEffectiveUserIdForMessage')->willReturn(7);
        $this->modelConfigService->method('getDefaultModel')->willReturn(42);
        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->mediaJobConfig->expects(self::any())->method('isAsyncJobsEnabled')->with(7)->willReturn(true);
        $this->aiFacade->expects(self::any())->method('supportsAsyncVideo')->with('higgsfield')->willReturn(true);

        $job = new MediaJob('job-detach-fail');
        $this->mediaJobService->method('create')->willReturn($job);

        // Dispatcher rejects (Redis unreachable). The handler must mark the
        // job failed, sync the message, and surface a localized error in the
        // same turn — no empty bubble, no endless poll.
        $this->mediaJobDispatcher->expects(self::once())->method('dispatch')->with($job)->willReturn(false);
        $this->mediaJobService->expects(self::once())->method('markFailed')->with($job, new IsType(NativeType::String))->willReturn(true);
        $this->mediaJobMessageSync->expects(self::once())->method('syncTerminalState')->with($job);
        $this->aiFacade->expects(self::never())->method('generateVideo');

        $result = $this->handler->handle(
            $message,
            [],
            ['topic' => 'tools:vid', 'language' => 'en'],
        );

        self::assertSame('failed', $result['metadata']['media_job']['state'] ?? null);
        self::assertNotEmpty($result['content'] ?? null, 'failure must surface as visible text');
        self::assertNotEmpty($result['metadata']['error'] ?? null);
    }

    public function testAsyncPic2PicDetachCarriesHighQualityInMediaUsage(): void
    {
        // #1315 follow-up: pic2pic generates at quality 'high' (see the
        // $imageOptions default in handleStream), so the billable media_usage
        // serialized onto the async job must say 'high' too — 'standard' would
        // bill the medium tier (~4x cheaper) for a high-tier gpt-image render.
        $tempBase = (string) tempnam(sys_get_temp_dir(), 'p2p');
        $referenceImage = $tempBase.'.png';
        file_put_contents($referenceImage, 'png');

        try {
            $message = $this->messageStub();
            $this->bootstrapImageModel();

            $this->promptExtractor->method('extract')->willReturn([
                'prompt' => 'make it a watercolor painting',
                'media_type' => 'image',
            ]);

            $this->modelConfigService->method('getEffectiveUserIdForMessage')->willReturn(7);
            $this->modelConfigService->method('getDefaultModel')->with('PIC2PIC', 7)->willReturn(42);
            $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
            $this->mediaJobConfig->expects(self::any())->method('isAsyncJobsEnabled')->with(7)->willReturn(true);

            $job = new MediaJob('job-p2p-1');
            $this->mediaJobService->expects(self::once())
                ->method('create')
                ->with(self::callback(static function (array $params): bool {
                    $mediaUsage = $params['options']['media_usage'] ?? [];

                    return MediaJob::TYPE_IMAGE === ($params['type'] ?? null)
                        && 'high' === ($mediaUsage['quality'] ?? null)
                        && '1024x1024' === ($mediaUsage['size'] ?? null)
                        && 1 === ($mediaUsage['images'] ?? null);
                }))
                ->willReturn($job);

            $this->mediaJobDispatcher->expects(self::once())->method('dispatch')->with($job)->willReturn(true);
            $this->aiFacade->expects(self::never())->method('generateImage');

            $result = $this->handler->handleStream(
                $message,
                [],
                ['topic' => 'chat', 'language' => 'en'],
                static function (string $chunk): void {},
                null,
                ['reference_image_paths' => [$referenceImage]],
            );

            self::assertSame('running', $result['metadata']['media_job']['state'] ?? null);
            self::assertSame('image', $result['metadata']['media_type'] ?? null);
        } finally {
            @unlink($referenceImage);
            @unlink($tempBase);
        }
    }

    public function testAsyncFlagOffKeepsBlockingVideoPath(): void
    {
        $message = $this->messageStub();
        $this->bootstrapVideoModel();

        $this->promptExtractor->method('extract')->willReturn([
            'prompt' => 'a cat surfing',
            'media_type' => 'video',
        ]);

        $this->modelConfigService->method('getEffectiveUserIdForMessage')->willReturn(7);
        $this->modelConfigService->method('getDefaultModel')->willReturn(42);

        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);

        $this->mediaJobConfig->expects(self::any())->method('isAsyncJobsEnabled')->with(7)->willReturn(false);
        $this->aiFacade->expects(self::never())->method('supportsAsyncVideo');

        $this->mediaJobService->expects(self::never())->method('create');
        $this->mediaJobDispatcher->expects(self::never())->method('dispatch');

        $this->aiFacade->expects(self::once())
            ->method('generateVideo')
            ->willReturn([
                'videos' => [['url' => 'data:video/mp4;base64,Zm9v']],
                'provider' => 'higgsfield',
                'model' => 'dop',
            ]);

        $result = $this->handler->handle(
            $message,
            [],
            ['topic' => 'tools:vid', 'language' => 'en'],
        );

        self::assertArrayNotHasKey('media_job', $result['metadata'] ?? []);
        self::assertSame('video', $result['metadata']['media_type'] ?? null);
    }

    /**
     * The edit source is resolved BEFORE the prompt is extracted, so the
     * mediamaker writes under "you are editing car-sunset.png, describe only
     * the change". If the extractor then says this is a video after all, that
     * wording must not survive into the video prompt — the picture is dropped
     * AND the prompt is re-extracted without the edit context.
     */
    public function testEditPromptIsReExtractedWhenTheExtractorAsksForAnotherMediaType(): void
    {
        $message = $this->messageStub();
        $this->bootstrapVideoModel();

        $this->conversationFileCatalog->method('build')->willReturn([]);
        $this->conversationFileCatalog->method('latestImage')->willReturn(new ConversationFile(
            'file:6',
            'car-sunset.png',
            ConversationFile::CATEGORY_IMAGE,
            ConversationFile::ORIGIN_GENERATED,
            sys_get_temp_dir().'/car-sunset.png',
            'car-sunset.png',
            6,
        ));

        $optionsPerCall = [];
        $this->promptExtractor->expects(self::exactly(2))
            ->method('extract')
            ->willReturnCallback(static function (
                \App\Entity\Message $message,
                array $thread,
                array $classification,
                array $options = [],
            ) use (&$optionsPerCall): array {
                $optionsPerCall[] = $options;

                return 1 === count($optionsPerCall)
                    ? ['prompt' => 'the same car, keep everything else unchanged', 'media_type' => 'video']
                    : ['prompt' => 'a car driving into the sunset', 'media_type' => 'video'];
            });

        $this->modelConfigService->method('getEffectiveUserIdForMessage')->willReturn(7);
        $this->rateLimitService->method('checkLimit')->willReturn(['allowed' => true]);
        $this->mediaJobConfig->expects(self::any())->method('isAsyncJobsEnabled')->with(7)->willReturn(false);

        // No reference image survives, so this is text-to-video, not img2vid.
        $this->modelConfigService->expects(self::atLeastOnce())
            ->method('getDefaultModel')
            ->with('TEXT2VID', 7)
            ->willReturn(42);

        $usedPrompt = null;
        $this->aiFacade->expects(self::once())
            ->method('generateVideo')
            ->willReturnCallback(static function (string $prompt) use (&$usedPrompt): array {
                $usedPrompt = $prompt;

                return [
                    'videos' => [['url' => 'data:video/mp4;base64,Zm9v']],
                    'provider' => 'higgsfield',
                    'model' => 'dop',
                ];
            });

        $this->handler->handle($message, [], ['topic' => 'chat', 'language' => 'en', 'input_mode' => 'reference_images']);

        self::assertSame('car-sunset.png', $optionsPerCall[0]['media_edit_source_name'] ?? null);
        self::assertArrayNotHasKey('media_edit_source_name', $optionsPerCall[1]);
        self::assertSame('a car driving into the sunset', $usedPrompt);
    }

    private function bootstrapImageModel(): void
    {
        $user = $this->createMock(User::class);
        $userRepo = $this->createMock(EntityRepository::class);
        $userRepo->method('find')->willReturn($user);

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('OpenAI');
        $model->method('getProviderId')->willReturn('gpt-image-1.5');
        $model->method('getName')->willReturn('GPT Image 1.5');
        $model->method('getJson')->willReturn(['pricing_mode' => 'per_image']);

        $modelRepo = $this->createMock(EntityRepository::class);
        $modelRepo->expects(self::any())->method('find')->with(42)->willReturn($model);

        $this->em->method('getRepository')->willReturnMap([
            [User::class, $userRepo],
            [Model::class, $modelRepo],
        ]);
    }

    private function bootstrapVideoModel(): void
    {
        $user = $this->createMock(User::class);
        $userRepo = $this->createMock(EntityRepository::class);
        $userRepo->method('find')->willReturn($user);

        $model = $this->createMock(Model::class);
        $model->method('getService')->willReturn('Higgsfield');
        $model->method('getProviderId')->willReturn('dop');
        $model->method('getName')->willReturn('DoP');
        $model->method('getJson')->willReturn(['default_duration' => 5]);

        $modelRepo = $this->createMock(EntityRepository::class);
        $modelRepo->expects(self::any())->method('find')->with(42)->willReturn($model);

        $this->em->method('getRepository')->willReturnMap([
            [User::class, $userRepo],
            [Model::class, $modelRepo],
        ]);
    }

    private function messageStub(): \App\Entity\Message&MockObject
    {
        $message = $this->createMock(\App\Entity\Message::class);
        $message->method('getUserId')->willReturn(7);
        $message->method('getText')->willReturn('/vid a cat surfing');
        $message->method('getLanguage')->willReturn('en');
        $message->method('getId')->willReturn(1001);
        $message->method('getChat')->willReturn(null);
        $message->method('getFile')->willReturn(0);
        $message->method('getFilePath')->willReturn('');
        $message->method('getFiles')->willReturn(new ArrayCollection());

        return $message;
    }
}
