<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\User;
use App\Repository\UserLevelGrantRepository;
use App\Service\Auth\SignupAnomalyAlert;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\StripeEntitlement;
use App\Service\Billing\StripePriceMap;
use App\Service\Iam\LevelGrantService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stripe\StripeObject;

final class StripeEntitlementTest extends TestCase
{
    use \App\Tests\Support\MemoryLevelGrants;
    private const PRICE_PRO = 'price_test_pro';
    private const PRICE_TEAM = 'price_test_team';
    private const PRICE_BUSINESS = 'price_test_business';

    private SignupAnomalyAlert&MockObject $alert;
    private StripeEntitlement $entitlement;

    protected function setUp(): void
    {
        $this->alert = $this->createMock(SignupAnomalyAlert::class);
        $this->entitlement = $this->entitlementWith(['PRO' => self::PRICE_PRO, 'TEAM' => self::PRICE_TEAM, 'BUSINESS' => self::PRICE_BUSINESS]);
    }

    public function testLevelForPriceMapsConfiguredPricesAndNothingElse(): void
    {
        $this->assertSame('PRO', $this->entitlement->levelForPrice(self::PRICE_PRO));
        $this->assertSame('TEAM', $this->entitlement->levelForPrice(self::PRICE_TEAM));
        $this->assertSame('BUSINESS', $this->entitlement->levelForPrice(self::PRICE_BUSINESS));
        $this->assertSame('NEW', $this->entitlement->levelForPrice('price_unknown'));
        $this->assertSame('NEW', $this->entitlement->levelForPrice(null));
        $this->assertSame('NEW', $this->entitlement->levelForPrice(''));
    }

    public function testAnEmptyConfiguredPriceNeverMatchesAnEmptyLookup(): void
    {
        $entitlement = $this->entitlementWith([]);

        $this->assertSame('NEW', $entitlement->levelForPrice(''));
    }

    /**
     * @return iterable<string, array{string, ?array<string, mixed>, bool}>
     */
    public static function settlementCases(): iterable
    {
        yield 'active + paid invoice (card)' => ['active', ['status' => 'paid', 'paid' => true], true];
        yield 'active + open invoice with processing payment (SEPA mandate)' => ['active', ['status' => 'open', 'paid' => false], false];
        yield 'active + draft invoice' => ['active', ['status' => 'draft'], false];
        yield 'active without any invoice' => ['active', null, false];
        yield 'trialing is the operator\'s decision' => ['trialing', null, true];
        yield 'past_due + paid invoice' => ['past_due', ['status' => 'paid', 'paid' => true], false];
        yield 'incomplete' => ['incomplete', ['status' => 'open'], false];
        yield 'canceled' => ['canceled', ['status' => 'paid'], false];
    }

    /**
     * @param ?array<string, mixed> $invoice
     */
    #[DataProvider('settlementCases')]
    public function testIsSettledNeedsAnActiveSubscriptionAndAPaidInvoice(string $status, ?array $invoice, bool $expected): void
    {
        $subscription = $this->subscription(['status' => $status]);

        $this->assertSame($expected, $this->entitlement->isSettled($subscription, null === $invoice ? null : $this->object($invoice)));
    }

    public function testApplyGrantsTheTierOnlyWhenSettled(): void
    {
        $user = $this->user('NEW');
        $subscription = $this->subscription(['id' => 'sub_1', 'status' => 'active']);

        $this->alert->expects($this->never())->method('paidTierGranted');
        $this->assertFalse($this->entitlement->apply($user, $subscription, $this->object(['status' => 'open', 'paid' => false])));
        $this->assertSame('NEW', $user->getUserLevel(), 'An unsettled payment must not unlock the tier');

        $recorded = $user->getPaymentDetails()['subscription'];
        $this->assertSame('sub_1', $recorded['stripe_subscription_id']);
        $this->assertSame('active', $recorded['status']);
        $this->assertSame('BUSINESS', $recorded['plan'], 'The plan is recorded so the account can show what is pending');
        $this->assertFalse($recorded['settled']);
        $this->assertSame('stripe', $recorded['source']);
    }

