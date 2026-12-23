<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Service;

use App\AI\Credential\HiggsfieldCredentialResolver;
use App\AI\Exception\ProviderException;
use App\AI\Health\ModelHealthRecorder;
use App\AI\Interface\MeteredVisionProviderInterface;
use App\AI\Interface\VisionProviderInterface;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Service\AiFacade;
use App\AI\Service\AiVisionExecutor;
use App\AI\Service\ProviderRegistry;
use App\AI\Vision\VisionReply;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Email\InternalEmailService;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Infrastructure\CircuitBreaker;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\RateLimitService;
use App\Service\Usage\AiUsageSpecBuilder;
use App\Service\Usage\RecordedUsage;
use App\Service\Usage\TranscriptionUsageRecorder;
use App\Service\Usage\VisionUsageMeter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Regression tests for AiFacade::analyzeImage() provider/model selection.
 *
 * Covers PR #923 (PIC2TEXT honoured) plus the Copilot follow-ups: the
 * per-candidate option scrub so a model string intended for provider A is
 * never forwarded to fallback provider B.
 */
class AiFacadeAnalyzeImageTest extends TestCase
{
    private ProviderRegistry&MockObject $registry;
    private ModelConfigService&MockObject $modelConfig;
    private CircuitBreaker&MockObject $circuitBreaker;
    private UserUploadPathBuilder&MockObject $pathBuilder;
    private AiFacade $facade;

    protected function setUp(): void
    {
        $this->registry = $this->createMock(ProviderRegistry::class);
        $this->modelConfig = $this->createMock(ModelConfigService::class);
        $this->circuitBreaker = $this->createMock(CircuitBreaker::class);
        $this->pathBuilder = $this->createMock(UserUploadPathBuilder::class);

        // Pass-through circuit breaker: just invoke the callback.
        $this->circuitBreaker->method('execute')
            ->willReturnCallback(fn (callable $cb) => $cb());

        $this->facade = new AiFacade(
            $this->registry,
            $this->modelConfig,
            $this->circuitBreaker,
            new NullLogger(),
            $this->pathBuilder,
            $this->createMock(DiscordNotificationService::class),
            $this->createMock(InternalEmailService::class),
            $this->createMock(CacheInterface::class),
            $this->createMock(CacheItemPoolInterface::class),
            $this->createMock(HiggsfieldCredentialResolver::class),
            $this->createMock(TranscriptionUsageRecorder::class),
            $this->createMock(ModelHealthRecorder::class),
            '/tmp'
        );
    }

    public function testAnalyzeImageHonoursPic2TextProviderAndModel(): void
    {
        $this->modelConfig->expects(self::any())->method('resolveVisionDefault')
            ->with(42)
            ->willReturn([
                'provider' => 'groq',
                'model' => 'qwen/qwen3.6-27b',
                'model_id' => 123,
            ]);

        $this->registry->method('getAvailableProviders')
            ->willReturn(['groq']);

        $groq = $this->mockVisionProvider('groq');
        $groq->expects($this->once())
            ->method('explainImage')
            ->with(
                'image.jpg',
                'describe',
                $this->callback(function (array $opts): bool {
                    return 'groq' === $opts['provider']
                        && 'qwen/qwen3.6-27b' === $opts['model'];
                })
            )
            ->willReturn('a cat');

        $this->registry->expects(self::any())->method('getVisionProvider')
            ->with('groq', $this->anything())
            ->willReturn($groq);

        $result = $this->facade->analyzeImage('image.jpg', 'describe', 42);

        $this->assertSame('a cat', $result['content']);
        $this->assertSame('groq', $result['provider']);
        $this->assertSame('qwen/qwen3.6-27b', $result['model']);
    }

    public function testAnalyzeImageDoesNotLeakPic2TextModelToFallbackProvider(): void
    {
        $this->modelConfig->expects(self::any())->method('resolveVisionDefault')
            ->with(42)
            ->willReturn([
                'provider' => 'groq',
                'model' => 'qwen/qwen3.6-27b',
                'model_id' => 123,
            ]);

        $this->registry->method('getAvailableProviders')
            ->willReturn(['openai']);

        $groq = $this->mockVisionProvider('groq');
        $groq->method('explainImage')
            ->willThrowException(new ProviderException('boom', 'groq'));

        $openai = $this->mockVisionProvider('openai');
        $openai->method('getDefaultModels')->willReturn(['vision' => 'gpt-6-luna']);
        $openai->expects($this->once())
            ->method('explainImage')
            ->with(
                'image.jpg',
                'describe',
                $this->callback(function (array $opts): bool {
                    // Crucial: the Groq model string must NOT be sent to OpenAI,
                    // otherwise OpenAI 400s on an unknown model id.
                    return 'openai' === $opts['provider']
                        && !array_key_exists('model', $opts);
                })
            )
            ->willReturn('a cat (via openai)');

        $this->registry->method('getVisionProvider')
            ->willReturnCallback(fn (string $name) => match (strtolower($name)) {
                'groq' => $groq,
                'openai' => $openai,
                default => throw new ProviderException("Unknown: $name", 'test'),
            });

        $result = $this->facade->analyzeImage('image.jpg', 'describe', 42);

        $this->assertSame('a cat (via openai)', $result['content']);
        $this->assertSame('openai', $result['provider']);
        // The row is billed for the model that answered: OpenAI's own vision default.
        $this->assertSame('gpt-6-luna', $result['model']);
    }

