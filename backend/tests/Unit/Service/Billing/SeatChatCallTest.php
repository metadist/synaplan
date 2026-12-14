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
 * call that names none. The answer follows the chat row of that model, a
 * model without a row is regular, and the first refusal of a request tells
 * the operator which seat has no usable model.
 */
final class SeatChatCallTest extends TestCase
{
    use SeatModelDoubles;

    private const EDU = 7;
    private const CORE = 8;
    private const PRO = 9;

    private const LEVELS = [self::EDU => 'EDU', self::CORE => 'CORE', self::PRO => 'PRO'];

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logged = [];

    /** @return iterable<string, array{array<string, float>, int, bool}> */
    public static function modelsOfAProvider(): iterable
    {
        yield 'no row is regular: above EDU' => [[], self::EDU, false];
        yield 'no row is regular: inside CORE' => [[], self::CORE, true];
        yield 'a basic chat row: inside EDU' => [['house:house-model' => 0.5], self::EDU, true];
        yield 'a regular chat row: above EDU' => [['house:house-model' => 5.0], self::EDU, false];
        yield 'a frontier chat row: above CORE' => [['house:house-model' => 25.0], self::CORE, false];
        yield 'a frontier chat row: a plan without a limit' => [['house:house-model' => 25.0], self::PRO, true];
        yield 'the row of another provider says nothing' => [['other:house-model' => 0.5], self::EDU, false];
    }

    /**
     * @param array<string, float> $chatRows
     */
    #[DataProvider('modelsOfAProvider')]
    public function testTheSeatIsAskedAboutTheChatRowOfTheModel(array $chatRows, int $userId, bool $reached): void
    {
        $refusal = $this->seat($chatRows)->refusal($userId, 'House', 'House-Model');

        self::assertSame($reached, null === $refusal);
        if (!$reached) {
            self::assertInstanceOf(NoModelInPlanException::class, $refusal);
            self::assertSame('No model of your plan is available on this installation right now.', $refusal->getMessage());
            self::assertSame('House-Model', $refusal->model);
        }
    }

    public function testTheFirstRefusalOfARequestIsLoggedWithTheSeatAndItsClasses(): void
    {
        $seat = $this->seat([], $this->recordingLogger());

        $seat->refusal(self::EDU, 'house', 'house-model');
        $seat->refusal(self::EDU, 'house', 'house-model');
        $seat->refusal(self::EDU, 'house', 'house-model');

        self::assertCount(1, $this->logged, 'one warning for the request, however many of its calls were stopped');
        self::assertSame('warning', $this->logged[0]['level']);
        self::assertSame('EDU', $this->logged[0]['context']['seat']);
        self::assertSame(['basic'], $this->logged[0]['context']['classes']);
        self::assertSame(self::EDU, $this->logged[0]['context']['user_id']);
        self::assertSame('house-model', $this->logged[0]['context']['model']);

        // The next request of the worker logs its own.
        $seat->reset();
        $seat->refusal(self::EDU, 'house', 'house-model');
        self::assertCount(2, $this->logged);
    }

    public function testTheWarningNamesTheClassesTheSettingGivesTheSeat(): void
    {
        $policy = $this->seatModelPolicy(stored: [BillingSetting::SEAT_MODEL_CLASSES->value => '{"EDU":["basic"],"CORE":["basic","regular"]}'], levels: self::LEVELS);
        $seat = new SeatChatCall($policy, $this->catalog(['house:house-model' => 25.0]), $this->recordingLogger());

        $seat->refusal(self::CORE, 'house', 'house-model');

        self::assertSame('CORE', $this->logged[0]['context']['seat']);
        self::assertSame(['basic', 'regular'], $this->logged[0]['context']['classes']);
    }

    public function testACallThatMayGoAheadLogsNothing(): void
    {
        $seat = $this->seat(['house:house-model' => 0.5], $this->recordingLogger());

        self::assertNull($seat->refusal(self::EDU, 'house', 'house-model'));
        self::assertNull($seat->refusal(self::PRO, 'house', 'house-model'));
        self::assertSame([], $this->logged);
    }

    /** @return iterable<string, array{array<string, string>, bool, ?int}> */
    public static function whereTheRuleDoesNotAct(): iterable
    {
        yield 'the switch is off' => [[BillingSetting::SEAT_MODEL_RULES->value => 'false'], true, self::EDU];
        yield 'no Stripe billing' => [[], false, self::EDU];
        yield 'a level without a limit' => [[], true, self::PRO];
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
        $seat = new SeatChatCall($this->seatModelPolicy(stored: $stored, billing: $billing, levels: self::LEVELS), $rows, $this->recordingLogger());

        self::assertNull($seat->refusal($userId, 'house', 'house-model'));
        self::assertSame([], $this->logged);
    }

    /**
     * @param array<string, float> $chatRows `provider:model` → output price of its chat row
     */
    private function seat(array $chatRows, ?LoggerInterface $logger = null): SeatChatCall
    {
        return new SeatChatCall($this->seatModelPolicy(levels: self::LEVELS), $this->catalog($chatRows), $logger ?? new NullLogger());
    }

    /**
     * @param array<string, float> $chatRows
     */
    private function catalog(array $chatRows): ModelRepository
    {
        $byId = [];
        $ids = [];
        foreach ($chatRows as $key => $priceOut) {
            [$service, $providerId] = explode(':', $key, 2);
            $id = count($byId) + 1;
            $byId[$id] = self::modelRow($providerId, $priceOut, 'chat', 'per1M', $service);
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
