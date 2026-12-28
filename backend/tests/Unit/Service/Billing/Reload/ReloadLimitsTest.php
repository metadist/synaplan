<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\Reload;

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
 * M11). A limit that makes no sense gives the default in code. The switch
 * for automatic reloads fails closed: a variable that is set and cannot be
 * read switches it off (money rule M10). That a stored "off" is seen from
 * the next request on is proven on the real repository, in
 * `AutoReloadSwitchTest`.
 */
final class ReloadLimitsTest extends TestCase
{
    use BillingSettingsDoubles;

    public function testTheDefaultsInCode(): void
    {
        $limits = $this->limits();

        self::assertFalse($limits->autoReloadOn(), 'no install charges by itself until its operator says so');
        self::assertSame(1.0, $limits->triggerEur());
        self::assertSame(5, $limits->maxPerPeriod());
        self::assertSame([10, 200], $limits->range());
        self::assertSame('exclusive', $limits->taxBehavior());
        self::assertSame(10, $limits->defaultEurFor('EDU'));
        self::assertSame(30, $limits->defaultEurFor('CORE'));
        self::assertSame(50, $limits->defaultEurFor('PRO'));
        self::assertNull($limits->defaultEurFor('LPRO'), 'only the seats have a default reload');
        self::assertNull($limits->defaultEurFor('TEAM'));
        self::assertNull($limits->defaultEurFor('BUSINESS'));
        self::assertNull($limits->defaultEurFor('NEW'));
    }

    public function testALevelWithoutADefaultReloadsOnlyTheAmountItsPersonChose(): void
    {
        $limits = $this->limits();

        self::assertNull($limits->amountFor('TEAM', null), 'nothing chosen and no default: nothing to reload');
        self::assertSame(40, $limits->amountFor('TEAM', 40), 'the person opted in with an amount of their own');
        self::assertSame(10, $limits->amountFor('TEAM', 3), 'which is moved into the limits like every chosen amount');
        self::assertNull($limits->amountFor('TEAM', '40'), 'text is not a stored amount');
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
        self::assertNull($limits->defaultEurFor('EDU'), 'the map is the whole list: a level it leaves out has no default');
        self::assertSame('inclusive', $limits->taxBehavior());
    }

    public function testTheVariableSwitchesAutomaticReloadsOffOverAStoredOn(): void
    {
        $limits = $this->limits(env: ['CONFIG_BILLING_AUTO_RELOAD' => 'false'], stored: ['AUTO_RELOAD' => 'true']);

        self::assertFalse($limits->autoReloadOn());
    }

    /** @return iterable<string, array{string}> */
    public static function pinsThatAreNoBoolean(): iterable
    {
        yield 'a word the reader does not know' => ['disabled'];
        yield 'a typo' => ['fasle'];
        yield 'a number that is no switch' => ['2'];
    }

    #[DataProvider('pinsThatAreNoBoolean')]
    public function testAVariableThatCannotBeReadSwitchesAutomaticReloadsOff(string $pin): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $settings = $this->billingSettings(['CONFIG_BILLING_AUTO_RELOAD' => $pin], ['AUTO_RELOAD' => 'true'], $logger);