    public function testApplyGrantsTheTierAndAlertsOnceThePaymentSettled(): void
    {
        $user = $this->user('NEW');
        $subscription = $this->subscription(['id' => 'sub_1', 'status' => 'active']);

        $this->alert->expects($this->once())->method('paidTierGranted')->with($user, 'BUSINESS');
        $this->assertTrue($this->entitlement->apply($user, $subscription, $this->object(['status' => 'paid', 'paid' => true])));
        $this->assertSame('BUSINESS', $user->getUserLevel());
        $this->assertTrue($user->getPaymentDetails()['subscription']['settled']);
    }

    /**
     * Admission sign-up (AS1): an account that chose a plan waits as
     * pending_payment; the settled invoice is what makes it usable. An
     * unsettled one leaves it waiting.
     */
    public function testApplyActivatesAPendingPaymentAccountOnlyWhenSettled(): void
    {
        $user = $this->user('NEW');
        $user->setAccountStatus(User::ACCOUNT_STATUS_PENDING_PAYMENT);
        $subscription = $this->subscription(['id' => 'sub_p', 'status' => 'active']);

        $this->assertFalse($this->entitlement->apply($user, $subscription, $this->object(['status' => 'open', 'paid' => false])));
        $this->assertTrue($user->isPendingPayment(), 'an open invoice does not unlock the account');
        $this->assertFalse($user->isActive());

        $this->assertTrue($this->entitlement->apply($user, $subscription, $this->object(['status' => 'paid', 'paid' => true])));
        $this->assertTrue($user->isActive());
        $this->assertFalse($user->isPendingPayment());
        $this->assertSame('BUSINESS', $user->getUserLevel());
    }

    public function testApplyNeverLowersATierAndNeverTouchesAnAdmin(): void
    {
        $pro = $this->user('PRO');
        $this->entitlement->apply($pro, $this->subscription(['id' => 'sub_x', 'status' => 'past_due']), $this->object(['status' => 'open']));
        $this->assertSame('PRO', $pro->getUserLevel(), 'Downgrades belong to the deleted/canceled handlers, not to apply()');

        $admin = $this->user('ADMIN');
        $this->alert->expects($this->never())->method('paidTierGranted');
        $this->assertTrue($this->entitlement->apply($admin, $this->subscription(['id' => 'sub_a', 'status' => 'active']), $this->object(['status' => 'paid'])));
        $this->assertSame('ADMIN', $admin->getUserLevel());
    }

    public function testCanceledSubscriptionUpdateFollowedByRevokeDropsLegacySubscriberToNew(): void
    {
        $user = $this->user('BUSINESS');
        $user->setPaymentDetails(['subscription' => [
            'source' => 'stripe',
            'status' => 'active',
            'plan' => 'BUSINESS',
            'stripe_subscription_id' => 'sub_cancel_seq',
        ]]);

        $this->assertFalse($this->entitlement->apply(
            $user,
            $this->subscription(['id' => 'sub_cancel_seq', 'status' => 'canceled']),
            $this->object(['status' => 'paid', 'paid' => true]),
        ));
        $this->entitlement->revokeStripe($user);

        $this->assertSame('NEW', $user->getUserLevel());
    }

    public function testApplyKeepsBookkeepingOfTheSameSubscriptionAndReplacesAnotherOne(): void
    {
        $user = $this->user('PRO');
        $user->setPaymentDetails(['subscription' => [
            'stripe_subscription_id' => 'sub_same',
            'payment_failed' => true,
        ]]);

        $this->entitlement->apply($user, $this->subscription(['id' => 'sub_same', 'status' => 'active']), $this->object(['status' => 'paid']));
        $this->assertTrue($user->getPaymentDetails()['subscription']['payment_failed'], 'Same subscription: unrelated keys survive');

        $this->entitlement->apply($user, $this->subscription(['id' => 'sub_other', 'status' => 'active']), $this->object(['status' => 'paid']));
        $this->assertArrayNotHasKey('payment_failed', $user->getPaymentDetails()['subscription'], 'Another subscription: the block starts fresh');
    }

    /**
     * A cancellation in the customer portal schedules the end as
     * `cancel_at`. A subscription in classic billing mode gets
     * `cancel_at_period_end` as well; one in flexible billing mode, which
     * Stripe creates by default since API version 2025-09-30, does not.
     *
     * @return iterable<string, array{array<string, mixed>, ?int}>
     */
    public static function scheduledEnds(): iterable
    {
        yield 'cancelled in the portal, flexible billing mode' => [['cancel_at' => 1_800_528_646, 'cancel_at_period_end' => false], 1_800_528_646];
        yield 'cancelled in the portal, classic billing mode' => [['cancel_at' => 1_800_528_646, 'cancel_at_period_end' => true], 1_800_528_646];
        yield 'the cancellation was taken back' => [['cancel_at' => null, 'cancel_at_period_end' => false], null];
        yield 'a subscription without the fields' => [[], null];
    }

