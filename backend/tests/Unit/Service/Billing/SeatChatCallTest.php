<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\SeatChatCall;
use App\Service\Iam\Policy\NoModelInPlanException;
use App\Tests\Support\SeatModelDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The seat is asked about the model a provider picks by itself for a chat
 * call that names none. The answer follows the chat row of that model; a
 * model without a row has the plan the setting names for it, PRO when the
 * setting names none and its service is a frontier service, and every plan
 * when it is not. The first refusal of a request tells the operator which
 * seat has no usable model.
 *
 * The provider is `house`, a frontier service of the doubles, and it
 * answers with `house-model`.
 */
final class SeatChatCallTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU = 7;
    private const CORE = 8;
    private const PRO = 9;
    private const TEAM = 10;

    private const LEVELS = [self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO', self::TEAM => 'TEAM'];

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logged = [];

    /** @return iterable<string, array{list<string>, ?string, int, bool}> */
    public static function modelsOfAProvider(): iterable
    {
        yield 'no row and no plan is PRO only: above EDU' => [[], null, self::EDU, false];
        yield 'no row and no plan is PRO only: above CORE' => [[], null, self::CORE, false];
        yield 'no row and no plan is PRO only: inside PRO' => [[], null, self::PRO, true];
        yield 'no row, the setting gives it to EDU: inside EDU' => [[], 'EDU', self::EDU, true];
        yield 'no row, the setting offers it to no plan: not even PRO' => [[], 'NONE', self::PRO, false];
        yield 'a chat row of an EDU model: inside EDU' => [['house:house-model'], 'EDU', self::EDU, true];
        yield 'a chat row of a CORE model: above EDU' => [['house:house-model'], 'CORE', self::EDU, false];
        yield 'a chat row of a CORE model: inside CORE' => [['house:house-model'], 'CORE', self::CORE, true];
        yield 'a chat row of a model the setting does not name: above CORE' => [['house:house-model'], null, self::CORE, false];
        yield 'a chat row of a model the setting does not name: inside PRO' => [['house:house-model'], null, self::PRO, true];
        yield 'a chat row of a model no plan offers: not even PRO' => [['house:house-model'], 'NONE', self::PRO, false];
        yield 'the row of another provider says nothing' => [['open:house-model'], null, self::EDU, false];
    }

    /**
     * @param list<string> $chatRows
     */
    #[DataProvider('modelsOfAProvider')]
    public function testTheSeatIsAskedAboutThePlanOfTheModel(array $chatRows, ?string $plan, int $userId, bool $reached): void
    {
        $refusal = $this->seat($chatRows, $plan)->refusal($userId, 'House', 'House-Model');

        self::assertSame($reached, null === $refusal);
        if (!$reached) {
            self::assertInstanceOf(NoModelInPlanException::class, $refusal);
            self::assertSame('No model of your plan is available on this installation right now.', $refusal->getMessage());
            self::assertSame('House-Model', $refusal->model);
        }
    }

    public function testAModelOfAServiceThatIsNoFrontierServiceIsReachedByEverySeat(): void
    {
        foreach ([[], ['open:open-model']] as $chatRows) {
            $seat = $this->seat($chatRows);

            foreach ([self::EDU, self::CORE, self::PRO] as $userId) {
                self::assertNull($seat->refusal($userId, 'Open', 'open-model'), [] === $chatRows ? 'without a row' : 'with a chat row');
            }
        }
    }

    public function testTheFirstRefusalOfARequestIsLoggedWithTheSeat(): void
    {
        $seat = $this->seat([], null, $this->recordingLogger());

        $seat->refusal(self::EDU, 'house', 'house-model');
        $seat->refusal(self::EDU, 'house', 'house-model');
        $seat->refusal(self::EDU, 'house', 'house-model');

        self::assertCount(1, $this->logged, 'one warning for the request, however many of its calls were stopped');
        self::assertSame('warning', $this->logged[0]['level']);
        self::assertStringStartsWith('No usable model in the plan of the {seat} seat', $this->logged[0]['message']);
        self::assertSame(['seat' => 'EDU', 'user_id' => self::EDU, 'provider' => 'house', 'model' => 'house-model'], $this->logged[0]['context']);

        // The next request of the worker logs its own.
        $seat->reset();
        $seat->refusal(self::EDU, 'house', 'house-model');
        self::assertCount(2, $this->logged);
    }

    public function testTheWarningNamesTheSeatThatWasStopped(): void
    {
        $seat = $this->seat(['house:house-model'], 'NONE', $this->recordingLogger());

        $seat->refusal(self::PRO, 'house', 'house-model');

        self::assertCount(1, $this->logged);
        self::assertSame('PRO', $this->logged[0]['context']['seat']);
    }

    public function testACallThatMayGoAheadLogsNothing(): void
    {
        $seat = $this->seat(['house:house-model'], 'EDU', $this->recordingLogger());

        self::assertNull($seat->refusal(self::EDU, 'house', 'house-model'));
        self::assertNull($seat->refusal(self::PRO, 'house', 'house-model'));
        self::assertSame([], $this->logged);
    }

    /** @return iterable<string, array{array<string, string>, bool, ?int}> */
    public static function whereTheRuleDoesNotAct(): iterable
    {
        yield 'the switch is off' => [[BillingSetting::SEAT_MODEL_RULES->value => 'false'], true, self::EDU];
        yield 'no Stripe billing' => [[], false, self::EDU];
        yield 'a level without a limit' => [[], true, self::TEAM];
        yield 'a caller without an account' => [[], true, null];
        yield 'an id that names no account' => [[], true, 404];
    }

    /**
     * @param array<string, string> $stored
     */
    #[DataProvider('whereTheRuleDoesNotAct')]
    public function testWhereTheRuleDoesNotActEveryModelIsReachedAndNoRowIsLookedUp(array $stored, bool $billing, ?int $userId): void
    {
        $rows = $this->createMock(ModelRepository::class);
        $rows->expects(self::never())->method('findIdByServiceProviderIdAndTag');
        $rows->expects(self::never())->method('find');
        // A model no plan offers: a seat the rule limits would be refused it.
        $stored += [BillingSetting::PLAN_MODELS->value => '{"house:house-model":"NONE"}'];
        $seat = new SeatChatCall($this->seatModelPolicy(stored: $stored, billing: $billing, levels: self::LEVELS), $rows, $this->recordingLogger());

        self::assertNull($seat->refusal($userId, 'house', 'house-model'));
        self::assertSame([], $this->logged);
    }

    /**
     * @param list<string> $chatRows `provider:model` of each model the catalog has a chat row for
     * @param string|null  $plan     the plan the setting gives `house:house-model`; null when it names none
     */
    private function seat(array $chatRows, ?string $plan = null, ?LoggerInterface $logger = null): SeatChatCall
    {
        $stored = null === $plan ? [] : [BillingSetting::PLAN_MODELS->value => (string) json_encode(['house:house-model' => $plan])];

        return new SeatChatCall($this->seatModelPolicy(stored: $stored, levels: self::LEVELS), $this->catalog($chatRows), $logger ?? new NullLogger());
    }

    /**
     * @param list<string> $chatRows
     */
    private function catalog(array $chatRows): ModelRepository
    {
        $byId = [];
        $ids = [];
        foreach ($chatRows as $key) {
            [$service, $providerId] = explode(':', $key, 2);
            $id = count($byId) + 1;
            $byId[$id] = self::modelRow($providerId, 'chat', $service);
            $ids[$key] = $id;
        }
        $catalog = $this->createStub(ModelRepository::class);
        $catalog->method('findIdByServiceProviderIdAndTag')->willReturnCallback(
            static fn (string $service, string $providerId, string $tag): ?int => 'chat' === $tag ? $ids[strtolower($service).':'.strtolower($providerId)] ?? null : null
        );
        $catalog->method('find')->willReturnCallback(static fn (mixed $id): ?Model => $byId[$id] ?? null);

        return $catalog;
    }

    private function recordingLogger(): LoggerInterface
    {
        $note = function (string $level, string $message, array $context): void {
            $this->logged[] = ['level' => $level, 'message' => $message, 'context' => $context];
        };

        return new class($note) extends AbstractLogger {
            /** @param \Closure(string, string, array<string, mixed>): void $note */
            public function __construct(private readonly \Closure $note)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->note)((string) $level, (string) $message, $context);
            }
        };
    }
}
