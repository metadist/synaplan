<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BillingUsageAdjustCommand;
use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Repository\UseLogRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\Billing\UsageAdjustment;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use App\Tests\Support\CostBudgetDoubles;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:billing:usage-adjust` moves what an account is charged by exactly the
 * euros given, whatever the markup is, and never without a reason and a
 * name. Support uses it for goodwill; the test walk uses it to bring an
 * account near its limit.
 */
final class UsageAdjustCommandTest extends TestCase
{
    use CostBudgetDoubles;

    /** 2026-12-11 12:00:00 UTC. */
    private const NOW = 1_796_990_400;
    private const USER_ID = 12;

    /** The raw provider cost the account had before the adjustment. */
    private const RAW_COST_BEFORE = 4.0;

    /** @var list<array{user: int, at: int, raw_cost: string, metadata: array<string, mixed>}> */
    private array $rows = [];

    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    private array $logged = [];

    /** @return iterable<string, array{string, string, string}> */
    public static function markups(): iterable
    {
        yield 'markup 2.5, plus two euros' => ['2.5', '2.00', '1.951220'];
        yield 'markup 10, plus two euros' => ['10', '2.00', '1.818182'];
        yield 'markup 10, two euros of goodwill' => ['10', '-2.00', '-1.818182'];
        yield 'no markup' => ['0', '2.00', '2.000000'];
    }

    #[DataProvider('markups')]
    public function testTheChargedCostMovesByExactlyTheEurosGiven(string $markupPercent, string $euros, string $storedRawCost): void
    {
        $before = $this->chargedCost($markupPercent, self::RAW_COST_BEFORE);

        $tester = $this->tester($markupPercent);
        $tester->execute(['--user' => (string) self::USER_ID, '--eur' => $euros, '--reason' => 'test walk', '--operator' => 'anna']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertCount(1, $this->rows, 'one row, no more');
        self::assertSame(self::USER_ID, $this->rows[0]['user']);
        self::assertSame(self::NOW, $this->rows[0]['at']);
        self::assertSame($storedRawCost, $this->rows[0]['raw_cost']);

        $after = $this->chargedCost($markupPercent, self::RAW_COST_BEFORE + (float) $this->rows[0]['raw_cost']);
        self::assertSame(number_format((float) $before + (float) $euros, 2, '.', ''), $after);
    }

    public function testTheRowAndTheLogNameTheReasonAndTheOperator(): void
    {
        $tester = $this->tester('10');
        $tester->execute(['--user' => (string) self::USER_ID, '--eur' => '-5', '--reason' => ' outage on Tuesday ', '--operator' => 'anna']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame('outage on Tuesday', $this->rows[0]['metadata']['reason']);
        self::assertSame('anna', $this->rows[0]['metadata']['operator']);
        self::assertSame('-5.00', $this->rows[0]['metadata']['charged_eur']);
        self::assertCount(1, $this->logged);
        self::assertSame('anna', $this->logged[0]['context']['operator']);
        self::assertSame('outage on Tuesday', $this->logged[0]['context']['reason']);
        self::assertSame(self::USER_ID, $this->logged[0]['context']['user_id']);
        self::assertStringContainsString('anna', $tester->getDisplay());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function inputWithoutAnOperator(): iterable
    {
        yield 'no operator option' => [['--user' => '12', '--eur' => '2.00', '--reason' => 'test walk']];
        yield 'an empty operator' => [['--user' => '12', '--eur' => '2.00', '--reason' => 'test walk', '--operator' => '']];
        yield 'an operator of spaces' => [['--user' => '12', '--eur' => '2.00', '--reason' => 'test walk', '--operator' => '   ']];
    }

    /** @param array<string, string> $input */
    #[DataProvider('inputWithoutAnOperator')]
    public function testItRefusesWithoutTheNameOfWhoAdjusts(array $input): void
    {
        $tester = $this->tester('10');
        $tester->execute($input);

        self::assertSame(Command::INVALID, $tester->getStatusCode(), 'no name is taken from the shell or from the owner of a file');
        self::assertStringContainsString('--operator', $tester->getDisplay());
        self::assertSame([], $this->rows);
        self::assertSame([], $this->logged);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function inputWithoutAReason(): iterable
    {
        yield 'no reason option' => [['--user' => '12', '--eur' => '2.00', '--operator' => 'anna']];
        yield 'an empty reason' => [['--user' => '12', '--eur' => '2.00', '--reason' => '', '--operator' => 'anna']];
        yield 'a reason of spaces' => [['--user' => '12', '--eur' => '2.00', '--reason' => '   ', '--operator' => 'anna']];
    }

    /** @param array<string, string> $input */
    #[DataProvider('inputWithoutAReason')]
    public function testItRefusesWithoutAReason(array $input): void
    {
        $tester = $this->tester('10');
        $tester->execute($input);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--reason', $tester->getDisplay());
        self::assertSame([], $this->rows);
        self::assertSame([], $this->logged);
    }

    /** @return iterable<string, array{array<string, string>, int}> */
    public static function inputThatIsRefused(): iterable
    {
        yield 'no account id' => [['--eur' => '2.00', '--reason' => 'x', '--operator' => 'anna'], Command::INVALID];
        yield 'an account id that is no number' => [['--user' => 'anna', '--eur' => '2.00', '--reason' => 'x', '--operator' => 'anna'], Command::INVALID];
        yield 'no amount' => [['--user' => '12', '--reason' => 'x', '--operator' => 'anna'], Command::INVALID];
        yield 'an amount that is no number' => [['--user' => '12', '--eur' => 'two', '--reason' => 'x', '--operator' => 'anna'], Command::INVALID];
        yield 'an amount of zero' => [['--user' => '12', '--eur' => '0', '--reason' => 'x', '--operator' => 'anna'], Command::FAILURE];
        yield 'an amount one row cannot hold' => [['--user' => '12', '--eur' => '20000', '--reason' => 'x', '--operator' => 'anna'], Command::FAILURE];
        yield 'an account that does not exist' => [['--user' => '404', '--eur' => '2.00', '--reason' => 'x', '--operator' => 'anna'], Command::FAILURE];
    }

    /** @param array<string, string> $input */
    #[DataProvider('inputThatIsRefused')]
    public function testItWritesNothingWhenTheInputIsRefused(array $input, int $status): void
    {
        $tester = $this->tester('10');
        $tester->execute($input);

        self::assertSame($status, $tester->getStatusCode());
        self::assertSame([], $this->rows);
    }

    private function tester(string $markupPercent): CommandTester
    {
        $useLog = $this->createStub(UseLogRepository::class);
        $useLog->method('addAdjustment')->willReturnCallback(function (int $userId, int $at, string $rawCost, array $metadata): void {
            $this->rows[] = ['user' => $userId, 'at' => $at, 'raw_cost' => $rawCost, 'metadata' => $metadata];
        });
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(static fn (mixed $id): ?User => self::USER_ID === $id ? new User() : null);

        $logger = new class(function (array $entry): void {
            $this->logged[] = $entry;
        }) extends AbstractLogger {
            /** @param \Closure(array{level: mixed, message: string, context: array<mixed>}): void $record */
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->record)(['level' => $level, 'message' => (string) $message, 'context' => $context]);
            }
        };

        $application = new Application();
        $application->addCommand(new BillingUsageAdjustCommand(new UsageAdjustment(
            $useLog,
            $users,
            $this->rateLimits($markupPercent, 0.0),
            new MockClock(new \DateTimeImmutable('@'.self::NOW)),
            $logger,
        )));

        return new CommandTester($application->find('app:billing:usage-adjust'));
    }

    /** What the budget reports as charged for an account with this raw cost in BUSELOG. */
    private function chargedCost(string $markupPercent, float $rawCost): string
    {
        return $this->rateLimits($markupPercent, $rawCost)->checkCostBudget(new User())['used_cost'];
    }

    private function rateLimits(string $markupPercent, float $rawCost): RateLimitService
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn($markupPercent);

        $plan = (new Subscription())
            ->setName('Plan')
            ->setLevel('NEW')
            ->setPriceMonthly('0.00')
            ->setPriceYearly('0.00')
            ->setDescription('')
            ->setCostBudgetMonthly('10.00');
        $subscriptions = $this->createStub(SubscriptionRepository::class);
        $subscriptions->method('findOneBy')->willReturn($plan);
        $topups = $this->createStub(TopupRepository::class);
        $topups->method('sumForUserInPeriod')->willReturn(0.0);

        return new RateLimitService(
            $config,
            $this->createStub(EntityManagerInterface::class),
            new \Psr\Log\NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_test_pro'])), $this->createStub(ConfigRepository::class)),
            $this->createStub(CostCalculationService::class),
            $this->costBudgetCalculator($subscriptions, $topups, $rawCost),
        );
    }
}
