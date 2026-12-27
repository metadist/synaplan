<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\Reload;

use App\Entity\Subscription;
use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\BillingReloadRepository;
use App\Repository\ConfigRepository;
use App\Repository\SubscriptionRepository;
use App\Service\Auth\Provider\OidcPartnerPlan;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Billing\BillingMonth;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSettings;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\Reload\ReloadAdmission;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\Reload\ReloadOverview;
use App\Service\Billing\Reload\ReloadSettings;
use App\Service\Billing\StripePriceMap;
use App\Service\Iam\Partner\PartnerPaidPlan;
use App\Tests\Support\MemoryLevelGrants;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * Money rule M10 as a member sees it: `auto_available` says whether this
 * install reloads without a click at all. It follows the operator's switch
 * `BILLING/AUTO_RELOAD` on every call, and it is never true on an install
 * that does not enforce the cost budget. The settings are a double here;
 * the read of the stored row is `AutoReloadSwitchTest`.
 *
 * `replaces_topup` says which accounts the limit dialog offers a reload:
 * the seats, and only where a reload would not be refused.
 */
final class ReloadOverviewTest extends TestCase
{
    use MemoryLevelGrants;

    /** 2026-12-11 12:00:00 UTC. */
    private const NOW = 1_796_990_400;

    /** The stored BCONFIG value of BILLING/AUTO_RELOAD; null when there is no row. */
    private ?string $storedSwitch = null;

    /** The stored `BILLING.RELOAD_MAX_PER_PERIOD`; null is "no row". */
    private ?string $storedMost = null;

    /** The monthly budget of every plan, in euros. Zero is a plan without a usage limit. */
    private string $planBudget = '3.00';

    public function testAutomaticReloadsAreOffUntilTheOperatorSwitchesThemOn(): void
    {
        self::assertFalse($this->overview()->for(new User())['auto_available']);
    }

    public function testTheSwitchIsReadOnEveryCall(): void
    {
        $overview = $this->overview();

        $this->storedSwitch = 'true';
        self::assertTrue($overview->for(new User())['auto_available']);

        $this->storedSwitch = 'false';
        self::assertFalse($overview->for(new User())['auto_available'], 'the overview keeps no copy of the switch');
    }

    public function testAMonthThatAllowsNoAutomaticReloadOffersNone(): void
    {
        $this->storedSwitch = 'true';
        $this->storedMost = '0';

        self::assertFalse($this->overview()->for(new User())['auto_available'], 'a switch nobody can use is not offered');
    }

    public function testWithoutAnEnforcedBudgetNothingReloadsByItself(): void
    {
        $this->storedSwitch = 'true';

        self::assertFalse($this->overview(gateOn: false)->for(new User())['auto_available'], 'the budget gate is off');
        self::assertFalse($this->overview(billingOn: false)->for(new User())['auto_available'], 'the install has no Stripe billing');
    }

    public function testThePersonsOwnSwitchDoesNotChangeWhatTheInstallAllows(): void
    {
        $optedIn = new User();
        $optedIn->setPaymentDetails([
            'subscription' => ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'active'],
            'reload' => ['amount_eur' => 30, 'auto' => true, 'consent_at' => self::NOW - 60, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_pro'],
        ]);

        $view = $this->overview()->for($optedIn);

        self::assertTrue($view['auto'], 'the person agreed');
        self::assertFalse($view['auto_available'], 'and still nothing is charged while the operator has it off');
    }

    public function testASeatIsOfferedAReloadAndTheOtherLevelsKeepTheTopUp(): void
    {
        $offered = [];
        foreach (AccountLevel::CODES as $level) {
            $offered[$level] = $this->overview()->for($this->onLevel($level))['replaces_topup'];
        }

        self::assertSame(
            ['NEW' => false, 'EDU' => true, 'CORE' => true, 'PRO' => true, 'LPRO' => false, 'TEAM' => false, 'BUSINESS' => false, 'ADMIN' => false],
            $offered,
        );
    }

    public function testASeatIsNotOfferedAReloadThatWouldBeRefused(): void
    {
        $store = $this->onLevel('EDU', ['subscription' => ['source' => 'apple', 'status' => 'active']]);
        self::assertFalse($this->overview()->for($store)['replaces_topup'], 'an app store bills the account');

        self::assertFalse($this->overview(billingOn: false)->for($this->onLevel('EDU'))['replaces_topup'], 'the install has no Stripe billing');

        $this->planBudget = '0.00';
        self::assertFalse($this->overview()->for($this->onLevel('EDU'))['replaces_topup'], 'the plan has no usage limit');
    }

    public function testAPartnersCustomerKeepsTheTopUpUnlessTheyRunAStripeSubscriptionOfTheirOwn(): void
    {
        $customer = $this->onLevel('CORE')->setUserDetails(['oidc_partner' => 'acme']);
        self::assertFalse($this->overview()->for($customer)['replaces_topup'], 'the partner pays for the plan: more usage is the top-up');

        $own = $this->onLevel('CORE', ['subscription' => ['source' => 'stripe', 'status' => 'active', 'stripe_subscription_id' => 'sub_test_own']])
            ->setUserDetails(['oidc_partner' => 'acme']);
        self::assertTrue($this->overview()->for($own)['replaces_topup'], 'Stripe bills this person for a plan of their own');

        $other = $this->onLevel('CORE')->setUserDetails(['oidc_partner' => 'beta']);
        self::assertTrue($this->overview()->for($other)['replaces_topup'], 'a partner that does not pay changes nothing');
    }

