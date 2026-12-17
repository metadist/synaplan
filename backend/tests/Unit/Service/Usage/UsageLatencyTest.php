<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\AI\Credential\HiggsfieldCredentialResolver;
use App\AI\Health\ModelHealthRecorder;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Interface\VisionProviderInterface;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallOutcome;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\AiCallResult;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCallTimings;
use App\AI\Pipeline\AiCapability;
use App\AI\Service\AiFacade;
use App\AI\Service\ProviderRegistry;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUsageRecorder;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Email\InternalEmailService;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Infrastructure\CircuitBreaker;
use App\Service\Infrastructure\PerfTimer;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\RateLimitService;
use App\Service\Usage\AiChatUsageMeter;
use App\Service\Usage\AiUsageSpecBuilder;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\RecordedUsage;
use App\Service\Usage\TranscriptionUsageRecorder;
use App\Service\Usage\UsageStatsService;
use App\Service\Usage\UsageTaximeterConfig;
use App\Service\Usage\VisionUsageMeter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * "My usage" and the admin's average latency read BUSELOG.BLATENCY. Every AI
 * call the facade makes stores how long its provider took, and a streamed web
 * turn stores how long the person waited. Each provider here takes a known
 * minimum time, so a row that stores 0 or a made-up 1 fails.
 */
final class UsageLatencyTest extends TestCase
{
    private const USER_ID = 7;

    private const PROVIDER_MS = 5;

    /** @var list<array{action: string, metadata: array<string, mixed>}> */
    private array $rows = [];

    private RateLimitService $limits;

    protected function setUp(): void
    {
        LegacyUsageWriter::bind(null);
        $this->rows = [];
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('recordUsage')->willReturnCallback(function (User $user, string $action, array $metadata): RecordedUsage {
            $this->rows[] = ['action' => $action, 'metadata' => $metadata];

            return new RecordedUsage('0.000000', '0.000000', 0, 0, 0);
        });
        $this->limits = $limits;
    }

    protected function tearDown(): void
    {
        LegacyUsageWriter::bind(null);
    }

    public function testAMeasuredCallIsAtLeastOneWholeMillisecondAndAnUnmeasuredOneIsZero(): void
    {
        self::assertSame(0, (new AiCallTimings())->latencyMs());
        self::assertSame(1, (new AiCallTimings(providerMs: 0.2))->latencyMs());
        self::assertSame(1841, (new AiCallTimings(providerMs: 1840.5))->latencyMs());
    }

    public function testAChatCallStoresHowLongTheProviderTook(): void
    {
        $provider = $this->chatProvider();
        $provider->method('chat')->willReturnCallback(static function (): array {
            usleep(self::PROVIDER_MS * 1000);

            return ['content' => 'Hi', 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4]];
        });

        $result = $this->facade($this->chatRegistry($provider))->chat('Hello', self::USER_ID, ['provider' => 'openai', 'model' => 'gpt-4o', 'model_id' => 12]);

