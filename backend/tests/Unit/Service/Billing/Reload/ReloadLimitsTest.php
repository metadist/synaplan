<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\Reload;

use App\Entity\Config;
use App\Repository\ConfigRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\BillingSettings;
use App\Service\Billing\Reload\ReloadLimits;
use App\Tests\Support\BillingSettingsDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The operator's reload switches. Each has a variable that wins (money rule
 * M11), and a value that makes no sense never reaches a charge: the default
 * applies. The switch for automatic reloads is read on every call, so "off"
 * holds from the next request on (money rule M10).
 */
final class ReloadLimitsTest extends TestCase
{
    use BillingSettingsDoubles;

    public function testTheDefaultsInCode(): void
    {
        $limits = $this->limits();

        self::assertFalse($limits->autoReloadOn(), 'no install charges by itself until its operator says so');
        self::assertSame(1.0, $limits->triggerEur());
        self::assertSame(3, $limits->maxPerPeriod());
        self::assertSame([10, 500], $limits->range());
        self::assertSame('exclusive', $limits->taxBehavior());
        self::assertSame(10, $limits->defaultEurFor('EDU'));
        self::assertSame(30, $limits->defaultEurFor('CORE'));
        self::assertSame(50, $limits->defaultEurFor('PRO'));
        self::assertSame(10, $limits->defaultEurFor('BUSINESS'));
        self::assertSame(10, $limits->defaultEurFor('NEW'));
    }

    public function testEachSwitchFollowsItsVariable(): void
    {
        $limits = $this->limits(env: [
            'CONFIG_BILLING_AUTO_RELOAD' => 'true',
            'CONFIG_BILLING_RELOAD_TRIGGER_EUR' => '2.50',
            'CONFIG_BILLING_RELOAD_MAX_PER_PERIOD' => '5',
            'CONFIG_BILLING_RELOAD_MIN_EUR' => '5',
            'CONFIG_BILLING_RELOAD_MAX_EUR' => '200',
            'CONFIG_BILLING_RELOAD_DEFAULT_EUR' => '{"PRO":100,"team":40}',
            'CONFIG_BILLING_RELOAD_TAX_BEHAVIOR' => 'inclusive',
        ]);

        self::assertTrue($limits->autoReloadOn());
        self::assertSame(2.5, $limits->triggerEur());
        self::assertSame(5, $limits->maxPerPeriod());
        self::assertSame([5, 200], $limits->range());
        self::assertSame(100, $limits->defaultEurFor('PRO'));
        self::assertSame(40, $limits->defaultEurFor('TEAM'), 'a level code is matched whatever its case');
        self::assertSame(10, $limits->defaultEurFor('EDU'));
        self::assertSame('inclusive', $limits->taxBehavior());
    }

    public function testTheVariableSwitchesAutomaticReloadsOffOverAStoredOn(): void
    {
        $limits = $this->limits(env: ['CONFIG_BILLING_AUTO_RELOAD' => 'false'], stored: ['AUTO_RELOAD' => 'true']);

        self::assertFalse($limits->autoReloadOn());
    }

    public function testSwitchingAutomaticReloadsOffHoldsFromTheNextRead(): void
    {
        $stored = 'true';
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('findByOwnerGroupAndSetting')->willReturnCallback(
            static function (int $ownerId, string $group, string $setting) use (&$stored): Config {
                return (new Config())->setOwnerId(0)->setGroup($group)->setSetting($setting)->setValue($stored);
            }
        );
        $limits = new ReloadLimits(new BillingSettings($repository, new NullLogger()), new NullLogger());

        self::assertTrue($limits->autoReloadOn());
        $stored = 'false';
        self::assertFalse($limits->autoReloadOn(), 'the same service object, one read later: nothing is remembered');
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function rangesThatMakeNoSense(): iterable
    {
        yield 'the minimum is above the maximum' => [['CONFIG_BILLING_RELOAD_MIN_EUR' => '50', 'CONFIG_BILLING_RELOAD_MAX_EUR' => '20']];
        yield 'the minimum is above the default maximum' => [['CONFIG_BILLING_RELOAD_MIN_EUR' => '600']];
        yield 'the maximum is under the default minimum' => [['CONFIG_BILLING_RELOAD_MAX_EUR' => '5']];
        yield 'both are under one euro' => [['CONFIG_BILLING_RELOAD_MIN_EUR' => '0', 'CONFIG_BILLING_RELOAD_MAX_EUR' => '-20']];
    }

    /** @param array<string, string> $env */
    #[DataProvider('rangesThatMakeNoSense')]
    public function testARangeThatMakesNoSenseGivesBothDefaults(array $env): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('warning');

        self::assertSame([10, 500], $this->limits(env: $env, logger: $logger)->range());
    }

