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
 *
 * Unless a test stores its own, the frontier services are `lab` and
 * `house`, and the plans of the lab's models are: {@see EDU_MODEL} for EDU,
 * {@see CORE_MODEL} for CORE, {@see NO_PLAN_MODEL} for no plan. Every other
 * model of `lab` or `house`, {@see PRO_MODEL} among them, is not assigned
 * and so for PRO only. A model of any other service ({@see OPEN_SERVICE})
 * is open to every plan.
 */
trait SeatModelDoubles
{
    use BillingSettingsDoubles;

    /** The frontier service of the rows a test builds. */
    public const LAB = 'lab';

    /** A service that is not a frontier service: its models are open to every plan. */
    public const OPEN_SERVICE = 'open';

    public const EDU_MODEL = 'edu-model';

    public const CORE_MODEL = 'core-model';

    /** Not named in the plan setting, so for PRO only. */
    public const PRO_MODEL = 'pro-model';

    public const NO_PLAN_MODEL = 'offered-to-none';

    /** The services the rows of the tests belong to, besides those of the default frontier list. */
    public const KNOWN_SERVICES = [self::LAB, 'house', self::OPEN_SERVICE, 'huggingface', 'ollama', 'x.ai_2', 'test', 'openai', 'anthropic', 'google', 'meta', 'xai'];

    /** The plans of the lab's models, as the doubles store them unless a test stores its own. */
    public const LAB_PLANS = '{"lab:edu-model":"EDU","lab:core-model":"CORE","lab:offered-to-none":"NONE"}';

    /**
     * The settings of the rule. The switch is stored as on, and the
     * frontier services and the plans of the lab's models as the class
     * comment says, unless the test stores or pins them itself. The clock
     * stands still unless the test hands in one it moves.
     *
     * @param array<string, string> $env    variable name → text
     * @param array<string, string> $stored BCONFIG setting name → text
     */
    private function seatModelRules(array $env = [], array $stored = [], bool $billing = true, ?LoggerInterface $logger = null, ?ClockInterface $clock = null): SeatModelRules
    {
        $stored += [
            BillingSetting::SEAT_MODEL_RULES->value => 'true',
            BillingSetting::FRONTIER_SERVICES->value => self::LAB.',house',
            BillingSetting::PLAN_MODELS->value => self::LAB_PLANS,
        ];
        $logger ??= new NullLogger();

        return new SeatModelRules(
            // The key and the price id are made up; a real one never reaches a test.
            $billing ? new BillingService('sk_test_suite', new StripePriceMap(['PRO' => 'price_1TestSuitePro'])) : new BillingService('', new StripePriceMap([])),
            $this->billingSettings($env, $stored, $logger),
            $logger,
            $clock ?? new MockClock(),
            self::KNOWN_SERVICES,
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
            $this->appOnlyPlans(),
        );
    }

    private static function accountOn(string $level): User
    {
        return (new User())->setUserLevel($level);
    }

    /**
     * A model row as the catalog stores one, of the lab unless the test
     * names another service. The price matters only where the cheapest
     * model is looked for; the plan of a model does not depend on it.
     */
    private static function modelRow(string $providerId, string $tag = 'chat', string $service = self::LAB, float $priceOut = 1.0): Model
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
            ->setOutUnit('per1M');
    }
}
