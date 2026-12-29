<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Repository\BillingReloadRepository;
use App\Repository\SubscriptionRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadAdmission;
use App\Service\Billing\Reload\ReloadCharger;
use App\Service\Billing\Reload\ReloadCredit;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\Reload\ReloadSettings;
use App\Service\Billing\Reload\ReloadSettingsChange;
use App\Service\Iam\Partner\PartnerPaidPlan;
use App\Tests\Support\BillingSettingsDoubles;
use App\Tests\Support\ReloadScene;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Money rule M5 for a reload by hand: the credit is the amount without
 * tax, whether the operator puts tax on top of a reload or includes it in
 * the price. Which of the two applies is the operator's switch
 * `BILLING/RELOAD_TAX_BEHAVIOR`, and its environment variable
 * `CONFIG_BILLING_RELOAD_TAX_BEHAVIOR` wins over the stored row.
 *
 * The charger is the real one over the real tables. Its settings read a
 * fixed environment, and the payment provider is the fake, which adds 19 %
 * tax here.
 */
final class ReloadTaxTest extends KernelTestCase
{
    use BillingSettingsDoubles;
    use ReloadScene;

    private const RUNNING = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload_tax', 'status' => 'active', 'plan' => 'EDU'];

    private FakeReloadChargeGateway $gateway;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->gateway = new FakeReloadChargeGateway();
        $this->gateway->taxPercent = 19;
    }

    protected function tearDown(): void
    {
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testWithTaxOnTopTheWholeAmountIsCredit(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_tax_on_top', 'subscription' => self::RUNNING]);

        $outcome = $this->charger()->now($user, 10);

        self::assertSame('exclusive', $this->gateway->callsOf('addItem')[0]['params']['tax_behavior'], 'the default');
        self::assertSame(1000, $this->gateway->callsOf('addItem')[0]['params']['amount']);
        self::assertSame('paid', $outcome->state);
        self::assertSame(10.0, $outcome->creditEur);
        self::assertSame('10.00', $this->reloadRows($user)[0]['BAMOUNT']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testWithTaxIncludedTheCreditIsTheAmountWithoutTheTax(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_tax_included', 'subscription' => self::RUNNING]);

        $outcome = $this->charger(env: ['CONFIG_BILLING_RELOAD_TAX_BEHAVIOR' => 'inclusive'])->now($user, 10);

        self::assertSame('inclusive', $this->gateway->callsOf('addItem')[0]['params']['tax_behavior']);
        self::assertSame(1000, $this->gateway->callsOf('addItem')[0]['params']['amount'], 'the person pays 10 euros');
        self::assertSame('paid', $outcome->state);
        self::assertSame(10, $outcome->amountEur);
        self::assertSame(8.4, $outcome->creditEur, 'and 1.60 of it is tax');
        self::assertSame('8.40', $this->reloadRows($user)[0]['BAMOUNT']);
        self::assertSame('8.40', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testTheVariableWinsOverTheStoredTaxBehaviour(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_tax_pinned', 'subscription' => self::RUNNING]);

        // The admin page stored `exclusive`; the environment pins `inclusive`.
        $outcome = $this->charger(env: ['CONFIG_BILLING_RELOAD_TAX_BEHAVIOR' => 'inclusive'], stored: ['RELOAD_TAX_BEHAVIOR' => 'exclusive'])->now($user, 10);

        self::assertSame('inclusive', $this->gateway->callsOf('addItem')[0]['params']['tax_behavior']);
        self::assertSame(8.4, $outcome->creditEur);
    }

    public function testTheStoredTaxBehaviourAppliesWithoutAVariable(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_tax_stored', 'subscription' => self::RUNNING]);

        $outcome = $this->charger(stored: ['RELOAD_TAX_BEHAVIOR' => 'inclusive'])->now($user, 10);

        self::assertSame('inclusive', $this->gateway->callsOf('addItem')[0]['params']['tax_behavior']);
        self::assertSame(8.4, $outcome->creditEur);
    }

    public function testTheAmountAndItsLimitsComeFromTheOperatorsVariablesToo(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_amount_pinned', 'subscription' => self::RUNNING]);
        $charger = $this->charger(env: ['CONFIG_BILLING_RELOAD_DEFAULT_EUR' => '{"EDU":25}']);

        $outcome = $charger->now($user, 25);

        self::assertSame(2500, $this->gateway->callsOf('addItem')[0]['params']['amount']);
        self::assertSame(25.0, $outcome->creditEur);
    }

    public function testStripesAutomaticTaxFollowsTheInstall(): void
    {
        $on = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_auto_tax_on', 'subscription' => self::RUNNING]);
        $off = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_auto_tax_off', 'subscription' => self::RUNNING]);

        $this->charger(automaticTax: true)->now($on, 10);
        $this->charger(automaticTax: false)->now($off, 10);

        self::assertSame(['enabled' => true], $this->gateway->callsOf('createInvoice')[0]['params']['automatic_tax']);
        self::assertSame(['enabled' => false], $this->gateway->callsOf('createInvoice')[1]['params']['automatic_tax']);
    }

    /**
     * The charger over the real tables, the fake provider, and settings
     * read from this environment and these stored rows.
     *
     * @param array<string, string> $env    variable name → text
     * @param array<string, string> $stored BCONFIG setting name → text
     */
    private function charger(array $env = [], array $stored = [], bool $automaticTax = true): ReloadCharger
    {
        $container = static::getContainer();
        $limits = new ReloadLimits($this->billingSettings($env, $stored), new NullLogger());
        $clock = $container->get(ClockInterface::class);

        return new ReloadCharger(
            new ReloadAdmission($container->get(BillingService::class), $container->get(SubscriptionRepository::class), new ReloadSettings($limits), $container->get(PartnerPaidPlan::class)),
            $this->reloads(),
            $container->get(UserRepository::class),
            $this->gateway,
            new ReloadCredit($this->reloads(), $clock, new NullLogger()),
            $limits,
            new ReloadSettingsChange(new ReloadSettings($limits), $limits, $container->get(UserRepository::class), $clock, new NullLogger()),
            $clock,
            new NullLogger(),
            $automaticTax,
        );
    }

    private function reloads(): BillingReloadRepository
    {
        return static::getContainer()->get(BillingReloadRepository::class);
    }
}
