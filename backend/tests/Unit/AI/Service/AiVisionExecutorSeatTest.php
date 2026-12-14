<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Service;

use App\AI\Exception\ProviderException;
use App\AI\Interface\VisionProviderInterface;
use App\AI\Pipeline\AiCallPipeline;
use App\AI\Pipeline\AiCallRefusedException;
use App\AI\Service\AiVisionExecutor;
use App\AI\Service\ProviderRegistry;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatVisionCall;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\ModelConfigService;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Picture analysis walks a list of providers, and each one further down is
 * called with the model it picks by itself. For an account on a seat with
 * model classes the seat is asked about that model before the call.
 *
 * The providers here are objects of this test that count their calls and
 * answer with their own name. Nothing leaves the process.
 */
final class AiVisionExecutorSeatTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU = 7;
    private const CORE = 8;
    private const PRO = 9;

    /** @var array<string, int> provider name → how often it was called */
    private array $calls = [];

    public function testAProviderThatWouldUseAModelAboveTheSeatIsNotCalled(): void
    {
        // The model of the account cannot answer; the next provider would read the picture with a frontier model.
        $executor = $this->executor(
            providers: ['cheap' => ['model' => 'small-vision', 'fails' => true], 'dear' => ['model' => 'big-vision']],
            rows: ['cheap:small-vision' => 0.5, 'dear:big-vision' => 25.0],
            default: ['provider' => 'cheap', 'model' => 'small-vision', 'model_id' => 1],
        );

        try {
            $executor->analyzeImage('photo.png', 'What is on the picture?', self::EDU);
            self::fail('The provider with the frontier model answered.');
        } catch (ProviderException $e) {
            self::assertNotInstanceOf(AiCallRefusedException::class, $e, 'a provider was called and failed: that is what the caller reads');
        }

        self::assertSame(['cheap' => 1], $this->calls);
    }

    public function testWhenTheSeatReachesNoCandidateTheAnalysisEndsAsARefusedCallAndNoProviderIsCalled(): void
    {
        $executor = $this->executor(
            providers: ['dear' => ['model' => 'big-vision'], 'unlisted' => ['model' => 'house-vision']],
            rows: ['dear:big-vision' => 25.0],
            default: ['provider' => 'dear', 'model' => null, 'model_id' => null],
        );

        try {
            $executor->analyzeImage('photo.png', 'What is on the picture?', self::EDU);
            self::fail('A provider answered.');
        } catch (AiCallRefusedException $e) {
            self::assertSame('policy', $e->refusalReason);
            self::assertInstanceOf(ModelNotInPlanException::class, $e->getPrevious());
            self::assertStringContainsString('is not included in your plan', $e->getMessage());
        }

        self::assertSame([], $this->calls, 'no provider call');
    }

    public function testAModelWithoutARowIsRegular(): void
    {
        $providers = ['unlisted' => ['model' => 'house-vision']];
        $default = ['provider' => 'unlisted', 'model' => null, 'model_id' => null];

        $core = $this->executor($providers, [], $default)->analyzeImage('photo.png', 'x', self::CORE);
        self::assertSame('unlisted', $core['provider']);
        self::assertSame('house-vision', $core['model']);

        $this->calls = [];
        $this->expectException(AiCallRefusedException::class);
        try {
            $this->executor($providers, [], $default)->analyzeImage('photo.png', 'x', self::EDU);
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    public function testTheNextProviderWithAModelTheSeatReachesAnswers(): void
    {
        $executor = $this->executor(
            providers: ['dear' => ['model' => 'big-vision'], 'cheap' => ['model' => 'small-vision']],
            rows: ['dear:big-vision' => 25.0, 'cheap:small-vision' => 0.5],
            default: ['provider' => 'dear', 'model' => null, 'model_id' => null],
        );

        $result = $executor->analyzeImage('photo.png', 'x', self::EDU);

        self::assertSame('cheap', $result['provider']);
        self::assertSame('small-vision', $result['model']);
        self::assertSame(['cheap' => 1], $this->calls);
    }

    public function testAChatRowStandsInForAProviderWithoutAVisionRow(): void
    {
        $executor = $this->executor(
            providers: ['dear' => ['model' => 'big-chat']],
            rows: [],
            default: ['provider' => 'dear', 'model' => null, 'model_id' => null],
            chatRows: ['dear:big-chat' => 25.0],
        );

        $this->expectException(AiCallRefusedException::class);
        $executor->analyzeImage('photo.png', 'x', self::CORE);
    }

    /** @return iterable<string, array{float, float, int, bool}> */
    public static function twoRowsOfOneModel(): iterable
    {
        yield 'a basic vision row beside a frontier chat row: inside EDU' => [0.5, 25.0, self::EDU, true];
        yield 'a frontier vision row beside a basic chat row: above EDU' => [25.0, 0.5, self::EDU, false];
        yield 'a regular vision row beside a frontier chat row: inside CORE' => [5.0, 25.0, self::CORE, true];
        yield 'a frontier vision row beside a regular chat row: above CORE' => [25.0, 5.0, self::CORE, false];
    }

    #[DataProvider('twoRowsOfOneModel')]
    public function testOfTwoRowsOfOneModelTheVisionRowDecidesTheClass(float $visionPrice, float $chatPrice, int $userId, bool $reached): void
    {
        // One model, listed once to read pictures and once to chat, at two prices.
        $executor = $this->executor(
            providers: ['dual' => ['model' => 'dual-model']],
            rows: ['dual:dual-model' => $visionPrice],
            default: ['provider' => 'dual', 'model' => 'dual-model', 'model_id' => 1],
            chatRows: ['dual:dual-model' => $chatPrice],
        );

        try {
            $result = $executor->analyzeImage('photo.png', 'What is on the picture?', $userId);
            self::assertTrue($reached, 'the provider answered');
            self::assertSame('dual-model', $result['model']);
        } catch (AiCallRefusedException $refused) {
            self::assertFalse($reached, $refused->getMessage());
            self::assertInstanceOf(ModelNotInPlanException::class, $refused->getPrevious());
        }

        self::assertSame($reached ? ['dual' => 1] : [], $this->calls);
    }

    /** @return iterable<string, array{array<string, string>, bool, ?int}> */
    public static function whereTheRuleDoesNotAct(): iterable
    {
        yield 'the switch is off' => [[BillingSetting::SEAT_MODEL_RULES->value => 'false'], true, self::EDU];
        yield 'no Stripe billing' => [[], false, self::EDU];
        yield 'a level without a limit' => [[], true, self::PRO];
        yield 'a caller without an account' => [[], true, null];
    }

    /**
     * @param array<string, string> $stored
     */
    #[DataProvider('whereTheRuleDoesNotAct')]
    public function testWhereTheRuleDoesNotActTheFirstProviderAnswersAndNoRowIsLookedUp(array $stored, bool $billing, ?int $userId): void
    {
        $rows = $this->createMock(ModelRepository::class);
        $rows->expects(self::never())->method('findIdByServiceProviderIdAndTag');
        $rows->expects(self::never())->method('find');
        $seat = new SeatVisionCall($this->seatModelPolicy(stored: $stored, billing: $billing, levels: [self::EDU => 'EDU', self::PRO => 'PRO']), $rows);
        $executor = $this->executor(
            providers: ['dear' => ['model' => 'big-vision'], 'cheap' => ['model' => 'small-vision']],
            rows: [],
            default: ['provider' => 'dear', 'model' => null, 'model_id' => null],
            seat: $seat,
        );

        $result = $executor->analyzeImage('photo.png', 'x', $userId);

        self::assertSame('dear', $result['provider']);
        self::assertSame(['dear' => 1], $this->calls);
    }

    public function testAnExecutorBuiltWithoutTheSeatCallsAsBefore(): void
    {
        $registry = $this->registry(['dear' => ['model' => 'big-vision']]);
        $config = $this->createStub(ModelConfigService::class);
        $config->method('resolveVisionDefault')->willReturn(['provider' => 'dear', 'model' => null, 'model_id' => null]);

        $result = (new AiVisionExecutor($registry, $config, new AiCallPipeline(), new NullLogger()))->analyzeImage('photo.png', 'x', self::EDU);

        self::assertSame('dear', $result['provider']);
    }

    /**
     * @param array<string, array{model: string, fails?: bool}>       $providers in the order the registry lists them
     * @param array<string, float>                                    $rows      `provider:model` → output price of its vision row
     * @param array{provider: string, model: ?string, model_id: ?int} $default   the vision default of the account
     * @param array<string, float>                                    $chatRows  `provider:model` → output price of its chat row
     */
    private function executor(array $providers, array $rows, array $default, ?SeatVisionCall $seat = null, array $chatRows = []): AiVisionExecutor
    {
        $config = $this->createStub(ModelConfigService::class);
        $config->method('resolveVisionDefault')->willReturn($default);

        return new AiVisionExecutor(
            $this->registry($providers),
            $config,
            new AiCallPipeline(),
            new NullLogger(),
            null,
            $seat ?? new SeatVisionCall(
                $this->seatModelPolicy(levels: [self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO']),
                $this->catalog($rows, $chatRows),
            ),
        );
    }

    /**
     * @param array<string, float> $visionRows
     * @param array<string, float> $chatRows
     */
    private function catalog(array $visionRows, array $chatRows): ModelRepository
    {
        $byId = [];
        $ids = ['pic2text' => [], 'chat' => []];
        foreach (['pic2text' => $visionRows, 'chat' => $chatRows] as $tag => $priced) {
            foreach ($priced as $key => $priceOut) {
                [$service, $providerId] = explode(':', $key, 2);
                $id = count($byId) + 1;
                $byId[$id] = self::modelRow($providerId, $priceOut, $tag, 'per1M', $service);
                $ids[$tag][$key] = $id;
            }
        }
        $catalog = $this->createStub(ModelRepository::class);
        $catalog->method('findIdByServiceProviderIdAndTag')->willReturnCallback(
            static fn (string $service, string $providerId, string $tag): ?int => $ids[$tag][strtolower($service).':'.strtolower($providerId)] ?? null
        );
        $catalog->method('find')->willReturnCallback(static fn (mixed $id): ?Model => $byId[$id] ?? null);

        return $catalog;
    }

    /**
     * @param array<string, array{model: string, fails?: bool}> $providers
     */
    private function registry(array $providers): ProviderRegistry
    {
        $objects = [];
        foreach ($providers as $name => $spec) {
            $objects[$name] = $this->provider($name, $spec['model'], $spec['fails'] ?? false);
        }
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getVisionProvider')->willReturnCallback(
            static fn (?string $name = null): VisionProviderInterface => $objects[(string) $name] ?? throw new ProviderException('No such provider', (string) $name)
        );
        $registry->method('getAvailableProviders')->willReturn(array_keys($providers));

        return $registry;
    }

    private function provider(string $name, string $model, bool $fails): VisionProviderInterface
    {
        $count = function () use ($name): void {
            $this->calls[$name] = ($this->calls[$name] ?? 0) + 1;
        };

        return new class($name, $model, $fails, $count) implements VisionProviderInterface {
            public function __construct(
                private readonly string $name,
                private readonly string $model,
                private readonly bool $fails,
                private readonly \Closure $count,
            ) {
            }

            public function explainImage(string $imageUrl, string $prompt = '', array $options = []): string
            {
                ($this->count)();
                if ($this->fails) {
                    throw new ProviderException('The provider is down', $this->name);
                }

                return 'a picture, read by '.$this->name;
            }

            public function extractTextFromImage(string $imageUrl): string
            {
                return '';
            }

            public function compareImages(string $imageUrl1, string $imageUrl2): array
            {
                return [];
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getDisplayName(): string
            {
                return $this->name;
            }

            public function getDescription(): string
            {
                return '';
            }

            public function getCapabilities(): array
            {
                return ['vision'];
            }

            public function getDefaultModels(): array
            {
                return ['vision' => $this->model];
            }

            public function getStatus(): array
            {
                return [];
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function getRequiredEnvVars(): array
            {
                return [];
            }
        };
    }
}
