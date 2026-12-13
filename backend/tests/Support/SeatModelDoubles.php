<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Model;
use App\Entity\User;
use App\Repository\SubscriptionRepository;
use App\Repository\UserLevelGrantRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\PlanAvailability;
use App\Service\Billing\SeatModelPolicy;
use App\Service\Billing\SeatModelRules;
use App\Service\Billing\StripePriceMap;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * The real seat rule over a fixed environment, fixed stored rows and
 * accounts the test names, for tests of the rule and of the code that asks
 * it. The models are rows a test builds itself: the live catalog changes
 * every week.
 */
trait SeatModelDoubles
{
    use BillingSettingsDoubles;

    /**
     * The settings of the rule. The switch is stored as on unless the test
     * stores or pins it itself. The clock stands still unless the test
     * hands in one it moves.
     *
     * @param array<string, string> $env    variable name → text
     * @param array<string, string> $stored BCONFIG setting name → text
     */
    private function seatModelRules(array $env = [], array $stored = [], bool $billing = true, ?LoggerInterface $logger = null, ?ClockInterface $clock = null): SeatModelRules
    {
        $stored += [BillingSetting::SEAT_MODEL_RULES->value => 'true'];
        $logger ??= new NullLogger();

        return new SeatModelRules(
            // The key and the price id are made up; a real one never reaches a test.
            $billing ? new BillingService('sk_test_suite', new StripePriceMap(['PRO' => 'price_1TestSuitePro'])) : new BillingService('', new StripePriceMap([])),
            $this->billingSettings($env, $stored, $logger),
            $logger,
            $clock ?? new MockClock(),
        );
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $stored
     * @param array<int, string>    $levels  account id → level code
     * @param list<string>          $forSale the plans this installation sells
     */
    private function seatModelPolicy(
        array $env = [],
        array $stored = [],
        bool $billing = true,
        array $levels = [],
        ?SeatModelRules $rules = null,
        array $forSale = ['EDU', 'CORE', 'PRO', 'TEAM', 'BUSINESS'],
    ): SeatModelPolicy {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(
            static fn (mixed $id): ?User => isset($levels[$id]) ? self::accountOn($levels[$id]) : null
        );

        return new SeatModelPolicy($rules ?? $this->seatModelRules($env, $stored, $billing), $users, $this->plansForSale($forSale));
    }

    /**
     * @param list<string> $levels
     */
    private function plansForSale(array $levels): PlanAvailability
    {
        // Made-up price ids, one per plan on sale, and nobody who still pays for Legacy Pro.
        $prices = new StripePriceMap(array_combine($levels, array_map(static fn (string $level): string => 'price_1TestSuite'.ucfirst(strtolower($level)), $levels)));

        return new PlanAvailability(
            new BillingService('sk_test_suite', $prices),
            $this->createStub(SubscriptionRepository::class),
            $prices,
            new LegacyPriceSlot($prices, $this->createStub(UserLevelGrantRepository::class)),
        );
    }

    private static function accountOn(string $level): User
    {
        return (new User())->setUserLevel($level);
    }

    /** A model row with an output price, as the catalog stores one. */
    private static function modelRow(string $providerId, float $priceOut, string $tag = 'chat', string $outUnit = 'per1M', string $service = 'test'): Model
    {
        return (new Model())
            ->setService($service)
            ->setName('Seat rule '.$providerId)
            ->setProviderId($providerId)
            ->setTag($tag)
            ->setSelectable(1)
            ->setActive(1)
            ->setPriceIn(0.0)
            ->setPriceOut($priceOut)
            ->setOutUnit($outUnit);
    }
}