    /**
     * @param array<string, mixed> $fromStripe
     */
    #[DataProvider('scheduledEnds')]
    public function testApplyRecordsWhenStripeWillEndTheSubscription(array $fromStripe, ?int $expected): void
    {
        $user = $this->user('PRO');
        $user->setPaymentDetails(['subscription' => ['stripe_subscription_id' => 'sub_same', 'cancel_at' => 111]]);

        $this->entitlement->apply($user, $this->subscription(['id' => 'sub_same', ...$fromStripe]), $this->object(['status' => 'paid']));

        $record = $user->getPaymentDetails()['subscription'];
        $this->assertSame($expected, $record['cancel_at'] ?? null);
        $this->assertSame(null !== $expected, array_key_exists('cancel_at', $record), 'the key is there only while an end is scheduled');
        $this->assertSame($fromStripe['cancel_at_period_end'] ?? false, $record['cancel_at_period_end']);
    }

    public function testTwoRenewalsMoveThePeriodStartAndKeepWhenTheSubscriptionFirstBegan(): void
    {
        $user = $this->user('PRO');
        $first = 1_791_187_200;
        $renewed = [$first, $first + 2_678_400, $first + 5_270_400];

        foreach ($renewed as $periodStart) {
            $this->entitlement->apply($user, $this->renewal('sub_renewed', $periodStart), $this->object(['status' => 'paid']));
        }

        $record = $user->getPaymentDetails()['subscription'];
        $this->assertSame($renewed[2], $record['subscription_start'], 'the start of the running period');
        $this->assertSame($first, $record[StripeEntitlement::FIRST_START_KEY], 'a renewal does not move when the subscription began');

        // Stripe's own start date wins; another subscription starts over.
        $this->entitlement->apply($user, $this->renewal('sub_renewed', $renewed[2], startDate: $first - 86_400), $this->object(['status' => 'paid']));
        $this->assertSame($first - 86_400, $user->getPaymentDetails()['subscription'][StripeEntitlement::FIRST_START_KEY]);
        $this->entitlement->apply($user, $this->renewal('sub_other', $renewed[2]), $this->object(['status' => 'paid']));
        $this->assertSame($renewed[2], $user->getPaymentDetails()['subscription'][StripeEntitlement::FIRST_START_KEY]);
    }

    public function testARecordWrittenBeforeTheFirstStartWasKeptKeepsItsEarlierPeriodStart(): void
    {
        $user = $this->user('PRO');
        $user->setPaymentDetails(['subscription' => ['stripe_subscription_id' => 'sub_legacy', 'subscription_start' => 1_791_187_200]]);

        $this->entitlement->apply($user, $this->renewal('sub_legacy', 1_793_865_600), $this->object(['status' => 'paid']));

        $this->assertSame(1_791_187_200, $user->getPaymentDetails()['subscription'][StripeEntitlement::FIRST_START_KEY]);
    }

    public function testHighestSettledPrefersTheHighestPaidTierAndSkipsUnsettledOnes(): void
    {
        $business = $this->subscription(['id' => 'sub_b', 'status' => 'active', 'price' => self::PRICE_BUSINESS, 'latest_invoice' => $this->object(['status' => 'open'])]);
        $team = $this->subscription(['id' => 'sub_t', 'status' => 'active', 'price' => self::PRICE_TEAM, 'latest_invoice' => $this->object(['status' => 'paid'])]);
        $pro = $this->subscription(['id' => 'sub_p', 'status' => 'active', 'price' => self::PRICE_PRO, 'latest_invoice' => $this->object(['status' => 'paid'])]);

        $best = $this->entitlement->highestSettled([$pro, $business, $team]);

        $this->assertNotNull($best);
        $this->assertSame('sub_t', $best[0]->id, 'Business is unsettled, Team is the highest settled tier');
        $this->assertSame('paid', $best[1]['status'] ?? null);
        $this->assertNull($this->entitlement->highestSettled([$business]));
    }