        self::assertSame('Hi', $result['content']);
        self::assertArrayNotHasKey(AiChatUsageMeter::LATENCY_MS, $result, 'The measurement goes onto the row, not to the caller.');
        self::assertSame([AiChatUsageMeter::ACTION], array_column($this->rows, 'action'));
        self::assertGreaterThanOrEqual(self::PROVIDER_MS, $this->rows[0]['metadata']['latency']);
    }

    public function testAStreamedChatStoresTheWholeStreamNotOnlyTheFirstToken(): void
    {
        $provider = $this->chatProvider();
        $provider->method('chatStream')->willReturnCallback(static function (array $messages, callable $callback): array {
            $callback('Hel');
            usleep(self::PROVIDER_MS * 1000);
            $callback('lo');

            return ['usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5]];
        });

        $result = $this->facade($this->chatRegistry($provider))->chatStream('Hello', static function (): void {}, self::USER_ID, ['provider' => 'openai', 'model' => 'gpt-4o', 'model_id' => 12]);

        self::assertSame('Hello', $result['content']);
        self::assertSame([AiChatUsageMeter::ACTION], array_column($this->rows, 'action'));
        self::assertGreaterThanOrEqual(self::PROVIDER_MS, $this->rows[0]['metadata']['latency']);
    }

    public function testAnImageAnalysisStoresHowLongTheProviderTook(): void
    {
        $vision = $this->createStub(VisionProviderInterface::class);
        $vision->method('getName')->willReturn('openai');
        $vision->method('getDefaultModels')->willReturn(['vision' => 'gpt-4o']);
        $vision->method('explainImage')->willReturnCallback(static function (): string {
            usleep(self::PROVIDER_MS * 1000);

            return 'a cat';
        });
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getVisionProvider')->willReturn($vision);
        $registry->method('getAvailableProviders')->willReturn([]);

        $result = $this->facade($registry)->analyzeImage('photo.png', 'describe', self::USER_ID, ['provider' => 'openai', 'model' => 'gpt-4o', 'model_id' => 12]);

        self::assertSame('a cat', $result['content']);
        self::assertSame(['VISION'], array_column($this->rows, 'action'));
        self::assertGreaterThanOrEqual(self::PROVIDER_MS, $this->rows[0]['metadata']['latency']);
    }

    public function testTheUsageHookStoresTheProviderTimeOfAChatAndLeavesAnEmbeddingUntimedAsTheMetersDo(): void
    {
        $builder = new AiUsageSpecBuilder($this->createStub(CostCalculationService::class), $this->limits, $this->createStub(ModelRepository::class));
        $timings = new AiCallTimings(hooksBeforeMs: 300.0, providerMs: 1840.5, hooksAfterMs: 200.0);
        $context = new AiCallContext(userId: self::USER_ID, source: AiCallSource::ChatStream);

        $chat = new AiCall(AiCapability::ChatStream, 'openai', 'gpt-4o', $context, AiCallPayload::chat([['role' => 'user', 'content' => 'Hello']]), AiCallOptions::fromArray(['model_id' => 12], stream: true));
        $spec = $builder->build($chat, new AiCallResult(AiCallOutcome::Ok, ['content' => 'Hi', 'usage' => []], null, $timings));
        self::assertSame(1841, $spec[1]['latency'] ?? null, 'The provider time, without the time of the hooks.');

        $embed = new AiCall(AiCapability::Embed, 'openai', 'text-embedding-3-small', $context, AiCallPayload::embed('Hello'), AiCallOptions::fromArray(['_usage_meta' => ['usage_action' => 'EMBEDDINGS', 'model_id' => 5]]));
        $spec = $builder->build($embed, new AiCallResult(AiCallOutcome::Ok, ['usage' => ['prompt_tokens' => 1, 'total_tokens' => 1]], null, $timings));
        self::assertNotNull($spec);
        self::assertArrayNotHasKey('latency', $spec[1]);
    }

    public function testAStreamedWebTurnStoresHowLongThePersonWaitedForTheAnswer(): void
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($user, 'en'),
            chatId: '3',
            trackId: '4242',
            input: new StreamUserInput('Hello'),
            options: new StreamTurnOptions(),
        );
        $state = new StreamTurnState($turn, new PerfTimer(), ['id' => null, 'name' => null, 'provider' => null]);
        $state->incoming = (new Message())->setUserId(self::USER_ID)->setProviderIndex('WEB')->setText('Hello');
        usleep(self::PROVIDER_MS * 1000);

        $recorder = new StreamUsageRecorder($this->limits, $this->createStub(UsageStatsService::class), $this->createStub(UsageTaximeterConfig::class), $this->createStub(EntityManagerInterface::class));
        $recorder->recordStreamedReply($turn, $state, new Message(), [], [], 'Hi', null);
        // Naming a new chat after the answer is no wait for the answer.
        $recorder->recordStreamedReply($turn, $state, new Message(), [], [], 'Hi', null, 2500.2);

        self::assertSame(['MESSAGES', 'MESSAGES'], array_column($this->rows, 'action'));
        self::assertSame('WEB', $this->rows[0]['metadata']['source']);
        self::assertGreaterThanOrEqual(self::PROVIDER_MS, $this->rows[0]['metadata']['latency']);
        self::assertSame(2501, $this->rows[1]['metadata']['latency']);
    }

    private function chatProvider(): ChatProviderInterface&Stub
    {
        $provider = $this->createStub(ChatProviderInterface::class);
        $provider->method('getName')->willReturn('openai');
        $provider->method('getDefaultModels')->willReturn(['chat' => 'gpt-4o']);

        return $provider;
    }

    private function chatRegistry(ChatProviderInterface $provider): ProviderRegistry
    {
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getChatProvider')->willReturn($provider);

        return $registry;
    }

    private function facade(ProviderRegistry $registry): AiFacade
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        $facade = new AiFacade(
            $registry,
            $this->createStub(ModelConfigService::class),
            $this->createStub(CircuitBreaker::class),
            new NullLogger(),
            $this->createStub(UserUploadPathBuilder::class),
            $this->createStub(DiscordNotificationService::class),
            $this->createStub(InternalEmailService::class),
            $this->createStub(CacheInterface::class),
            $this->createStub(CacheItemPoolInterface::class),
            $this->createStub(HiggsfieldCredentialResolver::class),
            $this->createStub(TranscriptionUsageRecorder::class),
            $this->createStub(ModelHealthRecorder::class),
            '/tmp',
        );
        $facade->setUsageMeter(
            new AiChatUsageMeter($this->limits, $users, $this->createStub(ModelRepository::class), new NullLogger()),
            new VisionUsageMeter($this->limits, $users, $this->createStub(AiUsageSpecBuilder::class), new NullLogger()),
        );
        // The real pipeline with the real clock, without the hooks that need a database.
        $facade->setPipeline(new AiCallPipeline());

        return $facade;
    }
}
