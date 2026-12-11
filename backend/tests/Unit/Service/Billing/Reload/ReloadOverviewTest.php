<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\Reload;

use App\Entity\Config;
use App\Entity\User;
use App\Repository\BillingReloadRepository;
use App\Repository\ConfigRepository;
use App\Service\Billing\BillingMonth;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSettings;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\Reload\ReloadOverview;
use App\Service\Billing\Reload\ReloadSettings;
use App\Service\Billing\StripePriceMap;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * Money rule M10 as a member sees it: `auto_available` says whether this
 * install reloads without a click at all. It follows the operator's switch
 * `BILLING/AUTO_RELOAD` on every call, and it is never true on an install
 * that does not enforce the cost budget. The settings are a double here;
 * the read of the stored row is `AutoReloadSwitchTest`.
 */
final class ReloadOverviewTest extends TestCase
{
    /** 2026-12-11 12:00:00 UTC. */
    private const NOW = 1_796_990_400;

    /** The stored BCONFIG value of BILLING/AUTO_RELOAD; null when there is no row. */
    private ?string $storedSwitch = null;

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

    private function overview(bool $gateOn = true, bool $billingOn = true): ReloadOverview
    {
        $config = $this->createStub(ConfigRepository::class);
        $config->method('findByOwnerGroupAndSetting')->willReturnCallback(
            function (int $ownerId, string $group, string $setting): ?Config {
                if ('AUTO_RELOAD' !== $setting || null === $this->storedSwitch) {
                    return null;
                }

                return (new Config())->setOwnerId(0)->setGroup($group)->setSetting($setting)->setValue($this->storedSwitch);
            }
        );
        $limits = new ReloadLimits(new BillingSettings($config, new NullLogger()), new NullLogger());

        $reloads = $this->createStub(BillingReloadRepository::class);
        $reloads->method('openFor')->willReturn(null);
        $reloads->method('countAutomaticInPeriod')->willReturn(0);

        $billing = $billingOn ? new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_test_pro'])) : new BillingService('', new StripePriceMap([]));

        return new ReloadOverview(
            new ReloadSettings($limits),
            $limits,
            $reloads,
            new BillingMonth(),
            new PremiumFeatureGate($billing, $gateOn),
            new MockClock(new \DateTimeImmutable('@'.self::NOW)),
        );
    }
}