    public function testOneBoundUnderOneEuroKeepsTheOther(): void
    {
        self::assertSame([10, 80], $this->limits(env: ['CONFIG_BILLING_RELOAD_MIN_EUR' => '0', 'CONFIG_BILLING_RELOAD_MAX_EUR' => '80'])->range());
    }

    /** @return iterable<string, array{string}> */
    public static function defaultMapsThatAreNoMap(): iterable
    {
        yield 'a list' => ['[10,30,50]'];
        yield 'an amount that is not whole' => ['{"EDU":10.5}'];
        yield 'an amount of zero' => ['{"EDU":0}'];
        yield 'an amount that is text' => ['{"EDU":"ten"}'];
        yield 'an amount that is an object' => ['{"EDU":{"eur":10}}'];
    }

    #[DataProvider('defaultMapsThatAreNoMap')]
    public function testADefaultMapThatIsNoMapGivesTheDefaultsInCode(string $json): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('warning');
        $limits = $this->limits(env: ['CONFIG_BILLING_RELOAD_DEFAULT_EUR' => $json], logger: $logger);

        self::assertSame(30, $limits->defaultEurFor('CORE'));
    }

    public function testADefaultIsAlwaysAnAmountThePersonCouldChoose(): void
    {
        $narrow = $this->limits(env: ['CONFIG_BILLING_RELOAD_MIN_EUR' => '20', 'CONFIG_BILLING_RELOAD_MAX_EUR' => '40']);

        self::assertSame(20, $narrow->defaultEurFor('EDU'), '10 is raised to the minimum');
        self::assertSame(30, $narrow->defaultEurFor('CORE'));
        self::assertSame(40, $narrow->defaultEurFor('PRO'), '50 is lowered to the maximum');
    }

    public function testATaxBehaviorThatIsNotKnownIsExclusive(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        self::assertSame('exclusive', $this->limits(env: ['CONFIG_BILLING_RELOAD_TAX_BEHAVIOR' => 'gross'], logger: $logger)->taxBehavior());
        self::assertSame('inclusive', $this->limits(stored: ['RELOAD_TAX_BEHAVIOR' => ' Inclusive '])->taxBehavior());
    }

    public function testATriggerOrACapBelowZeroGivesTheDefault(): void
    {
        $limits = $this->limits(env: ['CONFIG_BILLING_RELOAD_TRIGGER_EUR' => '-1', 'CONFIG_BILLING_RELOAD_MAX_PER_PERIOD' => '-3']);

        self::assertSame(1.0, $limits->triggerEur());
        self::assertSame(3, $limits->maxPerPeriod());
        self::assertSame(0, $this->limits(env: ['CONFIG_BILLING_RELOAD_MAX_PER_PERIOD' => '0'])->maxPerPeriod(), 'zero is a value: no automatic reload at all');
        self::assertSame(0.0, $this->limits(env: ['CONFIG_BILLING_RELOAD_TRIGGER_EUR' => '0'])->triggerEur());
    }

    public function testEveryReloadSwitchIsOnTheSettingsList(): void
    {
        $names = array_map(static fn (BillingSetting $setting): string => $setting->value, BillingSetting::cases());

        foreach (['AUTO_RELOAD', 'RELOAD_TRIGGER_EUR', 'RELOAD_MAX_PER_PERIOD', 'RELOAD_MIN_EUR', 'RELOAD_MAX_EUR', 'RELOAD_DEFAULT_EUR', 'RELOAD_TAX_BEHAVIOR'] as $name) {
            self::assertContains($name, $names);
        }
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $stored
     */
    private function limits(array $env = [], array $stored = [], ?LoggerInterface $logger = null): ReloadLimits
    {
        return new ReloadLimits($this->billingSettings($env, $stored), $logger ?? new NullLogger());
    }
}
