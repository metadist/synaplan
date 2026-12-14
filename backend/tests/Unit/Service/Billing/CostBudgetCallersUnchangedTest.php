<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Subscription;
use App\Entity\User;
use App\Model\ReloadTotals;
use App\Repository\ConfigRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\TopupRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use App\Tests\Support\CostBudgetDoubles;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * About 25 places call `RateLimitService::checkCostBudget()` and read its
 * array by key. The reload credit must reach all of them without touching
 * one: every field the answer had is still there with its type and, for an
 * account without credit, its value. Exactly three fields are new.
 */
final class CostBudgetCallersUnchangedTest extends TestCase
{
    use CostBudgetDoubles;

    /** 2026-12-11 12:00:00 UTC. */
    private const NOW = 1_796_990_400;

    /** The fields of the answer before the reload credit, with the PHP type of each. */
    private const FIELDS_BEFORE = [
        'allowed' => 'boolean',
        'used_cost' => 'string',
        'raw_cost' => 'string',
        'markup_percent' => 'double',
        'base_budget' => 'string',
        'topups' => 'string',
        'budget' => 'string',
        'remaining' => 'string',
        'percent' => 'double',
        'period_start' => 'integer',
        'period_end' => 'integer',
    ];

    private const FIELDS_ADDED = ['included_budget', 'credit_balance', 'reload'];

    /** @return iterable<string, array{float, float, float, ?ReloadTotals}> */
    public static function accounts(): iterable
    {
        yield 'a limited plan' => [10.0, 5.0, 0.0, null];
        yield 'a limited plan with a top-up' => [10.0, 50.0, 100.0, null];
        yield 'a limited plan over its budget' => [10.0, 9.5, 0.0, null];
        yield 'a limited plan with credit' => [10.0, 5.0, 0.0, new ReloadTotals('30.00', self::NOW - 60, null)];
        yield 'a plan without a budget' => [0.0, 5.0, 0.0, null];
        yield 'a plan without a budget, with a top-up and credit' => [0.0, 5.0, 100.0, new ReloadTotals('30.00', self::NOW - 60, null)];
    }

    #[DataProvider('accounts')]
    public function testTheAnswerKeepsEveryFieldItHadAndAddsThree(float $included, float $rawCost, float $topups, ?ReloadTotals $reloads): void
    {
        $answer = $this->service($included, $rawCost, $topups, $reloads)->checkCostBudget(new User());

        foreach (self::FIELDS_BEFORE as $field => $type) {
            self::assertArrayHasKey($field, $answer);
            self::assertSame($type, gettype($answer[$field]), $field);
        }
        self::assertEqualsCanonicalizing(
            [...array_keys(self::FIELDS_BEFORE), ...self::FIELDS_ADDED],
            array_keys($answer),
            'three fields are new, and no other',
        );
        self::assertSame($answer['base_budget'], $answer['included_budget'], 'the old name and the new one say the same');
    }

    public function testAnAccountWithoutCreditGetsTheFiguresItGotBefore(): void
    {
        // Raw 50 at the default markup of 2.5 % is 51.25 charged; 10 included plus a top-up of 100.
        $answer = $this->service(10.0, 50.0, 100.0, null)->checkCostBudget(new User());

        self::assertSame(
            [
                'used_cost' => '51.25',
                'raw_cost' => '50.00',
                'markup_percent' => 2.5,
                'base_budget' => '10.00',
                'topups' => '100.00',
                'allowed' => true,
                'budget' => '110.00',
                'remaining' => '58.75',
                'percent' => 46.6,
            ],
            array_intersect_key($answer, array_flip(['allowed', 'used_cost', 'raw_cost', 'markup_percent', 'base_budget', 'topups', 'budget', 'remaining', 'percent'])),
        );
        self::assertSame((int) strtotime('2026-12-01 00:00:00 UTC'), $answer['period_start']);
        self::assertSame((int) strtotime('2026-12-31 23:59:59 UTC'), $answer['period_end']);
        self::assertSame('0.00', $answer['credit_balance']);
        self::assertSame(['amount_eur' => null, 'auto' => false, 'state' => 'none'], $answer['reload'], 'a level without a default reload has no amount until its person chooses one');
    }

    public function testAPlanWithoutABudgetAnswersAsBefore(): void
    {
        $answer = $this->service(0.0, 5.0, 0.0, null)->checkCostBudget(new User());

        self::assertTrue($answer['allowed']);
        self::assertSame('0.00', $answer['budget']);
        self::assertSame('0.00', $answer['remaining']);
        self::assertSame(0.0, $answer['percent']);
        self::assertSame('5.13', $answer['used_cost']);
        self::assertNull($answer['reload']);
    }

    public function testTheBillingPeriodIsStillReadFromTheService(): void
    {
        $service = $this->service(10.0, 0.0, 0.0, null);
        $anchored = new User();
        $anchored->setPaymentDetails(['subscription' => ['subscription_start' => strtotime('2026-11-20 08:00:00 UTC')]]);

        self::assertSame(
            [(int) strtotime('2026-12-01 00:00:00 UTC'), (int) strtotime('2026-12-31 23:59:59 UTC')],
            $service->getBillingPeriod(new User()),
        );
        self::assertSame(
            [(int) strtotime('2026-11-20 00:00:00 UTC'), (int) strtotime('2026-12-19 23:59:59 UTC')],
            $service->getBillingPeriod($anchored),
        );
    }

    private function service(float $included, float $rawCost, float $topups, ?ReloadTotals $reloads): RateLimitService
    {
        $plan = (new Subscription())
            ->setName('Plan')
            ->setLevel('NEW')
            ->setPriceMonthly('0.00')
            ->setPriceYearly('0.00')
            ->setDescription('')
            ->setCostBudgetMonthly(number_format($included, 2, '.', ''));
        $subscriptions = $this->createStub(SubscriptionRepository::class);
        $subscriptions->method('findOneBy')->willReturn($plan);
        $topupRows = $this->createStub(TopupRepository::class);
        $topupRows->method('sumForUserInPeriod')->willReturn($topups);

        return new RateLimitService(
            $this->createStub(ConfigRepository::class),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            new PlanLimitEnforcement(new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_test_pro'])), $this->createStub(ConfigRepository::class)),
            $this->createStub(CostCalculationService::class),
            $this->costBudgetCalculator($subscriptions, $topupRows, $rawCost, $reloads, new MockClock(new \DateTimeImmutable('@'.self::NOW))),
        );
    }
}