    public function testAnalyzeImageFallsThroughWhenPic2TextModelRowIsMissing(): void
    {
        // PIC2TEXT row exists but the referenced BMODELS row is gone (e.g. catalog
        // reshuffle): provider lookup returns null. We must NOT fail — we should
        // fall back to the capability-level default provider chain.
        $this->modelConfig->expects(self::any())->method('resolveVisionDefault')
            ->with(42)
            ->willReturn([
                'provider' => 'anthropic',
                'model' => null,
                'model_id' => null,
            ]);

        $this->registry->method('getAvailableProviders')
            ->willReturn(['anthropic']);

        $anthropic = $this->mockVisionProvider('anthropic');
        $anthropic->expects($this->once())
            ->method('explainImage')
            ->with(
                'image.jpg',
                'describe',
                $this->callback(function (array $opts): bool {
                    return 'anthropic' === $opts['provider']
                        // No stale PIC2TEXT model string leaks through.
                        && !array_key_exists('model', $opts);
                })
            )
            ->willReturn('a cat (via anthropic)');

        $this->registry->expects(self::any())->method('getVisionProvider')
            ->with('anthropic', $this->anything())
            ->willReturn($anthropic);

        $result = $this->facade->analyzeImage('image.jpg', 'describe', 42);

        $this->assertSame('a cat (via anthropic)', $result['content']);
        $this->assertSame('anthropic', $result['provider']);
    }

    public function testAnalyzeImageRespectsExplicitProviderOverPic2Text(): void
    {
        // When the caller passes an explicit provider, PIC2TEXT must NOT override it.
        // resolveVisionDefault is therefore never consulted.
        $this->modelConfig->expects($this->never())->method('resolveVisionDefault');

        $this->registry->method('getAvailableProviders')
            ->willReturn(['openai']);

        $openai = $this->mockVisionProvider('openai');
        $openai->expects($this->once())
            ->method('explainImage')
            ->with(
                'image.jpg',
                'describe',
                $this->callback(function (array $opts): bool {
                    return 'openai' === $opts['provider']
                        && 'gpt-4o' === $opts['model'];
                })
            )
            ->willReturn('a cat');

        $this->registry->expects(self::any())->method('getVisionProvider')
            ->with('openai', $this->anything())
            ->willReturn($openai);

        $result = $this->facade->analyzeImage(
            'image.jpg',
            'describe',
            42,
            ['provider' => 'openai', 'model' => 'gpt-4o']
        );

        $this->assertSame('openai', $result['provider']);
        $this->assertSame('gpt-4o', $result['model']);
    }

    public function testAMeteredProviderHandsItsTokensBackWithTheAnswer(): void
    {
        $this->modelConfig->method('resolveVisionDefault')->willReturn(['provider' => 'openai', 'model' => 'gpt-4o', 'model_id' => 7]);
        $this->registry->method('getAvailableProviders')->willReturn([]);

        $openai = $this->createMock(MeteredVisionProviderInterface::class);
        $openai->method('getName')->willReturn('openai');
        $openai->expects($this->never())->method('explainImage');
        $openai->expects($this->once())->method('explainImageMetered')
            ->willReturn(new VisionReply('a cat', ['prompt_tokens' => 900, 'completion_tokens' => 3, 'total_tokens' => 903]));
        $this->registry->method('getVisionProvider')->willReturn($openai);

        $result = $this->facade->analyzeImage('image.jpg', 'describe', 42);

        $this->assertSame('a cat', $result['content']);
        $this->assertSame(['prompt_tokens' => 900, 'completion_tokens' => 3, 'total_tokens' => 903], $result['usage']);
        $this->assertArrayNotHasKey('facade_charged_cost', $result, 'A facade built without a vision meter does not meter.');
    }

    /**
     * A caller stores, searches or shows `content`, so it holds the answer
     * without the reasoning. The usage row keeps the whole reply, because
     * the provider bills the reasoning too.
     */
    #[DataProvider('repliesWithReasoning')]
    public function testTheReasoningOfTheModelIsMeteredButNotHandedToTheCaller(string $reply, string $content, bool $cut): void
    {
        $this->modelConfig->method('resolveVisionDefault')->willReturn(['provider' => 'groq', 'model' => 'qwen/qwen3.6-27b', 'model_id' => 7]);
        $this->registry->method('getAvailableProviders')->willReturn([]);
        $groq = $this->mockVisionProvider('groq');
        $groq->method('explainImage')->willReturn($reply);
        $this->registry->method('getVisionProvider')->willReturn($groq);

        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->createStub(User::class));
        $metered = null;
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('recordUsage')->willReturnCallback(static function (User $user, string $action, array $metadata) use (&$metered): RecordedUsage {
            $metered = $metadata['response_text'];

            return new RecordedUsage('0.000000', '0.000000', 0, 0, 0);
        });
        $executor = new AiVisionExecutor($this->registry, $this->modelConfig, new AiCallPipeline(), new NullLogger(), new VisionUsageMeter($limits, $users, $this->createStub(AiUsageSpecBuilder::class), new NullLogger()));

        $result = $executor->analyzeImage('image.jpg', 'describe', 42);

        self::assertSame($content, $result['content']);
        self::assertSame($cut, $result['answer_cut']);
        self::assertSame($reply, $metered);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function repliesWithReasoning(): iterable
    {
        yield 'reasoning, then the answer' => ["<think>planning the OCR</think>\n\nGUTSCHEIN\nVON 100,- €", "GUTSCHEIN\nVON 100,- €", false];
        yield 'cut at the token limit while reasoning' => ['<think>planning the', '', true];
        yield 'reasoning that found nothing to say' => ['<think>an empty page</think>', '', false];
    }

    private function mockVisionProvider(string $name): VisionProviderInterface&MockObject
    {
        $provider = $this->createMock(VisionProviderInterface::class);
        $provider->method('getName')->willReturn($name);

        return $provider;
    }
}
