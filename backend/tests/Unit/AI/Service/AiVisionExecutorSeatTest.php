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
 * called with the model it picks by itself. For an account on a seat (EDU,
 * CORE or PRO) the seat is asked about that model before the call.
 *
 * The providers `lab` and `house` are frontier services of the doubles: of
 * their models, `lab:edu-model` is for EDU and every model the setting does
 * not name is for PRO only. The provider `open` is of another service, so
 * every plan reaches its models. The providers here are objects of this
 * test that count their calls and answer with their own name. Nothing
 * leaves the process.
 */
final class AiVisionExecutorSeatTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU = 7;
    private const CORE = 8;
    private const PRO = 9;
    private const TEAM = 10;

    private const LEVELS = [self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO', self::TEAM => 'TEAM'];

    /** @var array<string, int> provider name → how often it was called */
    private array $calls = [];

    public function testAProviderThatWouldUseAModelAboveTheSeatIsNotCalled(): void
    {
        // The model of the account cannot answer; the next provider would read the picture with a PRO model.
        $executor = $this->executor(
            providers: ['lab' => ['model' => self::EDU_MODEL, 'fails' => true], 'house' => ['model' => 'house-vision']],
            default: ['provider' => 'lab', 'model' => self::EDU_MODEL, 'model_id' => 1],
            visionRows: ['lab:edu-model', 'house:house-vision'],
        );

        try {
            $executor->analyzeImage('photo.png', 'What is on the picture?', self::EDU);
            self::fail('The provider with the PRO model answered.');
        } catch (ProviderException $e) {
            self::assertNotInstanceOf(AiCallRefusedException::class, $e, 'a provider was called and failed: that is what the caller reads');
        }

        self::assertSame(['lab' => 1], $this->calls);
    }

    public function testWhenTheSeatReachesNoCandidateTheAnalysisEndsAsARefusedCallAndNoProviderIsCalled(): void
    {
        $executor = $this->executor(
            providers: ['house' => ['model' => 'house-vision'], 'lab' => ['model' => 'unlisted-vision']],
            default: ['provider' => 'house', 'model' => null, 'model_id' => null],
            visionRows: ['house:house-vision'],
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

    public function testAModelWithoutARowIsForProOnlyUnlessTheSettingNamesIt(): void
    {
        $providers = ['lab' => ['model' => 'unlisted-vision']];
        $default = ['provider' => 'lab', 'model' => null, 'model_id' => null];

        $pro = $this->executor($providers, $default)->analyzeImage('photo.png', 'x', self::PRO);
        self::assertSame('lab', $pro['provider']);
        self::assertSame('unlisted-vision', $pro['model']);

        $core = $this->executor($providers, $default, stored: [BillingSetting::PLAN_MODELS->value => '{"lab:unlisted-vision":"CORE"}'])->analyzeImage('photo.png', 'x', self::CORE);
        self::assertSame('unlisted-vision', $core['model'], 'the plan the setting names for it');

        $this->calls = [];
        $this->expectException(AiCallRefusedException::class);
        try {
            $this->executor($providers, $default)->analyzeImage('photo.png', 'x', self::CORE);
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    public function testAModelOfAServiceThatIsNoFrontierServiceIsReadWithForEverySeat(): void
    {
        $providers = ['open' => ['model' => 'open-vision']];
        $default = ['provider' => 'open', 'model' => null, 'model_id' => null];

        foreach ([[], ['open:open-vision']] as $visionRows) {
            self::assertSame('open-vision', $this->executor($providers, $default, $visionRows)->analyzeImage('photo.png', 'x', self::EDU)['model']);
        }
        self::assertSame(['open' => 2], $this->calls, 'with and without a row');
    }

    public function testTheNextProviderWithAModelTheSeatReachesAnswers(): void
    {
        $executor = $this->executor(
            providers: ['house' => ['model' => 'house-vision'], 'lab' => ['model' => self::EDU_MODEL]],
            default: ['provider' => 'house', 'model' => null, 'model_id' => null],
            visionRows: ['house:house-vision', 'lab:edu-model'],
        );

        $result = $executor->analyzeImage('photo.png', 'x', self::EDU);

        self::assertSame('lab', $result['provider']);
        self::assertSame(self::EDU_MODEL, $result['model']);
        self::assertSame(['lab' => 1], $this->calls);
    }

    public function testAModelNoPlanOffersIsReadWithForNoSeat(): void
    {
        $providers = ['lab' => ['model' => self::NO_PLAN_MODEL]];
        $default = ['provider' => 'lab', 'model' => null, 'model_id' => null];

        foreach ([self::EDU, self::CORE, self::PRO] as $userId) {
            try {
                $this->executor($providers, $default, ['lab:offered-to-none'])->analyzeImage('photo.png', 'x', $userId);
                self::fail('The provider answered account '.$userId.'.');
            } catch (AiCallRefusedException $refused) {
                self::assertInstanceOf(ModelNotInPlanException::class, $refused->getPrevious());
                self::assertSame('Team', $refused->getPrevious()->availableOn, 'no seat has it; a Team account is not limited by the plans of the seats');
            }
        }
        self::assertSame([], $this->calls);
    }

    public function testAChatRowStandsInForAProviderWithoutAVisionRow(): void
    {
        $executor = $this->executor(
            providers: ['house' => ['model' => 'house-chat']],
            default: ['provider' => 'house', 'model' => null, 'model_id' => null],
            chatRows: ['house:house-chat'],
            stored: [BillingSetting::PLAN_MODELS->value => '{"house:house-chat":"CORE"}'],
        );

        try {
            $executor->analyzeImage('photo.png', 'x', self::EDU);
            self::fail('The provider answered.');
        } catch (AiCallRefusedException $refused) {
            self::assertInstanceOf(ModelNotInPlanException::class, $refused->getPrevious());
            self::assertSame('CORE', $refused->getPrevious()->availableOn, 'the refusal names the plan of the chat row');
        }
        self::assertSame('house-chat', $executor->analyzeImage('photo.png', 'x', self::CORE)['model']);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function seatsOnAModelWithTwoRows(): iterable
    {
        yield 'EDU is below the plan of the model' => [self::EDU, false];
        yield 'CORE is its plan' => [self::CORE, true];
    }

    #[DataProvider('seatsOnAModelWithTwoRows')]
    public function testAModelWithAVisionRowAndAChatRowHasOnePlan(int $userId, bool $reached): void
    {
        // One model, listed once to read pictures and once to chat.
        $executor = $this->executor(
            providers: ['lab' => ['model' => 'dual-model']],
            default: ['provider' => 'lab', 'model' => 'dual-model', 'model_id' => 1],
            visionRows: ['lab:dual-model'],
            chatRows: ['lab:dual-model'],
            stored: [BillingSetting::PLAN_MODELS->value => '{"lab:dual-model":"CORE"}'],
        );

        try {
            $result = $executor->analyzeImage('photo.png', 'What is on the picture?', $userId);
            self::assertTrue($reached, 'the provider answered');
            self::assertSame('dual-model', $result['model']);
        } catch (AiCallRefusedException $refused) {
            self::assertFalse($reached, $refused->getMessage());
            self::assertInstanceOf(ModelNotInPlanException::class, $refused->getPrevious());
            self::assertSame('CORE', $refused->getPrevious()->availableOn);
        }

        self::assertSame($reached ? ['lab' => 1] : [], $this->calls);
    }

    /** @return iterable<string, array{array<string, string>, bool, ?int}> */
    public static function whereTheRuleDoesNotAct(): iterable
    {
        yield 'the switch is off' => [[BillingSetting::SEAT_MODEL_RULES->value => 'false'], true, self::EDU];
        yield 'no Stripe billing' => [[], false, self::EDU];
        yield 'a level without a limit' => [[], true, self::TEAM];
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
        $seat = new SeatVisionCall($this->seatModelPolicy(stored: $stored, billing: $billing, levels: self::LEVELS), $rows);
        // The first provider reads with a PRO model: an EDU seat the rule limits would be refused it.
        $executor = $this->executor(
            providers: ['house' => ['model' => 'house-vision'], 'lab' => ['model' => self::EDU_MODEL]],
            default: ['provider' => 'house', 'model' => null, 'model_id' => null],
            seat: $seat,
        );

        $result = $executor->analyzeImage('photo.png', 'x', $userId);

        self::assertSame('house', $result['provider']);
        self::assertSame(['house' => 1], $this->calls);
    }

    public function testAnExecutorBuiltWithoutTheSeatCallsAsBefore(): void
    {
        $registry = $this->registry(['house' => ['model' => 'house-vision']]);
        $config = $this->createStub(ModelConfigService::class);
        $config->method('resolveVisionDefault')->willReturn(['provider' => 'house', 'model' => null, 'model_id' => null]);

        $result = (new AiVisionExecutor($registry, $config, new AiCallPipeline(), new NullLogger()))->analyzeImage('photo.png', 'x', self::EDU);

        self::assertSame('house', $result['provider']);
    }

    /**
     * @param array<string, array{model: string, fails?: bool}>       $providers  in the order the registry lists them
     * @param array{provider: string, model: ?string, model_id: ?int} $default    the vision default of the account
     * @param list<string>                                            $visionRows `provider:model` of each model the catalog has a vision row for
     * @param list<string>                                            $chatRows   `provider:model` of each model the catalog has a chat row for
     * @param array<string, string>                                   $stored     stored billing settings
     */
    private function executor(array $providers, array $default, array $visionRows = [], array $chatRows = [], array $stored = [], ?SeatVisionCall $seat = null): AiVisionExecutor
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
                $this->seatModelPolicy(stored: $stored, levels: self::LEVELS),
                $this->catalog($visionRows, $chatRows),
            ),
        );
    }

    /**
     * @param list<string> $visionRows
     * @param list<string> $chatRows
     */
    private function catalog(array $visionRows, array $chatRows): ModelRepository
    {
        $byId = [];
        $ids = ['pic2text' => [], 'chat' => []];
        foreach (['pic2text' => $visionRows, 'chat' => $chatRows] as $tag => $keys) {
            foreach ($keys as $key) {
                [$service, $providerId] = explode(':', $key, 2);
                $id = count($byId) + 1;
                $byId[$id] = self::modelRow($providerId, $tag, $service);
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