    /**
     * A price that maps to no level gives none and takes none. The renewal
     * of a subscriber whose price id left its slot keeps the Stripe grant:
     * level, plan of the record and "settled" stay as for any paid
     * subscription, and one warning says so.
     */
    public function testAPriceInNoSlotKeepsTheLevelOfTheStripeGrant(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $entitlement = $this->entitlementWith(['TEAM' => self::PRICE_TEAM], logger: $logger);
        $user = $this->user('NEW');
        $paid = $this->object(['status' => 'paid', 'paid' => true]);
        $this->assertTrue($entitlement->apply($user, $this->subscription(['id' => 'sub_kept', 'price' => self::PRICE_TEAM]), $paid));
        $this->assertSame('TEAM', $user->getUserLevel());
        $onOldPrice = $this->subscription(['id' => 'sub_kept', 'price' => 'price_test_in_no_slot', 'latest_invoice' => $paid]);

        $logger->expects($this->once())->method('warning')->with($this->stringContains('maps to no level'));
        $this->assertTrue($entitlement->apply($user, $onOldPrice, $paid));

        $this->assertSame('TEAM', $user->getUserLevel());
        $this->assertSame('TEAM', $user->getPaymentDetails()['subscription']['plan']);
        $this->assertTrue($user->getPaymentDetails()['subscription']['settled']);
        $this->assertSame('TEAM', $entitlement->levelFor($user, 'price_test_in_no_slot'));
        $this->assertSame('sub_kept', $entitlement->highestSettled([$onOldPrice], $user)[0]->id ?? null, 'The sync reads it as a paid subscription');
        $this->assertNull($entitlement->highestSettled([$onOldPrice]), 'Without the account a price in no slot never wins');

        $inItsSlot = $this->subscription(['id' => 'sub_in_slot', 'price' => self::PRICE_TEAM, 'latest_invoice' => $paid]);
        $this->assertSame(
            'sub_in_slot',
            $entitlement->highestSettled([$onOldPrice, $inItsSlot], $user)[0]->id ?? null,
            'At the same level the subscription whose price has a slot is the one recorded',
        );
    }

    public function testAPriceInTwoSlotsKeepsTheLevelOfTheStripeGrant(): void
    {
        $grants = $this->levelGrants();
        $paid = $this->object(['status' => 'paid', 'paid' => true]);
        $user = $this->user('NEW');
        $rightSlots = $this->entitlementWith(['PRO' => self::PRICE_PRO], $grants);
        $this->assertTrue($rightSlots->apply($user, $this->subscription(['id' => 'sub_twice', 'price' => self::PRICE_PRO]), $paid));
        $this->assertSame('PRO', $user->getUserLevel());

        $sameIdTwice = $this->entitlementWith(['PRO' => self::PRICE_PRO, 'TEAM' => self::PRICE_PRO], $grants);
        $this->assertSame('NEW', $sameIdTwice->levelForPrice(self::PRICE_PRO), 'The slots name no level for it');
        $this->assertTrue($sameIdTwice->apply($user, $this->subscription(['id' => 'sub_twice', 'price' => self::PRICE_PRO]), $paid));

        $this->assertSame('PRO', $user->getUserLevel());
        $this->assertSame('PRO', $user->getPaymentDetails()['subscription']['plan']);
        $this->assertTrue($user->getPaymentDetails()['subscription']['settled']);
    }

    /**
     * Only a Stripe grant is kept. An account that has no level gets none,
     * and a level an administrator gave is no reason to record a paid plan.
     */
    public function testAPriceInNoSlotGivesNothingToAnAccountWithoutAStripeGrant(): void
    {
        $paid = $this->object(['status' => 'paid', 'paid' => true]);
        $onUnknownPrice = $this->subscription(['id' => 'sub_unknown', 'price' => 'price_test_in_no_slot', 'latest_invoice' => $paid]);

        $new = $this->user('NEW');
        $this->alert->expects($this->never())->method('paidTierGranted');
        $this->assertFalse($this->entitlement->apply($new, $onUnknownPrice, $paid));
        $this->assertSame('NEW', $new->getUserLevel());
        $this->assertSame('NEW', $new->getPaymentDetails()['subscription']['plan']);
        $this->assertNull($this->entitlement->highestSettled([$onUnknownPrice], $new));

        $byAdministrator = $this->user('TEAM');
        $this->assertFalse($this->entitlement->apply($byAdministrator, $onUnknownPrice, $paid));
        $this->assertSame('TEAM', $byAdministrator->getUserLevel(), 'The administrator\'s grant stays');
        $this->assertSame('NEW', $byAdministrator->getPaymentDetails()['subscription']['plan']);
    }