    public function testASeatSomebodyElseBillsStillHasItsBudgetShown(): void
    {
        $store = $this->onLevel('EDU', ['subscription' => ['source' => 'apple', 'status' => 'active']]);
        self::assertTrue($this->overview()->for($store)['seat_budget'], 'an app store bills the account');

        $customer = $this->onLevel('CORE')->setUserDetails(['oidc_partner' => 'acme']);
        self::assertTrue($this->overview()->for($customer)['seat_budget'], 'a partner pays for the plan');

        self::assertFalse($this->overview()->for($this->onLevel('TEAM'))['seat_budget'], 'a level that is no seat keeps its own page');
        self::assertFalse($this->overview(billingOn: false)->for($this->onLevel('EDU'))['seat_budget'], 'the install has no Stripe billing');

        $this->planBudget = '0.00';
        self::assertFalse($this->overview()->for($this->onLevel('EDU'))['seat_budget'], 'the plan has no usage limit');
    }

    public function testAPlanThatEndsWithThisBillingMonthDoesNotRenew(): void
    {
        $stripe = ['source' => 'stripe', 'status' => 'active', 'stripe_subscription_id' => 'sub_test_own'];
        $soon = self::NOW + 3 * 86_400;
        $nextYear = self::NOW + 300 * 86_400;

        self::assertTrue($this->overview()->for($this->onLevel('EDU'))['plan_renews'], 'a seat without a subscription has its amount every month');
        self::assertTrue($this->overview()->for($this->onLevel('EDU', ['subscription' => [...$stripe, 'subscription_end' => $soon]]))['plan_renews'], 'the end of a paid period is a renewal');
        self::assertFalse($this->overview()->for($this->onLevel('EDU', ['subscription' => [...$stripe, 'status' => 'canceling', 'cancel_at_period_end' => true, 'subscription_end' => $soon]]))['plan_renews'], 'cancelled for the end of the paid period');
        self::assertFalse($this->overview()->for($this->onLevel('EDU', ['subscription' => [...$stripe, 'cancel_at' => $soon]]))['plan_renews'], 'cancelled for a date in this billing month');
        self::assertTrue($this->overview()->for($this->onLevel('EDU', ['subscription' => [...$stripe, 'cancel_at' => $nextYear]]))['plan_renews'], 'cancelled for a later month: the next amount still comes');
        self::assertFalse($this->overview()->for($this->onLevel('EDU', ['subscription' => ['source' => 'apple', 'status' => 'active', 'cancel_at_period_end' => true, 'subscription_end' => $soon]]))['plan_renews'], 'a store subscription that does not renew');
    }

    public function testTheAnswerHoldsThePersonsOwnNumberAndThresholdAndTheMostTheyCanChoose(): void
    {
        $unchosen = $this->overview()->for($this->onLevel('EDU'));
        self::assertSame([5, 1.0], [$unchosen['cap'], $unchosen['trigger_eur']]);
        self::assertSame(5, $unchosen['limits']['max_per_period']);

        $chosen = $this->overview()->for($this->onLevel('EDU', ['reload' => ['amount_eur' => 20, 'max_per_period' => 2, 'trigger_eur' => 5]]));
        self::assertSame([2, 5.0], [$chosen['cap'], $chosen['trigger_eur']]);
        self::assertSame(5, $chosen['limits']['max_per_period'], 'the select offers one to five, whatever was chosen');
        self::assertSame(1.0, $chosen['limits']['trigger_eur'], 'what applies to an account that chose none');
    }

    /** The partner `acme` pays for its people; nobody else does. */
    private function partnerPlans(): PartnerPaidPlan
    {
        $acme = OidcProvider::partner('acme', 'ACME', 'https://login.acme.example/realms/main', 'synaplan', 'test-partner-acme-secret', plan: new OidcPartnerPlan(true, 'CORE'));

        return new PartnerPaidPlan(OidcProvidersFixture::withPartners('', $acme), $this->levelGrants(), $this->createStub(EntityManagerInterface::class));
    }

    private function overview(bool $gateOn = true, bool $billingOn = true): ReloadOverview
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('ownValues')->willReturnCallback(
            fn (): array => array_filter(['AUTO_RELOAD' => $this->storedSwitch, 'RELOAD_MAX_PER_PERIOD' => $this->storedMost], static fn (?string $value): bool => null !== $value)
        );
        $limits = new ReloadLimits(new BillingSettings($config, new NullLogger()), new NullLogger());

        $reloads = $this->createStub(BillingReloadRepository::class);
        $reloads->method('openFor')->willReturn(null);
        $reloads->method('countAutomaticInPeriod')->willReturn(0);

        $billing = $billingOn ? new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_test_pro'])) : new BillingService('', new StripePriceMap([]));

        // Every plan has the monthly budget of $this->planBudget.
        $plans = $this->createStub(SubscriptionRepository::class);
        $plans->method('findOneBy')->willReturnCallback(fn (): Subscription => (new Subscription())->setCostBudgetMonthly($this->planBudget));

        return new ReloadOverview(
            new ReloadSettings($limits),
            $limits,
            $reloads,
            new BillingMonth(),
            new PremiumFeatureGate($billing, $gateOn),
            new ReloadAdmission($billing, $plans, new ReloadSettings($limits), $this->partnerPlans()),
            new MockClock(new \DateTimeImmutable('@'.self::NOW)),
        );
    }

    /**
     * An account on $level with these payment details.
     *
     * @param array<string, mixed> $paymentDetails
     */
    private function onLevel(string $level, array $paymentDetails = []): User
    {
        return (new User())->setUserLevel($level)->setPaymentDetails($paymentDetails);
    }
}
