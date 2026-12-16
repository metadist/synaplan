<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Pipeline;

use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallRefusal;
use App\AI\Pipeline\AiCallRefusedException;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCapability;
use App\AI\Pipeline\Hook\SeatModelHook;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\PlanAvailability;
use App\Service\Billing\SeatChatCall;
use App\Service\Billing\SeatModelPolicy;
use App\Service\Iam\Policy\ModelNotInPlanException;
use App\Service\Iam\Policy\NoModelInPlanException;
use App\Tests\Support\SeatStopFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A chat call that names no model runs on the model the provider picks by
 * itself. For an account on a seat (EDU, CORE or PRO) the seat is asked
 * about that model before the call, at the one place every such call
 * passes: the pipeline of the facade.
 *
 * The provider here is an object of this test that counts its calls. Its
 * service is a frontier service, and its model is for PRO only unless a
 * test gives it a plan. Nothing leaves the process.
 */
final class SeatModelHookTest extends TestCase
{
    use SeatStopFacade;

    private const EDU = 7;
    private const CORE = 8;
    private const PRO = 9;
    private const TEAM = 10;

    private const LEVELS = [self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO', self::TEAM => 'TEAM'];

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function callsWithoutAModel(): iterable
    {
        yield 'no option at all' => [[]];
        yield 'a null provider and a null model, as a step sends them' => [['provider' => null, 'model' => null]];
        yield 'a provider and no model' => [['provider' => self::HOUSE, 'model' => '']];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('callsWithoutAModel')]
    public function testACallWithoutAModelIsStoppedBeforeTheProviderWhenTheSeatDoesNotReachItsModel(array $options): void
    {
        // The model of the house has no row and the setting names no plan for it, so it is for PRO only: above an EDU seat.
        $facade = $this->facadeWithTheSeatStop($this->seatModelPolicy(levels: self::LEVELS));

        foreach (['chat', 'chatStream'] as $path) {
            try {
                'chat' === $path
                    ? $facade->chat('Hello', self::EDU, $options)
                    : $facade->chatStream('Hello', static function (): void {
                    }, self::EDU, $options);
                self::fail('The provider answered the '.$path.' call.');
            } catch (AiCallRefusedException $stopped) {
                self::assertSame('policy', $stopped->refusalReason);
                self::assertSame(self::HOUSE, $stopped->getProviderName());
                self::assertSame(NoModelInPlanException::SENTENCE, $stopped->getMessage());
                self::assertInstanceOf(NoModelInPlanException::class, $stopped->getPrevious());
                self::assertSame(ModelNotInPlanException::CODE, $stopped->getPrevious()->errorCode());
            }
        }

        self::assertSame(0, $this->providerCalls, 'no provider call');
        self::assertSame(0, $this->usageRecords, 'no usage row');
        self::assertSame(['refused', 'refused'], $this->outcomes);
    }

    public function testTheModelOfTheProviderAnswersWhenTheSeatReachesIt(): void
    {
        // A model the setting does not name is inside a PRO seat.
        $pro = $this->facadeWithTheSeatStop($this->seatModelPolicy(levels: self::LEVELS));
        self::assertSame(self::HOUSE_MODEL, $pro->chat('Hello', self::PRO)['model']);

        // Given to EDU, the model of the house is inside an EDU seat too.
        $edu = $this->facadeWithTheSeatStop($this->seatModelPolicy(stored: self::houseModelIn('EDU'), levels: self::LEVELS), ['house:house-model']);
        self::assertSame(self::HOUSE_MODEL, $edu->chat('Hello', self::EDU)['model']);
        $edu->chatStream('Hello', static function (): void {
        }, self::EDU);

        self::assertSame(3, $this->providerCalls);
        self::assertSame(['(none)', '(none)', '(none)'], $this->sentModels, 'the call still names no model');
        self::assertSame(3, $this->usageRecords, 'metered as before');
    }

    public function testAChatRowOfAModelTheSettingDoesNotNameStopsACoreSeatToo(): void
    {
        $facade = $this->facadeWithTheSeatStop($this->seatModelPolicy(levels: self::LEVELS), ['house:house-model']);

        try {
            $facade->chat('Hello', self::CORE);
            self::fail('The provider answered.');
        } catch (AiCallRefusedException) {
        }
        self::assertSame(self::HOUSE_MODEL, $facade->chat('Hello', self::PRO)['model'], 'a PRO seat reaches it');
        self::assertSame(1, $this->providerCalls);
    }

    public function testAModelNoPlanOffersStopsEverySeat(): void
    {
        $facade = $this->facadeWithTheSeatStop($this->seatModelPolicy(stored: self::houseModelIn('NONE'), levels: self::LEVELS), ['house:house-model']);

        foreach ([self::EDU, self::CORE, self::PRO] as $userId) {
            try {
                $facade->chat('Hello', $userId);
                self::fail('The provider answered account '.$userId.'.');
            } catch (AiCallRefusedException $stopped) {
                self::assertInstanceOf(NoModelInPlanException::class, $stopped->getPrevious());
            }
        }
        self::assertSame(self::HOUSE_MODEL, $facade->chat('Hello', self::TEAM)['model'], 'a level without a limit is not asked');
        self::assertSame(1, $this->providerCalls);
    }

    public function testTheModelOfAProviderOfAnotherServiceAnswersEverySeat(): void
    {
        // The house is no frontier service here, so every plan reaches its models.
        $facade = $this->facadeWithTheSeatStop($this->seatModelPolicy(stored: [BillingSetting::FRONTIER_SERVICES->value => 'lab'], levels: self::LEVELS));

        foreach ([self::EDU, self::CORE, self::PRO] as $userId) {
            self::assertSame(self::HOUSE_MODEL, $facade->chat('Hello', $userId)['model']);
        }
        self::assertSame(3, $this->providerCalls);
        self::assertSame(['ok', 'ok', 'ok'], $this->outcomes);
    }

    public function testACallThatNamesItsModelIsNotAskedHere(): void
    {
        // Whoever names a model asked the seat about it. This hook knows nothing about that answer and must not give another one.
        $catalog = $this->createMock(ModelRepository::class);
        $catalog->expects(self::never())->method('findIdByServiceProviderIdAndTag');
        $facade = $this->facadeWithTheSeatStop($this->seatModelPolicy(levels: self::LEVELS), catalog: $catalog);

        self::assertSame('picked-model', $facade->chat('Hello', self::EDU, ['provider' => self::HOUSE, 'model' => 'picked-model'])['model']);
        self::assertSame(['picked-model'], $this->sentModels);
    }

    public function testACallThatCarriesTheCatalogRowOfItsModelIsNotAskedHere(): void
    {
        $catalog = $this->createMock(ModelRepository::class);
        $catalog->expects(self::never())->method('findIdByServiceProviderIdAndTag');
        $hook = new SeatModelHook(new SeatChatCall($this->seatModelPolicy(levels: self::LEVELS), $catalog, new NullLogger()));
        $call = $this->call(AiCapability::ChatStream, self::EDU, ['model_id' => 41]);

        self::assertSame($call, $hook->before($call));
    }

    /** @return iterable<string, array{AiCapability}> */
    public static function capabilitiesWithoutAPlan(): iterable
    {
        foreach ([AiCapability::Embed, AiCapability::Image, AiCapability::Transcribe, AiCapability::Synthesize, AiCapability::VideoStart, AiCapability::Vision, AiCapability::Passthrough] as $capability) {
            yield $capability->value => [$capability];
        }
    }

    #[DataProvider('capabilitiesWithoutAPlan')]
    public function testAnyOtherKindOfCallPassesUnchanged(AiCapability $capability): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('find');
        $hook = new SeatModelHook(new SeatChatCall(
            new SeatModelPolicy($this->seatModelRules(), $users, $this->createStub(PlanAvailability::class)),
            $this->createStub(ModelRepository::class),
            new NullLogger(),
        ));
        $call = $this->call($capability, self::EDU, []);

        self::assertSame($call, $hook->before($call));
    }

