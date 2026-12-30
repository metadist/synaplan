<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Tests\Controller\PartnerPaidPlanRoutesTest;
use App\Tests\Controller\ReloadControllerTest;
use App\Tests\Integration\Billing\ApiKeySeatTest;
use App\Tests\Integration\Billing\AutoReloadSwitchTest;
use App\Tests\Integration\Billing\CreditLedgerTest;
use App\Tests\Integration\Billing\OneOpenReloadTest;
use App\Tests\Integration\Billing\ReloadByHandTest;
use App\Tests\Integration\Billing\ReloadChargeKeyTest;
use App\Tests\Integration\Billing\ReloadChoiceWriteTest;
use App\Tests\Integration\Billing\ReloadLatePaymentTest;
use App\Tests\Integration\Billing\ReloadRaceTest;
use App\Tests\Integration\Billing\ReloadRefusalsTest;
use App\Tests\Integration\Billing\ReloadRowGuardsTest;
use App\Tests\Integration\Billing\ReloadTaxTest;
use App\Tests\Integration\Billing\SeatModelEnforcementTest;
use App\Tests\Integration\Iam\PartnerPaidPlanTest;
use App\Tests\Integration\Stripe\GetPlansMissingPriceTest;
use App\Tests\Integration\Stripe\GetPlansPerChannelTest;
use App\Tests\Integration\Stripe\ReloadInvoiceWebhookTest;
use App\Tests\Integration\Stripe\StripeEntitlementPriceMapTest;
use App\Tests\Integration\Stripe\StripeReloadChargeGatewayTest;
use App\Tests\Migration\LegacyProRenameMigrationTest;
use App\Tests\Service\Seed\SubscriptionPlanSeederTest;
use App\Tests\Unit\Repository\LedgerWritesOnAClusterTest;
use App\Tests\Unit\Service\Billing\AppOnlyPlansTest;
use App\Tests\Unit\Service\Billing\BillingSettingsTest;
use App\Tests\Unit\Service\Billing\LegacyPriceSlotTest;
use App\Tests\Unit\Service\Billing\MarkupDefaultTest;
use App\Tests\Unit\Service\Billing\MarkupFromEnvTest;
use App\Tests\Unit\Service\Billing\PayFirst\PayFirstEnvOrderTest;
use App\Tests\Unit\Service\Billing\PlanAvailabilityTest;
use App\Tests\Unit\Service\Billing\PlanLimitEnforcementTest;
use App\Tests\Unit\Service\Billing\Reload\ReloadInvoiceTest;
use App\Tests\Unit\Service\Billing\Reload\ReloadLimitsTest;
use App\Tests\Unit\Service\Billing\Reload\ReloadOverviewTest;
use App\Tests\Unit\Service\Billing\Reload\ReloadSettingsTest;
use App\Tests\Unit\Service\Billing\SeatMatrixTest;
use App\Tests\Unit\Service\Billing\SeatModelPolicyTest;
use App\Tests\Unit\Service\Billing\SeatModelRulesTest;
use App\Tests\Unit\Service\Billing\UnlimitedBudgetTest;
use App\Tests\Unit\Service\Iap\IapProductMapTest;
use App\Tests\Unit\Service\PremiumFeatureGateTest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The money rules and the tests that hold each of them.
 *
 * A money rule is a promise about what a person is charged and what they
 * get for it. Each rule names the test classes that prove it. When one of
 * them is renamed or deleted this map fails, so a rule is never left
 * without a test by accident. A change that adds a way to charge, to
 * credit or to grant a level adds its tests to the rule here in the same
 * commit.
 *
 * The rules, in short:
 * - M1: a level comes from what was paid for. Every Stripe price id and
 *   every store product maps to exactly one level, and the price and the
 *   product of the Pro plan of before the seats map to Legacy Pro, also
 *   while that price still sits in the PRO slot.
 * - M2: an automatic charge needs a saved payment method and the person's
 *   own consent.
 * - M3: one reload in flight per account, credited once, one invoice id.
 * - M4: a failed reload adds no credit and is not retried.
 * - M5: a reload credits its amount excluding tax.
 * - M6: reload credit outlives the billing month, the included budget
 *   does not.
 * - M7: nobody is charged through a channel that is not their payer.
 * - M8: every automatic charge is visible to the person.
 * - M9: without Stripe billing there is no charge, no refusal and no
 *   limit on the models of a level, and a budget of 0 means no limit.
 * - M10: switching automatic reloads off holds from the next request on,
 *   and so does switching the model rule of the seats off.
 * - M11: every setting can be set from the environment, and the
 *   environment wins.
 *
 * M11 is also held by `tests/billing-env-table.test.mjs`, which is not a
 * PHP class and so is not listed.
 */
