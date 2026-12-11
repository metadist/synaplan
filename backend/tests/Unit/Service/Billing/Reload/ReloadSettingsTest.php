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
 * limits, and the automatic reload only with a Stripe payer and a recorded
 * consent (money rule M2). An account an app store or a partner bills has no
 * reload at all (money rule M7).
 */
final class ReloadSettingsTest extends TestCase
{
    use BillingSettingsDoubles;

    /** 2026-12-11 12:00:00 UTC. */
    private const NOW = 1_796_990_400;

    private const STRIPE = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_pro', 'status' => 'active'];

    /** How often the account was saved. */
    private int $saves = 0;

    /** @return iterable<string, array{mixed, string}> */
    public static function refusedAmounts(): iterable
    {
        yield '9 is under the minimum' => [9, ReloadSettingsRejected::AMOUNT_TOO_LOW];
        yield '0 is under the minimum' => [0, ReloadSettingsRejected::AMOUNT_TOO_LOW];
        yield '-10 is under the minimum' => [-10, ReloadSettingsRejected::AMOUNT_TOO_LOW];
        yield '10.50 is not whole' => [10.50, ReloadSettingsRejected::AMOUNT_INVALID];
        yield '501 is over the maximum' => [501, ReloadSettingsRejected::AMOUNT_INVALID];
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
        self::assertSame(500, $this->change()->apply($user, 500, null)->amountEur);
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
    }

    /** @param array<string, mixed> $subscription */
    #[DataProvider('payersThatAreNotStripe')]
    public function testAnAccountAnotherPayerBillsIsRefusedWith409(array $subscription): void
    {
        $user = $this->account(['subscription' => $subscription]);

        self::assertSame(ReloadPayer::Other, ReloadPayer::of($user));
        $this->expectRefusal(ReloadSettingsRejected::PAYER_NOT_STRIPE, 409, fn () => $this->change()->apply($user, 30, null));
        $this->expectRefusal(ReloadSettingsRejected::PAYER_NOT_STRIPE, 409, fn () => $this->change()->apply($user, null, true));
        $this->expectRefusal(ReloadSettingsRejected::PAYER_NOT_STRIPE, 409, fn () => $this->change()->apply($user, null, false));
        self::assertSame(0, $this->saves);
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
        $halfAConsent = $this->account(['subscription' => self::STRIPE, 'reload' => ['auto' => true, 'consent_at' => self::NOW]]);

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
            ['consent_at' => self::NOW, 'consent_source' => 'plan_page', 'auto' => true],
            $user->getPaymentDetails()['reload'],
        );
        self::assertSame(self::STRIPE, $user->getPaymentDetails()['subscription'], 'the rest of the payment details is left alone');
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

    public function testAnEarlierConsentStandsWhenAutoIsSwitchedOnAgain(): void
    {
        $atCheckout = ['amount_eur' => 10, 'auto' => true, 'consent_at' => self::NOW - 86_400, 'consent_source' => 'checkout'];
        $user = $this->account(['subscription' => self::STRIPE, 'reload' => $atCheckout]);

        $choice = $this->change()->apply($user, 30, true);

        self::assertSame(self::NOW - 86_400, $choice->consentAt);
        self::assertSame('checkout', $choice->consentSource);
        self::assertSame(30, $choice->amountEur);
    }

    public function testAConsentDoesNotOutliveTheStripePayer(): void
    {
        $consented = ['amount_eur' => 30, 'auto' => true, 'consent_at' => self::NOW - 60, 'consent_source' => 'plan_page'];

        self::assertTrue($this->settings()->of($this->account(['subscription' => self::STRIPE, 'reload' => $consented]))->auto);
        self::assertFalse($this->settings()->of($this->account(['subscription' => ['source' => 'apple', 'status' => 'active'], 'reload' => $consented]))->auto);
        self::assertFalse($this->settings()->of($this->account(['reload' => $consented]))->auto);
    }

    public function testASubscriptionFromBeforeTheSourceWasStoredIsAStripePayer(): void
    {
        $legacy = $this->account(['subscription' => ['stripe_subscription_id' => 'sub_test_legacy', 'status' => 'active']]);

        self::assertSame(ReloadPayer::Stripe, ReloadPayer::of($legacy));
        self::assertTrue($this->change()->apply($legacy, null, true)->auto);
    }

    public function testUntilThePersonChoosesTheAmountIsTheDefaultOfTheirLevel(): void
    {
        self::assertSame(50, $this->settings()->of($this->account([], 'PRO'))->amountEur);
        self::assertSame(10, $this->settings()->of($this->account([], 'BUSINESS'))->amountEur);
        self::assertSame(20, $this->settings(['CONFIG_BILLING_RELOAD_DEFAULT_EUR' => '{"PRO":20}'])->of($this->account([], 'PRO'))->amountEur);
    }

    public function testAStoredAmountOutsideTheLimitsGivesWayToTheDefault(): void
    {
        $user = $this->account(['reload' => ['amount_eur' => 300]], 'PRO');

        self::assertSame(300, $this->settings()->of($user)->amountEur);
        self::assertSame(50, $this->settings(['CONFIG_BILLING_RELOAD_MAX_EUR' => '200'])->of($user)->amountEur);
        self::assertSame(50, $this->settings()->of($this->account(['reload' => ['amount_eur' => '300']], 'PRO'))->amountEur, 'text is not a stored amount');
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
        $users = $this->createStub(UserRepository::class);
        $users->method('save')->willReturnCallback(function (): void {
            ++$this->saves;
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
