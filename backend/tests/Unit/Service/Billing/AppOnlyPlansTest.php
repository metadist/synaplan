<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Model\AccountLevel;
use App\Service\Billing\AppOnlyPlans;
use App\Service\Billing\BillingSetting;
use App\Tests\Support\BillingSettingsDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which plans an operator keeps for the mobile app, as the setting names
 * them. A value that cannot be read never takes a plan off the web by
 * accident, and it is reported.
 */
final class AppOnlyPlansTest extends TestCase
{
    use BillingSettingsDoubles;

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function values(): iterable
    {
        yield 'nothing set' => ['', [], true];
        yield 'two plans' => ['TEAM,BUSINESS', ['TEAM', 'BUSINESS'], true];
        yield 'lower case, spaces, a trailing comma' => [' team , Business, ', ['TEAM', 'BUSINESS'], true];
        yield 'semicolons, as in a values file' => ['TEAM;BUSINESS', ['TEAM', 'BUSINESS'], true];
        yield 'Legacy Pro, which is never on the web anyway' => ['LPRO,TEAM', ['LPRO', 'TEAM'], true];
        yield 'none' => ['none', [], true];
        yield 'one code misspelled: the other still counts' => ['TEEM,BUSINESS', ['BUSINESS'], false];
        yield 'none beside a plan contradicts itself' => ['NONE,TEAM', ['TEAM'], false];
        yield 'the free level is no plan' => ['NEW', [], false];
        yield 'an administrator is no plan' => ['ADMIN', [], false];
        yield 'JSON is not a list of codes' => ['["TEAM"]', [], false];
    }

    /**
     * @param list<string> $kept
     */
    #[DataProvider('values')]
    public function testTheValueNamesThePlansThatAreKeptForTheApp(string $value, array $kept, bool $readable): void
    {
        $plans = $this->appOnlyPlans($value);

        self::assertSame($kept, array_values(array_filter(AccountLevel::CODES, $plans->contains(...))));
        self::assertSame($readable, $plans->isReadable());
    }

    public function testTheVariableWinsOverTheStoredListAndNoneEmptiesIt(): void
    {
        $variable = BillingSetting::APP_ONLY_PLANS->envVar();
        $stored = [BillingSetting::APP_ONLY_PLANS->value => 'TEAM'];

        self::assertSame('CONFIG_BILLING_APP_ONLY_PLANS', $variable);
        self::assertTrue((new AppOnlyPlans($this->billingSettings([], $stored)))->contains('TEAM'));
        $other = new AppOnlyPlans($this->billingSettings([$variable => 'BUSINESS'], $stored));
        self::assertFalse($other->contains('TEAM'));
        self::assertTrue($other->contains('BUSINESS'));
        self::assertFalse((new AppOnlyPlans($this->billingSettings([$variable => 'NONE'], $stored)))->contains('TEAM'));
    }
}