final class MoneyRuleMapTest extends TestCase
{
    /**
     * Rule to the test classes that prove it.
     *
     * @var array<string, list<class-string>>
     */
    private const RULES = [
        'M1' => [
            StripeEntitlementPriceMapTest::class,
            IapProductMapTest::class,
            LegacyProRenameMigrationTest::class,
            PlanAvailabilityTest::class,
            SeatMatrixTest::class,
            LegacyPriceSlotTest::class,
            AppOnlyPlansTest::class,
        ],
        'M2' => [ReloadControllerTest::class, ReloadSettingsTest::class, ReloadChoiceWriteTest::class],
        'M3' => [
            OneOpenReloadTest::class,
            LedgerWritesOnAClusterTest::class,
            ReloadInvoiceWebhookTest::class,
            ReloadByHandTest::class,
            ReloadRaceTest::class,
            ReloadRowGuardsTest::class,
            ReloadLatePaymentTest::class,
        ],
        'M4' => [ReloadByHandTest::class, ReloadInvoiceWebhookTest::class, StripeReloadChargeGatewayTest::class, ReloadChargeKeyTest::class],
        'M5' => [CreditLedgerTest::class, OneOpenReloadTest::class, ReloadTaxTest::class, ReloadInvoiceTest::class, ReloadInvoiceWebhookTest::class],
        'M6' => [CreditLedgerTest::class, UnlimitedBudgetTest::class],
        'M7' => [ReloadByHandTest::class, ReloadControllerTest::class, ReloadOverviewTest::class, ReloadRefusalsTest::class, GetPlansPerChannelTest::class, PartnerPaidPlanRoutesTest::class, PartnerPaidPlanTest::class],
        'M8' => [],
        'M9' => [
            UnlimitedBudgetTest::class,
            SubscriptionPlanSeederTest::class,
            PremiumFeatureGateTest::class,
            PlanLimitEnforcementTest::class,
            GetPlansMissingPriceTest::class,
            SeatModelPolicyTest::class,
            ApiKeySeatTest::class,
        ],
        'M10' => [AutoReloadSwitchTest::class, ReloadLimitsTest::class, SeatModelEnforcementTest::class, SeatModelPolicyTest::class],
        'M11' => [
            AppOnlyPlansTest::class,
            BillingSettingsTest::class,
            MarkupFromEnvTest::class,
            MarkupDefaultTest::class,
            PayFirstEnvOrderTest::class,
            BillingGroupReadersTest::class,
            ReloadLimitsTest::class,
            ReloadTaxTest::class,
            SeatModelRulesTest::class,
            SeatModelEnforcementTest::class,
        ],
    ];

    /**
     * The rules whose code does not exist yet, so nothing can prove them:
     * no reload is charged without a click so far, so there is no automatic
     * charge to announce. The change that adds that code moves its rule out
     * of this list and gives it tests. This list only shrinks.
     *
     * @var list<string>
     */
    private const NOT_BUILT_YET = ['M8'];

    public function testTheMapHoldsEveryRule(): void
    {
        $rules = [];
        for ($number = 1; $number <= 11; ++$number) {
            $rules[] = 'M'.$number;
        }

        self::assertSame($rules, array_keys(self::RULES));
    }

    public function testEveryRuleThatIsBuiltHasATest(): void
    {
        foreach (self::RULES as $rule => $tests) {
            if (in_array($rule, self::NOT_BUILT_YET, true)) {
                self::assertSame([], $tests, $rule.' has tests now: take it out of NOT_BUILT_YET.');
                continue;
            }

            self::assertNotSame([], $tests, $rule.' has no test.');
        }
    }

    public function testEveryNamedClassIsATestCaseThatHoldsATest(): void
    {
        foreach (self::RULES as $rule => $tests) {
            // A class that is renamed or deleted no longer loads here, so the map cannot name one that is gone.
            foreach ($tests as $class) {
                $reflection = new \ReflectionClass($class);
                self::assertTrue($reflection->isSubclassOf(TestCase::class), sprintf('%s names %s, which is not a test case.', $rule, $class));
                self::assertGreaterThan(0, self::testCount($class), sprintf('%s names %s, which holds no test.', $rule, $class));
            }
        }
    }

    public function testNoRuleNamesAClassTwice(): void
    {
        foreach (self::RULES as $rule => $tests) {
            self::assertSame(array_values(array_unique($tests)), $tests, $rule.' names a class twice.');
        }
    }

    /**
     * The number of tests a class holds: public methods named `test…` or
     * marked with the Test attribute.
     *
     * @param class-string $class
     */
    private static function testCount(string $class): int
    {
        $count = 0;
        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (str_starts_with($method->getName(), 'test') || [] !== $method->getAttributes(Test::class)) {
                ++$count;
            }
        }

        return $count;
    }
}