    /**
     * An install that updated and left its variables as they were: the
     * price of the Pro plan of before is still in the PRO slot, and the
     * LPRO slot is empty. The renewal of a subscriber of the old plan
     * arrives on that price. Read by the slots alone it would make the
     * account PRO. The account's Stripe grant says Legacy Pro, so it stays
     * Legacy Pro, and one critical line names the variable to set.
     */
    public function testTheOldPriceLeftInTheProSlotKeepsLegacyProForItsSubscriber(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $entitlement = $this->entitlementWith(['PRO' => self::PRICE_PRO], logger: $logger);
        $subscriber = $this->legacyProSubscriber('sub_old_pro');
        $paid = $this->object(['status' => 'paid', 'paid' => true]);
        $renewal = $this->subscription(['id' => 'sub_old_pro', 'price' => self::PRICE_PRO, 'latest_invoice' => $paid]);

        $logger->expects($this->once())->method('critical')->with(
            $this->stringContains('Legacy Pro'),
            $this->callback(static fn (array $context): bool => 'STRIPE_PRICE_LPRO' === $context['variable']
                && !str_contains(json_encode($context, JSON_THROW_ON_ERROR), self::PRICE_PRO)),
        );
        $this->assertTrue($entitlement->apply($subscriber, $renewal, $paid));

        $this->assertSame('LPRO', $subscriber->getUserLevel());
        $this->assertSame('LPRO', $subscriber->getPaymentDetails()['subscription']['plan']);
        $this->assertTrue($subscriber->getPaymentDetails()['subscription']['settled']);
        $this->assertSame('sub_old_pro', $entitlement->highestSettled([$renewal], $subscriber)[0]->id ?? null);
    }

    /**
     * Only the Stripe grant of Legacy Pro is kept. An account without it
     * is mapped by the slots as before: a new account gets PRO, and Legacy
     * Pro an administrator gave does not change what a payment buys.
     */
    public function testTheOldPriceLeftInTheProSlotGivesProToAnAccountWithoutAStripeGrantOfLegacyPro(): void
    {
        $entitlement = $this->entitlementWith(['PRO' => self::PRICE_PRO]);
        $paid = $this->object(['status' => 'paid', 'paid' => true]);
        $onProSlot = $this->subscription(['id' => 'sub_pro', 'price' => self::PRICE_PRO]);

        $new = $this->user('NEW');
        $this->assertTrue($entitlement->apply($new, $onProSlot, $paid));
        $this->assertSame('PRO', $new->getUserLevel());

        $byAdministrator = $this->user('LPRO');
        $this->assertSame('PRO', $entitlement->levelFor($byAdministrator, self::PRICE_PRO));
        $this->assertTrue($entitlement->apply($byAdministrator, $onProSlot, $paid));
        $this->assertSame('PRO', $byAdministrator->getPaymentDetails()['subscription']['plan']);
        $this->assertSame('LPRO', $byAdministrator->getUserLevel(), 'The administrator\'s higher grant stays');
    }

    /** With the old price in its own slot the slots decide alone: a Legacy Pro subscriber who moves to PRO is PRO. */
    public function testWithTheLegacySlotFilledAPaymentOnTheProPriceGivesPro(): void
    {
        $entitlement = $this->entitlementWith(['PRO' => self::PRICE_PRO, 'LPRO' => 'price_test_legacy']);
        $subscriber = $this->legacyProSubscriber('sub_moves');
        $paid = $this->object(['status' => 'paid', 'paid' => true]);

        $this->assertTrue($entitlement->apply($subscriber, $this->subscription(['id' => 'sub_moves', 'price' => self::PRICE_PRO]), $paid));

        $this->assertSame('PRO', $subscriber->getUserLevel());
        $this->assertSame('PRO', $subscriber->getPaymentDetails()['subscription']['plan']);
    }

