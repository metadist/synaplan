<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\Reload;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\Reload\ReloadPayer;
use App\Service\Billing\Reload\ReloadSettings;
use App\Service\Billing\Reload\ReloadSettingsChange;
use App\Service\Billing\Reload\ReloadSettingsRejected;
use App\Tests\Support\BillingSettingsDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * What a person may choose for their reload: an amount inside the operator's
 * limits, and the automatic reload only with a running Stripe subscription
 * and a consent given under it (money rule M2). An account an app store or a
 * partner bills has no reload at all (money rule M7), and can still take a
 * consent back.
 */
final class ReloadSettingsTest extends TestCase
{
    use BillingSettingsDoubles;

    /** 2026-12-11 12:00:00 UTC. */
    private const NOW = 1_796_990_400;

    private const STRIPE = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'active'];

    /** A date before every run of this test: 2025-06-15. The payer reads the time of the machine. */
    private const PAST = 1_750_000_000;

    /** A stored choice with a consent given one minute ago under the subscription in {@see self::STRIPE}. */
    private const CONSENTED = ['amount_eur' => 30, 'auto' => true, 'consent_at' => self::NOW - 60, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_pro'];

    /** How often the account was saved. */
    private int $saves = 0;

    /** @return iterable<string, array{mixed, string}> */
    public static function refusedAmounts(): iterable
    {
        yield '9 is under the minimum' => [9, ReloadSettingsRejected::AMOUNT_TOO_LOW];
        yield '0 is under the minimum' => [0, ReloadSettingsRejected::AMOUNT_TOO_LOW];
        yield '-10 is under the minimum' => [-10, ReloadSettingsRejected::AMOUNT_TOO_LOW];
        yield '10.50 is not whole' => [10.50, ReloadSettingsRejected::AMOUNT_INVALID];
        yield '101 is over the maximum' => [101, ReloadSettingsRejected::AMOUNT_INVALID];
        yield 'text is no amount' => ['30', ReloadSettingsRejected::AMOUNT_INVALID];
        yield 'true is no amount' => [true, ReloadSettingsRejected::AMOUNT_INVALID];
        yield 'a list is no amount' => [[30], ReloadSettingsRejected::AMOUNT_INVALID];
    }

    #[DataProvider('refusedAmounts')]
    public function testAnAmountOutsideTheLimitsIsRefusedWith422(mixed $amount, string $code): void
    {
        $user = $this->account(['subscription' => self::STRIPE]);

        try {
            $this->change()->apply($user, $amount, null);
            self::fail('The amount was accepted.');
        } catch (ReloadSettingsRejected $refusal) {
            self::assertSame($code, $refusal->errorCode);
            self::assertSame(422, $refusal->httpStatus);
        }
        self::assertSame(0, $this->saves);
        self::assertArrayNotHasKey('reload', $user->getPaymentDetails());
    }

    public function testTheSmallestAndTheLargestAmountAreAccepted(): void
    {
        $user = $this->account(['subscription' => self::STRIPE]);

        self::assertSame(10, $this->change()->apply($user, 10, null)->amountEur);
        self::assertSame(100, $this->change()->apply($user, 100, null)->amountEur);
        self::assertSame(30, $this->change()->apply($user, 30.0, null)->amountEur, 'a whole number written with a decimal point is whole');
        self::assertSame(30, $user->getPaymentDetails()['reload']['amount_eur']);
        self::assertSame(3, $this->saves);
    }

    public function testTheMinimumFromTheVariableDecides(): void
    {
        $user = $this->account(['subscription' => self::STRIPE]);
        $env = ['CONFIG_BILLING_RELOAD_MIN_EUR' => '5'];

        self::assertSame(5, $this->change($env)->apply($user, 5, null)->amountEur);
        $this->expectRefusal(ReloadSettingsRejected::AMOUNT_TOO_LOW, 422, fn () => $this->change($env)->apply($user, 4, null));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function payersThatAreNotStripe(): iterable
    {
        yield 'the Apple app store' => [['source' => 'apple', 'status' => 'active']];
        yield 'the Google app store' => [['source' => 'google', 'status' => 'active']];
        yield 'a partner' => [['source' => 'partner', 'status' => 'active']];
        yield 'a source this code does not know' => [['source' => 'reseller', 'stripe_subscription_id' => 'sub_test_other']];
        yield 'a source this code does not know, over a running Stripe record' => [['source' => 'reseller', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'active']];
    }

    /** @param array<string, mixed> $subscription */
    #[DataProvider('payersThatAreNotStripe')]
    public function testAnAccountAnotherPayerBillsIsRefusedWith409(array $subscription): void
    {
        $user = $this->account(['subscription' => $subscription]);

        self::assertSame(ReloadPayer::Other, ReloadPayer::of($user));
        $this->expectRefusal(ReloadSettingsRejected::PAYER_NOT_STRIPE, 409, fn () => $this->change()->apply($user, 30, null));
        $this->expectRefusal(ReloadSettingsRejected::PAYER_NOT_STRIPE, 409, fn () => $this->change()->apply($user, null, true));
        $this->expectRefusal(ReloadSettingsRejected::PAYER_NOT_STRIPE, 409, fn () => $this->change()->apply($user, 30, false));
        self::assertSame(0, $this->saves);
    }

    /** @param array<string, mixed> $subscription */
    #[DataProvider('payersThatAreNotStripe')]
    public function testAnAccountAnotherPayerBillsCanStillTakeItsConsentBack(array $subscription): void
    {
        $user = $this->account(['subscription' => $subscription, 'reload' => self::CONSENTED]);

        $choice = $this->change()->apply($user, null, false);

        self::assertFalse($choice->auto);
        self::assertSame(['amount_eur' => 30, 'auto' => false], $user->getPaymentDetails()['reload'], 'the consent is gone from the record');
        self::assertSame(1, $this->saves);
    }

    public function testAConsentDoesNotCountUnderASourceThisCodeDoesNotKnow(): void
    {
        // The record still holds the id and the state of the Stripe subscription it replaced.
        $user = $this->account(['subscription' => ['source' => 'reseller', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'active'], 'reload' => self::CONSENTED]);

        self::assertSame(ReloadPayer::Other, ReloadPayer::of($user));
        self::assertNull(ReloadPayer::stripeSubscriptionId($user), 'not charged through Stripe by hand');
        self::assertNull(ReloadPayer::automaticSubscriptionId($user), 'nor without a click');
        self::assertFalse($this->settings()->of($user)->auto);
        self::assertNull($this->settings()->of($user)->consentAt);
    }

    public function testAnAccountWithNoPayerCanSwitchAutoOffToo(): void
    {
        $user = $this->account(['reload' => self::CONSENTED]);

        self::assertFalse($this->change()->apply($user, null, false)->auto);
        self::assertSame(['amount_eur' => 30, 'auto' => false], $user->getPaymentDetails()['reload']);
    }

    public function testAnAccountWithNoPayerMayStoreAnAmountAndMayNotSwitchAutoOn(): void
    {
        $user = $this->account([]);
        self::assertSame(ReloadPayer::None, ReloadPayer::of($user));

        $choice = $this->change()->apply($user, 20, null);
        self::assertSame(20, $choice->amountEur);
        self::assertFalse($choice->auto);

        $this->expectRefusal(ReloadSettingsRejected::NEEDS_SAVED_CARD, 409, fn () => $this->change()->apply($user, null, true));
        self::assertSame(1, $this->saves);
    }

    public function testARefusedPartStoresNothingOfTheRequest(): void
    {
        $user = $this->account([]);

        $this->expectRefusal(ReloadSettingsRejected::NEEDS_SAVED_CARD, 409, fn () => $this->change()->apply($user, 40, true));

        self::assertSame(0, $this->saves);
        self::assertArrayNotHasKey('reload', $user->getPaymentDetails(), 'the amount of the same request is not stored either');
    }

    public function testConsentIsRequiredBeforeAutoIsTrue(): void
    {
        $withoutConsent = $this->account(['subscription' => self::STRIPE, 'reload' => ['amount_eur' => 30, 'auto' => true]]);
        $halfAConsent = $this->account(['subscription' => self::STRIPE, 'reload' => ['amount_eur' => 30, 'auto' => true, 'consent_at' => self::NOW, 'consent_subscription_id' => 'sub_test_pro']]);

        self::assertFalse($this->settings()->of($withoutConsent)->auto, 'a stored switch without a consent is off');
        self::assertNull($this->settings()->of($withoutConsent)->consentAt);
        self::assertFalse($this->settings()->of($halfAConsent)->auto, 'a consent has a time and a place');
    }

    public function testSwitchingAutoOnFromThePlanPageRecordsTheConsent(): void
    {
        $user = $this->account(['subscription' => self::STRIPE]);

        $choice = $this->change()->apply($user, null, true);

        self::assertTrue($choice->auto);
        self::assertSame(self::NOW, $choice->consentAt);
        self::assertSame('plan_page', $choice->consentSource);
        self::assertSame(
            ['amount_eur' => 50, 'consent_at' => self::NOW, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_pro', 'auto' => true],
            $user->getPaymentDetails()['reload'],
            'the consent names its subscription, and the amount the person was shown is stored as theirs',
        );
        self::assertSame(self::STRIPE, $user->getPaymentDetails()['subscription'], 'the rest of the payment details is left alone');
    }

    public function testALevelWithoutADefaultReloadAgreesToAnAmountItNamesItself(): void
    {
        $user = $this->account(['subscription' => self::STRIPE], 'TEAM');

        // No amount was shown to this person, so there is none they could agree to.
        $this->expectRefusal(ReloadSettingsRejected::AMOUNT_NOT_SET, 409, fn () => $this->change()->apply($user, null, true));
        self::assertArrayNotHasKey('reload', $user->getPaymentDetails(), 'nothing was stored');

        $choice = $this->change()->apply($user, 40, true);

        self::assertSame(40, $choice->amountEur);
        self::assertTrue($choice->auto);
    }

    public function testTheAmountAgreedToDoesNotFollowALaterDefault(): void
    {
        $user = $this->account(['subscription' => self::STRIPE]);
        $this->change()->apply($user, null, true);

        $later = $this->settings(['CONFIG_BILLING_RELOAD_DEFAULT_EUR' => '{"PRO":200}'])->of($user);

        self::assertSame(50, $later->amountEur, 'the operator raised the default; this person agreed to 50');
        self::assertTrue($later->auto);
    }

    public function testSwitchingAutoOffWithdrawsTheConsent(): void
    {
        $user = $this->account(['subscription' => self::STRIPE]);
        $this->change()->apply($user, 50, true);

        $choice = $this->change()->apply($user, null, false);

        self::assertFalse($choice->auto);
        self::assertNull($choice->consentAt);
        self::assertNull($choice->consentSource);
        self::assertSame(['amount_eur' => 50, 'auto' => false], $user->getPaymentDetails()['reload']);
    }

    public function testAnEarlierConsentForThisSubscriptionStandsWhenAutoIsSwitchedOnAgain(): void
    {
        $atCheckout = ['amount_eur' => 10, 'auto' => false, 'consent_at' => self::NOW - 86_400, 'consent_source' => 'checkout', 'consent_subscription_id' => 'sub_test_pro'];
        $user = $this->account(['subscription' => self::STRIPE, 'reload' => $atCheckout]);

        $choice = $this->change()->apply($user, 30, true);

        self::assertSame(self::NOW - 86_400, $choice->consentAt);
        self::assertSame('checkout', $choice->consentSource);
        self::assertSame(30, $choice->amountEur);
    }

    public function testAConsentCountsOnlyForTheSubscriptionItWasGivenUnder(): void
    {
        $forAnother = [...self::CONSENTED, 'consent_subscription_id' => 'sub_test_earlier'];
        $withoutOne = array_diff_key(self::CONSENTED, ['consent_subscription_id' => true]);

        self::assertTrue($this->settings()->of($this->account(['subscription' => self::STRIPE, 'reload' => self::CONSENTED]))->auto);
        self::assertFalse($this->settings()->of($this->account(['subscription' => self::STRIPE, 'reload' => $forAnother]))->auto);
        self::assertNull($this->settings()->of($this->account(['subscription' => self::STRIPE, 'reload' => $forAnother]))->consentAt);
        self::assertFalse($this->settings()->of($this->account(['subscription' => self::STRIPE, 'reload' => $withoutOne]))->auto, 'a consent that names no subscription counts for none');
    }

    public function testAConsentDoesNotOutliveTheStripePayer(): void
    {
        // A Stripe subscriber agrees to automatic reloads.
        $user = $this->account(['subscription' => self::STRIPE]);
        self::assertTrue($this->change()->apply($user, 30, true)->auto);
        $consented = $user->getPaymentDetails()['reload'];

        // The account moves to an app store, then to no subscription at all.
        self::assertFalse($this->settings()->of($this->account(['subscription' => ['source' => 'apple', 'status' => 'active'], 'reload' => $consented]))->auto);
        self::assertFalse($this->settings()->of($this->account(['reload' => $consented]))->auto);

        // Later it has a new Stripe subscription. Nobody clicked, so nothing is agreed.
        $next = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_next', 'status' => 'active'];
        $back = $this->settings()->of($this->account(['subscription' => $next, 'reload' => $consented]));
        self::assertFalse($back->auto);
        self::assertNull($back->consentAt);
        self::assertNull($back->consentSource);

        // Switching it on under the new subscription is a new consent, with its own time.
        $again = $this->account(['subscription' => $next, 'reload' => $consented]);
        self::assertTrue($this->change()->apply($again, null, true)->auto);
        self::assertSame('sub_test_next', $again->getPaymentDetails()['reload']['consent_subscription_id']);
    }

    public function testASubscriptionFromBeforeTheSourceWasStoredIsAStripePayer(): void
    {
        $legacy = $this->account(['subscription' => ['stripe_subscription_id' => 'sub_test_legacy', 'status' => 'active']]);

        self::assertSame(ReloadPayer::Stripe, ReloadPayer::of($legacy));
        self::assertTrue($this->change()->apply($legacy, null, true)->auto);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function stripeSubscriptionsThatDoNotRun(): iterable
    {
        yield 'canceled' => [['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'canceled', 'subscription_end' => 1_750_000_000]];
        yield 'its last invoice is not paid' => [['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'past_due']];
        yield 'unpaid' => [['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'unpaid']];
        yield 'paused' => [['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'paused']];
        yield 'never completed' => [['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'incomplete_expired']];
        yield 'a state this code does not know' => [['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'resting']];
        yield 'no state at all' => [['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro']];
        yield 'no subscription id' => [['source' => 'stripe', 'status' => 'active']];
        yield 'cancelled for a date that has passed' => [[...self::STRIPE, 'status' => 'canceling', 'cancel_at_period_end' => true, 'cancel_at' => self::PAST]];
        yield 'still active after the period it was to end with' => [[...self::STRIPE, 'cancel_at_period_end' => true, 'subscription_end' => self::PAST]];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function stripeSubscriptionsThatRunPastADate(): iterable
    {
        yield 'a renewal date that passed' => [[...self::STRIPE, 'subscription_end' => self::PAST]];
        yield 'a cancel that was taken back' => [[...self::STRIPE, 'cancel_at_period_end' => false, 'subscription_end' => self::PAST]];
        yield 'a cancel that is still ahead' => [[...self::STRIPE, 'status' => 'canceling', 'cancel_at_period_end' => true, 'cancel_at' => time() + 30 * 86_400, 'subscription_end' => time() + 30 * 86_400]];
    }

    /**
     * Only a scheduled cancel ends a subscription on a date. The end of a
     * period without one is a renewal, and a cancel ahead has not ended it.
     *
     * @param array<string, mixed> $subscription
     */
    #[DataProvider('stripeSubscriptionsThatRunPastADate')]
    public function testASubscriptionWithoutAScheduledEndThatHasPassedIsThePayer(array $subscription): void
    {
        $user = $this->account(['subscription' => $subscription, 'reload' => self::CONSENTED]);

        self::assertSame(ReloadPayer::Stripe, ReloadPayer::of($user));
        self::assertSame('sub_test_pro', ReloadPayer::automaticSubscriptionId($user));
        self::assertTrue($this->settings()->of($user)->auto);
    }

    /** @param array<string, mixed> $subscription */
    #[DataProvider('stripeSubscriptionsThatDoNotRun')]
    public function testAStripeSubscriptionThatDoesNotRunIsNoPayer(array $subscription): void
    {
        $user = $this->account(['subscription' => $subscription, 'reload' => self::CONSENTED]);

        self::assertSame(ReloadPayer::None, ReloadPayer::of($user));
        self::assertFalse($this->settings()->of($user)->auto, 'a consent does not count while the subscription does not run');
        $this->expectRefusal(ReloadSettingsRejected::NEEDS_SAVED_CARD, 409, fn () => $this->change()->apply($user, null, true));
        self::assertSame(40, $this->change()->apply($user, 40, null)->amountEur, 'the amount for a reload by hand can still be stored');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function stripeSubscriptionsThatRunUnpaid(): iterable
    {
        yield 'its payment is not settled' => [[...self::STRIPE, 'settled' => false]];
        yield 'its last payment failed' => [[...self::STRIPE, 'settled' => true, 'payment_failed' => true, 'payment_failed_at' => self::NOW - 3_600]];
    }

    /**
     * A subscription that runs while its payment is not settled, or after a
     * payment failed, allows a reload by hand and none without a click. Its
     * consent is kept, and counts again once the payment went through.
     *
     * @param array<string, mixed> $subscription
     */
    #[DataProvider('stripeSubscriptionsThatRunUnpaid')]
    public function testARunningSubscriptionThatIsNotPaidAllowsAReloadByHandOnly(array $subscription): void
    {
        $user = $this->account(['subscription' => $subscription, 'reload' => self::CONSENTED]);

        self::assertSame(ReloadPayer::Stripe, ReloadPayer::of($user));
        self::assertSame('sub_test_pro', ReloadPayer::stripeSubscriptionId($user), 'a reload by hand may use the saved card');
        self::assertNull(ReloadPayer::automaticSubscriptionId($user), 'a reload without a click may not');
        self::assertFalse($this->settings()->of($user)->auto);
        self::assertNull($this->settings()->of($user)->consentAt);
        $this->expectRefusal(ReloadSettingsRejected::NEEDS_SAVED_CARD, 409, fn () => $this->change()->apply($user, null, true));

        $paid = $this->account(['subscription' => [...self::STRIPE, 'settled' => true], 'reload' => $user->getPaymentDetails()['reload']]);
        self::assertSame('sub_test_pro', ReloadPayer::automaticSubscriptionId($paid));
        self::assertTrue($this->settings()->of($paid)->auto, 'the consent counts again once the payment went through');
        self::assertSame(30, $this->settings()->of($paid)->amountEur);
    }

    /**
     * While the payment is open the page shows the automatic reload as off.
     * An amount stored then is one for a reload by hand: the person never
     * agreed to be charged it without a click, so the automatic reload does
     * not come back with it.
     *
     * @param array<string, mixed> $subscription
     */
    #[DataProvider('stripeSubscriptionsThatRunUnpaid')]
    public function testAnAmountNamedWhileThePaymentIsOpenIsNotChargedWithoutAClickLater(array $subscription): void
    {
        $user = $this->account(['subscription' => $subscription, 'reload' => self::CONSENTED]);

        self::assertSame(100, $this->change()->apply($user, 100, null)->amountEur, 'the amount for a reload by hand can still be stored');
        self::assertSame(['amount_eur' => 100, 'auto' => false], $user->getPaymentDetails()['reload']);

        $paid = $this->account(['subscription' => [...self::STRIPE, 'settled' => true], 'reload' => $user->getPaymentDetails()['reload']]);
        self::assertFalse($this->settings()->of($paid)->auto, 'nobody agreed to 100 without a click');
        self::assertNull($this->settings()->of($paid)->consentAt);

        // Switching it on again is a consent to the amount they see now.
        $again = $this->change()->apply($paid, null, true);
        self::assertTrue($again->auto);
        self::assertSame(100, $again->amountEur);
        self::assertSame(self::NOW, $again->consentAt);
    }

    public function testAnAmountNamedUnderAnotherSubscriptionThanTheConsentSwitchesTheStoredReloadOff(): void
    {
        $next = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_next', 'status' => 'active'];
        $user = $this->account(['subscription' => $next, 'reload' => self::CONSENTED]);

        self::assertFalse($this->change()->apply($user, 20, null)->auto);

        self::assertSame(['amount_eur' => 20, 'auto' => false], $user->getPaymentDetails()['reload']);
    }

    public function testAnAmountChangedWhileTheAutomaticReloadAppliesKeepsItAndItsConsent(): void
    {
        $user = $this->account(['subscription' => self::STRIPE, 'reload' => self::CONSENTED]);

        $choice = $this->change()->apply($user, 50, null);

        self::assertTrue($choice->auto);
        self::assertSame(50, $choice->amountEur);
        self::assertSame(self::NOW - 60, $choice->consentAt);
    }

    public function testARefusedAmountLeavesAnAutomaticReloadThatDoesNotApplyAsItWasStored(): void
    {
        $unpaid = [...self::STRIPE, 'settled' => false];
        $user = $this->account(['subscription' => $unpaid, 'reload' => self::CONSENTED]);

        $this->expectRefusal(ReloadSettingsRejected::AMOUNT_INVALID, 422, fn () => $this->change()->apply($user, 101, null));

        self::assertSame(self::CONSENTED, $user->getPaymentDetails()['reload']);
    }

    /** @return iterable<string, array{string}> */
    public static function statesOfARunningSubscription(): iterable
    {
        yield 'active' => ['active'];
        yield 'in its trial' => ['trialing'];
        yield 'ends with its paid period' => ['canceling'];
    }

    #[DataProvider('statesOfARunningSubscription')]
    public function testARunningStripeSubscriptionIsThePayer(string $status): void
    {
        $user = $this->account(['subscription' => [...self::STRIPE, 'status' => $status], 'reload' => self::CONSENTED]);

        self::assertSame(ReloadPayer::Stripe, ReloadPayer::of($user));
        self::assertTrue($this->settings()->of($user)->auto);
    }

    public function testUntilThePersonChoosesTheAmountIsTheDefaultOfTheirLevel(): void
    {
        self::assertSame(50, $this->settings()->of($this->account([], 'PRO'))->amountEur);
        self::assertNull($this->settings()->of($this->account([], 'BUSINESS'))->amountEur, 'a level without a default reload has no amount until its person chooses one');
        self::assertSame(40, $this->settings()->of($this->account(['reload' => ['amount_eur' => 40]], 'BUSINESS'))->amountEur);
        self::assertSame(20, $this->settings(['CONFIG_BILLING_RELOAD_DEFAULT_EUR' => '{"PRO":20}'])->of($this->account([], 'PRO'))->amountEur);
    }

    public function testAChosenAmountAboveTheMaximumReadsAsTheMaximum(): void
    {
        $user = $this->account(['subscription' => self::STRIPE, 'reload' => [...self::CONSENTED, 'amount_eur' => 300]], 'PRO');

        self::assertSame(300, $this->settings(['CONFIG_BILLING_RELOAD_MAX_EUR' => '500'])->of($user)->amountEur);
        self::assertSame(100, $this->settings()->of($user)->amountEur, 'the largest reload an install allows unless its operator raises it');
        $capped = $this->settings(['CONFIG_BILLING_RELOAD_MAX_EUR' => '200'])->of($user);
        self::assertSame(200, $capped->amountEur, 'not the default of the level, which is 50');
        self::assertTrue($capped->auto, 'a reload of less than the person chose is inside what they agreed to');
        self::assertSame(50, $this->settings()->of($this->account(['reload' => ['amount_eur' => '300']], 'PRO'))->amountEur, 'text is not a stored amount');
    }

    public function testAChosenAmountUnderARaisedMinimumIsNeverChargedWithoutAClick(): void
    {
        $user = $this->account(['subscription' => self::STRIPE, 'reload' => [...self::CONSENTED, 'amount_eur' => 10]], 'PRO');
        self::assertSame(10, $this->settings()->of($user)->amountEur);
        self::assertTrue($this->settings()->of($user)->auto);

        // The operator raises the minimum above what this person chose.
        $raised = ['CONFIG_BILLING_RELOAD_MIN_EUR' => '11'];
        $after = $this->settings($raised)->of($user);

        self::assertSame(11, $after->amountEur, 'the amount shown is the minimum, not the 50 of the level');
        self::assertFalse($after->auto, 'the person agreed to 10; 11 is not charged without a click');
        self::assertSame(self::NOW - 60, $after->consentAt, 'the consent itself still stands');
        $this->expectRefusal(ReloadSettingsRejected::AMOUNT_TOO_LOW, 422, fn () => $this->change($raised)->apply($user, null, true));

        // The person stores an amount while the page shows the switch as off: it stays off.
        $chosenAgain = $this->change($raised)->apply($user, 11, null);
        self::assertSame(11, $chosenAgain->amountEur);
        self::assertFalse($chosenAgain->auto);

        // Switching it on is the consent to that amount.
        $switchedOn = $this->change($raised)->apply($user, null, true);
        self::assertTrue($switchedOn->auto);
        self::assertSame(11, $switchedOn->amountEur);
        self::assertSame(self::NOW, $switchedOn->consentAt);
    }

    public function testALimitSetByMistakeDoesNotRaiseWhatIsChargedWithoutAClick(): void
    {
        $user = $this->account(['subscription' => self::STRIPE, 'reload' => [...self::CONSENTED, 'amount_eur' => 5]], 'PRO');
        self::assertTrue($this->settings(['CONFIG_BILLING_RELOAD_MIN_EUR' => '5'])->of($user)->auto);

        // A maximum under the minimum makes both limits fall back to 10 and 100.
        $broken = $this->settings(['CONFIG_BILLING_RELOAD_MIN_EUR' => '5', 'CONFIG_BILLING_RELOAD_MAX_EUR' => '4'])->of($user);

        self::assertSame(10, $broken->amountEur);
        self::assertFalse($broken->auto);
    }

    /**
     * @param array<string, string> $env
     */
    private function settings(array $env = []): ReloadSettings
    {
        return new ReloadSettings(new ReloadLimits($this->billingSettings($env), new NullLogger()));
    }

    /**
     * @param array<string, string> $env
     */
    private function change(array $env = []): ReloadSettingsChange
    {
        // The double does what the repository does: it hands the stored value of this key to
        // the change, stores what comes back under this key and no other, and stores nothing
        // when the change throws. Inside the change, the other keys read as the account holds them.
        $users = $this->createStub(UserRepository::class);
        $locked = null;
        $users->method('changePaymentDetail')->willReturnCallback(function (User $user, string $key, callable $change) use (&$locked): void {
            $locked = $user;
            try {
                $value = $change($user->getPaymentDetails()[$key] ?? null);
            } finally {
                $locked = null;
            }
            ++$this->saves;
            $user->setPaymentDetails([...$user->getPaymentDetails(), $key => $value]);
        });
        $users->method('lockedPaymentDetail')->willReturnCallback(static function (int $userId, string $key) use (&$locked): mixed {
            self::assertInstanceOf(User::class, $locked, 'a key is read under the lock of a change');

            return $locked->getPaymentDetails()[$key] ?? null;
        });

        return new ReloadSettingsChange(
            $this->settings($env),
            new ReloadLimits($this->billingSettings($env), new NullLogger()),
            $users,
            new MockClock(new \DateTimeImmutable('@'.self::NOW)),
            new NullLogger(),
        );
    }

    /**
     * @param array<string, mixed> $paymentDetails
     */
    private function account(array $paymentDetails, string $level = 'PRO'): User
    {
        $user = new User();
        $user->setUserLevel($level);
        $user->setPaymentDetails($paymentDetails);

        return $user;
    }

    /**
     * @param \Closure(): mixed $change
     */
    private function expectRefusal(string $code, int $status, \Closure $change): void
    {
        try {
            $change();
            self::fail('The change was accepted; expected '.$code.'.');
        } catch (ReloadSettingsRejected $refusal) {
            self::assertSame($code, $refusal->errorCode);
            self::assertSame($status, $refusal->httpStatus);
        }
    }
}