        self::assertFalse(new ReloadLimits($settings, new NullLogger())->autoReloadOn(), 'the stored "on" does not apply: this switch stops charges');
    }

    public function testOnlyTheSwitchFailsClosed(): void
    {
        $limits = $this->limits(
            env: ['CONFIG_BILLING_RELOAD_MAX_PER_PERIOD' => '1x', 'CONFIG_BILLING_AUTO_RELOAD' => ' '],
            stored: ['RELOAD_MAX_PER_PERIOD' => '2', 'AUTO_RELOAD' => 'true'],
        );

        self::assertSame(2, $limits->maxPerPeriod(), 'for every other setting the stored row applies when the variable cannot be read');
        self::assertTrue($limits->autoReloadOn(), 'a variable that is empty is not set');
    }

    public function testNothingIsRememberedBetweenTwoCalls(): void
    {
        // The double answers with the row as it is stored at each call. What
        // the real repository does inside one process is in AutoReloadSwitchTest.
        $stored = 'true';
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('ownValues')->willReturnCallback(
            static function () use (&$stored): array {
                return ['AUTO_RELOAD' => $stored];
            }
        );
        $limits = new ReloadLimits(new BillingSettings($repository, new NullLogger()), new NullLogger());

        self::assertTrue($limits->autoReloadOn());
        $stored = 'false';
        self::assertFalse($limits->autoReloadOn(), 'this class keeps no copy of the switch');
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

        self::assertSame([10, 200], $this->limits(env: $env, logger: $logger)->range());
    }

    /** @return iterable<string, array{array<string, string>, array{0: int, 1: int}}> */
    public static function upperLimitsThatAreBroken(): iterable
    {
        yield 'a letter O for a zero' => [['CONFIG_BILLING_RELOAD_MAX_EUR' => '5O'], [10, 200]];
        yield 'zero' => [['CONFIG_BILLING_RELOAD_MAX_EUR' => '0'], [10, 200]];
        yield 'readable, and under the minimum' => [['CONFIG_BILLING_RELOAD_MAX_EUR' => '50', 'CONFIG_BILLING_RELOAD_MIN_EUR' => '100'], [10, 200]];
    }

    /**
     * @param array<string, string> $env
     * @param array{0: int, 1: int} $range
     */
    #[DataProvider('upperLimitsThatAreBroken')]
    public function testABrokenUpperLimitMeansTheDefaultOneNotAStricterOne(array $env, array $range): void
    {
        self::assertSame($range, $this->limits(env: $env)->range());
        self::assertSame(5, $this->limits(env: ['CONFIG_BILLING_RELOAD_MAX_PER_PERIOD' => '1x'])->maxPerPeriod(), 'a cap that cannot be read is the default cap');
    }

    public function testAChosenAmountIsMovedToTheNearerLimitAndNeverToTheDefault(): void
    {
        $limits = $this->limits(env: ['CONFIG_BILLING_RELOAD_MIN_EUR' => '20', 'CONFIG_BILLING_RELOAD_MAX_EUR' => '40']);

        self::assertSame(30, $limits->amountFor('PRO', 30));
        self::assertSame(40, $limits->amountFor('PRO', 300), 'above the maximum reads as the maximum');
        self::assertSame(20, $limits->amountFor('PRO', 10), 'below the minimum reads as the minimum');
        self::assertSame(40, $limits->amountFor('PRO', null), 'only a person who chose nothing gets the default of the level');
    }

    public function testOnlyAChosenAmountThatIsNotUnderTheMinimumIsChargedWithoutAClick(): void
    {
        $limits = $this->limits(env: ['CONFIG_BILLING_RELOAD_MIN_EUR' => '20', 'CONFIG_BILLING_RELOAD_MAX_EUR' => '40']);

        self::assertTrue($limits->mayChargeWithoutAClick(20));
        self::assertTrue($limits->mayChargeWithoutAClick(300), 'it is charged as the maximum, which is less than the person chose');
        self::assertFalse($limits->mayChargeWithoutAClick(19), 'the minimum would be more than the person chose');
        self::assertFalse($limits->mayChargeWithoutAClick(null), 'nobody chose an amount');
        self::assertFalse($limits->mayChargeWithoutAClick('30'));
    }

    public function testOneBoundUnderOneEuroKeepsTheOther(): void
    {
        self::assertSame([10, 80], $this->limits(env: ['CONFIG_BILLING_RELOAD_MIN_EUR' => '0', 'CONFIG_BILLING_RELOAD_MAX_EUR' => '80'])->range());
    }

    /** @return iterable<string, array{string}> */
    public static function defaultMapsThatAreNoMap(): iterable
    {
        yield 'a list' => ['[10,30,50]'];
        yield 'an empty list, which is no empty map' => ['[]'];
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

    #[DataProvider('defaultMapsThatAreNoMap')]
    public function testAStoredDefaultMapThatIsNoMapGivesTheDefaultsInCodeToo(string $json): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('warning');
        $limits = $this->limits(stored: ['RELOAD_DEFAULT_EUR' => $json], logger: $logger);

        self::assertSame(30, $limits->defaultEurFor('CORE'));
    }

    public function testAnEmptyObjectIsAMapThatGivesNoLevelADefault(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        foreach ([$this->limits(env: ['CONFIG_BILLING_RELOAD_DEFAULT_EUR' => '{}'], logger: $logger), $this->limits(stored: ['RELOAD_DEFAULT_EUR' => '{}'], logger: $logger)] as $limits) {
            self::assertNull($limits->defaultEurFor('EDU'));
            self::assertNull($limits->defaultEurFor('CORE'));
            self::assertSame(25, $limits->amountFor('EDU', 25), 'an amount the person chose still applies');
        }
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
        self::assertSame(5, $limits->maxPerPeriod());
        self::assertSame(0, $this->limits(env: ['CONFIG_BILLING_RELOAD_MAX_PER_PERIOD' => '0'])->maxPerPeriod(), 'zero is a value: no automatic reload at all');
        self::assertSame(0.0, $this->limits(env: ['CONFIG_BILLING_RELOAD_TRIGGER_EUR' => '0'])->triggerEur());
    }

    public function testAnInstallStartsAutomaticReloadsOnlyWithTheSwitchOnAndAMonthThatAllowsOne(): void
    {
        self::assertFalse($this->limits()->startsAutomaticReloads(), 'the switch is off by default');
        self::assertTrue($this->limits(env: ['CONFIG_BILLING_AUTO_RELOAD' => 'true'])->startsAutomaticReloads());
        self::assertFalse($this->limits(env: ['CONFIG_BILLING_AUTO_RELOAD' => 'true', 'CONFIG_BILLING_RELOAD_MAX_PER_PERIOD' => '0'])->startsAutomaticReloads(), 'a month that allows none is the switch off');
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