    public function testTheHookRefusesWithTheRefusalOfTheSeatAsItsCause(): void
    {
        $hook = new SeatModelHook(new SeatChatCall($this->seatModelPolicy(levels: self::LEVELS), $this->chatCatalog([]), new NullLogger()));

        $refusal = $hook->before($this->call(AiCapability::Chat, self::EDU, []));

        self::assertInstanceOf(AiCallRefusal::class, $refusal);
        self::assertSame('policy', $refusal->reason);
        self::assertInstanceOf(AiCallRefusedException::class, $refusal->toThrowable());
        self::assertInstanceOf(NoModelInPlanException::class, $refusal->toThrowable()->getPrevious());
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
    public function testWhereTheRuleDoesNotActACallWithoutAModelRunsOnTheModelOfTheProviderAndNoRowIsLookedUp(array $stored, bool $billing, ?int $userId): void
    {
        $catalog = $this->createMock(ModelRepository::class);
        $catalog->expects(self::never())->method('findIdByServiceProviderIdAndTag');
        $catalog->expects(self::never())->method('find');
        $facade = $this->facadeWithTheSeatStop($this->seatModelPolicy(stored: $stored, billing: $billing, levels: self::LEVELS), catalog: $catalog);

        $buffered = $facade->chat('Hello', $userId, ['provider' => null, 'model' => null]);
        $streamed = $facade->chatStream('Hello', static function (): void {
        }, $userId, ['provider' => null, 'model' => null]);

        self::assertSame([self::HOUSE, self::HOUSE_MODEL], [$buffered['provider'], $buffered['model']]);
        self::assertSame([self::HOUSE, self::HOUSE_MODEL], [$streamed['provider'], $streamed['model']]);
        self::assertSame(2, $this->providerCalls);
        self::assertSame(['ok', 'ok'], $this->outcomes);
    }

    public function testWhileTheRuleDoesNotActNoAccountIsLookedUp(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('find');
        $policy = new SeatModelPolicy($this->seatModelRules(stored: [BillingSetting::SEAT_MODEL_RULES->value => 'false']), $users, $this->createStub(PlanAvailability::class));
        $hook = new SeatModelHook(new SeatChatCall($policy, $this->createStub(ModelRepository::class), new NullLogger()));
        $call = $this->call(AiCapability::Chat, self::EDU, []);

        self::assertSame($call, $hook->before($call));
    }

    /**
     * The stored plan setting that gives the model of the house a plan.
     *
     * @return array<string, string>
     */
    private static function houseModelIn(string $plan): array
    {
        return [BillingSetting::PLAN_MODELS->value => (string) json_encode(['house:house-model' => $plan])];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function call(AiCapability $capability, ?int $userId, array $options): AiCall
    {
        return new AiCall(
            capability: $capability,
            provider: self::HOUSE,
            model: self::HOUSE_MODEL,
            context: new AiCallContext(userId: $userId, source: AiCallSource::ChatWeb),
            payload: AiCallPayload::chat([['role' => 'user', 'content' => 'Hello']]),
            options: AiCallOptions::fromArray($options),
        );
    }
}