    public function testProofInvoiceUsesTheLatestInvoiceNotAnOlderPaidOne(): void
    {
        $latest = $this->object(['id' => 'in_new', 'status' => 'open', 'paid' => false]);
        $subscription = $this->subscription(['latest_invoice' => $latest]);
        $olderPaid = $this->object(['id' => 'in_old', 'status' => 'paid', 'paid' => true]);

        $proof = $this->entitlement->proofInvoice($subscription, $olderPaid);

        $this->assertSame('in_new', $proof->id ?? null);
        $this->assertSame('open', $proof['status'] ?? null);
        $this->assertFalse($this->entitlement->isSettled($subscription, $proof));
    }

    public function testProofInvoiceKeepsTheEventInvoiceWhenItIsTheLatest(): void
    {
        $subscription = $this->subscription(['latest_invoice' => 'in_same']);
        $event = $this->object(['id' => 'in_same', 'status' => 'paid', 'paid' => true]);

        $this->assertSame($event, $this->entitlement->proofInvoice($subscription, $event));
        $this->assertTrue($this->entitlement->isSettled($subscription, $event));
    }

    public function testLatestInvoiceReturnsTheExpandedObjectWithoutAnApiCall(): void
    {
        $expanded = $this->object(['id' => 'in_1', 'status' => 'paid']);
        $subscription = $this->subscription(['latest_invoice' => $expanded]);

        $this->assertSame($expanded, $this->entitlement->latestInvoice($subscription));
        $this->assertNull($this->entitlement->latestInvoice($this->subscription(['latest_invoice' => null])));
    }

    public function testSubscriptionOfInvoiceReadsBothApiShapes(): void
    {
        $sub = $this->subscription(['id' => 'sub_1']);

        $classic = $this->object(['subscription' => $sub]);
        $this->assertSame($sub, $this->entitlement->subscriptionOfInvoice($classic));

        $parent = $this->object(['subscription' => null, 'parent' => $this->object(['subscription_details' => $this->object(['subscription' => $sub])])]);
        $this->assertSame($sub, $this->entitlement->subscriptionOfInvoice($parent));

        $this->assertNull($this->entitlement->subscriptionOfInvoice($this->object(['subscription' => null])));
    }

    /**
     * The entitlement on an install whose price slots hold these ids.
     *
     * @param array<string, string> $slots level to Stripe price id
     */
    private function entitlementWith(array $slots, ?LevelGrantService $grants = null, ?LoggerInterface $logger = null): StripeEntitlement
    {
        $prices = new StripePriceMap($slots);

        return new StripeEntitlement(
            $this->alert,
            $logger ?? new NullLogger(),
            $prices,
            $grants ?? $this->levelGrants(),
            new LegacyPriceSlot($prices, $this->createStub(UserLevelGrantRepository::class)),
        );
    }

    /** An account whose Stripe subscription pays for the Pro plan of before the seats. */
    private function legacyProSubscriber(string $subscriptionId): User
    {
        $user = $this->user('LPRO');
        $user->setPaymentDetails(['subscription' => [
            'source' => 'stripe',
            'status' => 'active',
            'plan' => 'LPRO',
            'settled' => true,
            'stripe_subscription_id' => $subscriptionId,
        ]]);

        return $user;
    }

    private function user(string $level): User
    {
        $user = new User();
        $user->setMail('entitlement@test.synaplan.com');
        $user->setUserLevel($level);
        $user->setCreated(date('Y-m-d H:i:s'));
        $user->setPaymentDetails([]);

        return $user;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function subscription(array $overrides = []): StripeObject
    {
        $price = $overrides['price'] ?? self::PRICE_BUSINESS;
        unset($overrides['price']);

        return $this->object(array_merge([
            'id' => 'sub_default',
            'status' => 'active',
            'items' => $this->object(['data' => [
                $this->object(['price' => $this->object(['id' => $price]), 'current_period_start' => 1, 'current_period_end' => 2]),
            ]]),
        ], $overrides));
    }

    /** An active subscription in its period from $periodStart, as Stripe sends it at a renewal. */
    private function renewal(string $id, int $periodStart, ?int $startDate = null): StripeObject
    {
        return $this->object(array_filter([
            'id' => $id,
            'status' => 'active',
            'start_date' => $startDate,
            'items' => $this->object(['data' => [
                $this->object(['price' => $this->object(['id' => self::PRICE_BUSINESS]), 'current_period_start' => $periodStart, 'current_period_end' => $periodStart + 2_678_400]),
            ]]),
        ], static fn (mixed $value): bool => null !== $value));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function object(array $values): StripeObject
    {
        return StripeObject::constructFrom($values);
    }
}
