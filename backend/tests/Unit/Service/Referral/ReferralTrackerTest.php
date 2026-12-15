<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Referral;

use App\Entity\User;
use App\Message\TrackReferralLead;
use App\Message\TrackReferralSale;
use App\Repository\UserRepository;
use App\Service\Billing\StripeEntitlement;
use App\Service\Referral\DubClient;
use App\Service\Referral\ReferralTracker;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\StripeObject;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class ReferralTrackerTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];
    private bool $busFails = false;
    private UserRepository&MockObject $users;
    private StripeEntitlement&MockObject $entitlement;
    private RequestStack $requests;

    protected function setUp(): void
    {
        $this->users = $this->createMock(UserRepository::class);
        $this->users->method('storePaymentDetail')->willReturnCallback(static function (User $user, string $key, array|string $value): void {
            $user->setPaymentDetails([...$user->getPaymentDetails(), $key => $value]);
        });
        $this->entitlement = $this->createMock(StripeEntitlement::class);
        $this->entitlement->method('subscriptionIdOfInvoice')->willReturnCallback(
            static fn (StripeObject $invoice): ?string => is_string($invoice->subscription ?? null) ? $invoice->subscription : null,
        );
        $this->requests = new RequestStack();
    }

    public function testWithoutAKeyNothingIsStoredOrQueued(): void
    {
        $user = $this->user(7);
        $this->users->expects($this->never())->method('storePaymentDetail');
        $tracker = $this->tracker('');

        $tracker->signedUp($user, 'Rk4jQnU2tV9xLb1A');
        $user->setPaymentDetails(['referral' => ['provider' => 'dub']]);
        $tracker->invoicePaid($user, $this->invoice());

        self::assertSame([], $this->dispatched);
    }

    public function testASignUpWithAClickIdIsMarkedAndItsLeadQueued(): void
    {
        $user = $this->user(7);

        $this->tracker()->signedUp($user, 'Rk4jQnU2tV9xLb1A');

        self::assertTrue(ReferralTracker::isReferred($user));
        self::assertSame('Rk4jQnU2tV9xLb1A', $user->getPaymentDetails()['referral']['clickId']);
        self::assertTrue($user->getPaymentDetails()['referral']['leadQueued']);
        self::assertEquals([new TrackReferralLead(7, 'Rk4jQnU2tV9xLb1A')], $this->dispatched);
    }

    public function testWithoutAnExplicitIdTheCookieOfTheRequestIsRead(): void
    {
        $this->requests->push(Request::create('/api/v1/auth/register', 'POST', [], ['dub_id' => 'FromTheCookie1']));

        $this->tracker()->signedUp($this->user(7));

        self::assertEquals([new TrackReferralLead(7, 'FromTheCookie1')], $this->dispatched);
    }

    public function testNoClickIdMeansNoReferral(): void
    {
        $this->requests->push(Request::create('/api/v1/auth/register', 'POST'));
        $user = $this->user(7);

        $this->tracker()->signedUp($user, 'not a click id');

        self::assertFalse(ReferralTracker::isReferred($user));
        self::assertSame([], $this->dispatched);
    }

    public function testTheFirstReferralOfAnAccountStays(): void
    {
        $user = $this->user(7);
        $user->setPaymentDetails(['referral' => ['provider' => 'dub', 'clickId' => 'FirstClick001']]);
        $this->users->expects($this->never())->method('storePaymentDetail');

        $this->tracker()->signedUp($user, 'SecondClick02');

        self::assertSame([], $this->dispatched);
    }

    public function testAPaidSubscriptionInvoiceOfAReferredAccountIsASaleWithoutTax(): void
    {
        $user = $this->referred(7);

        $this->tracker()->invoicePaid($user, $this->invoice());

        self::assertEquals([new TrackReferralSale(7, 'in_1', 2521, 'usd')], $this->dispatched);
    }

    public function testReloadsFreeOpenAndOneOffInvoicesAreNotSales(): void
    {
        $tracker = $this->tracker();
        $user = $this->referred(7);

        $tracker->invoicePaid($user, $this->invoice(['metadata' => ['type' => 'reload', 'user_id' => '7']]));
        $tracker->invoicePaid($user, $this->invoice(['total_excluding_tax' => 0]));
        $tracker->invoicePaid($user, $this->invoice(['status' => 'open']));
        $tracker->invoicePaid($user, $this->invoice(['subscription' => null]));
        $tracker->invoicePaid($user, null);

        self::assertSame([], $this->dispatched);
    }

    public function testAnAccountNobodyReferredSendsNoSale(): void
    {
        $this->tracker()->invoicePaid($this->user(7), $this->invoice());

        self::assertSame([], $this->dispatched);
    }

    public function testTheWebhookFindsTheAccountByItsStripeCustomer(): void
    {
        $referred = $this->referred(7);
        $this->users->method('findByStripeCustomerId')->willReturnCallback(static fn (string $id): ?User => 'cus_1' === $id ? $referred : null);

        $this->tracker()->invoicePaidByCustomer($this->invoice());

        self::assertEquals([new TrackReferralSale(7, 'in_1', 2521, 'usd')], $this->dispatched);
    }

    public function testAQueueThatFailsNeverBreaksTheSignUpAndKeepsTheLeadPending(): void
    {
        $this->busFails = true;
        $user = $this->user(7);

        $this->tracker()->signedUp($user, 'Rk4jQnU2tV9xLb1A');
        $this->tracker()->invoicePaid($user, $this->invoice());

        self::assertSame([], $this->dispatched);
        self::assertTrue(ReferralTracker::isReferred($user));
        self::assertFalse($user->getPaymentDetails()['referral']['leadQueued']);
    }

    public function testAPendingLeadIsQueuedAgainBeforeTheNextSale(): void
    {
        $user = $this->referred(7);
        $user->setPaymentDetails(['referral' => [...$user->getPaymentDetails()['referral'], 'leadQueued' => false]]);
        $tracker = $this->tracker();

        $tracker->invoicePaid($user, $this->invoice());
        $tracker->invoicePaid($user, $this->invoice(['id' => 'in_2']));

        self::assertEquals([
            new TrackReferralLead(7, 'Rk4jQnU2tV9xLb1A'),
            new TrackReferralSale(7, 'in_1', 2521, 'usd'),
            new TrackReferralSale(7, 'in_2', 2521, 'usd'),
        ], $this->dispatched);
        self::assertTrue($user->getPaymentDetails()['referral']['leadQueued']);
    }

    public function testTheWebhookFailsWhenTheQueueRefusesTheSaleSoStripeSendsItAgain(): void
    {
        $referred = $this->referred(7);
        $this->users->method('findByStripeCustomerId')->willReturn($referred);
        $this->busFails = true;

        $this->expectException(\RuntimeException::class);
        $this->tracker()->invoicePaidByCustomer($this->invoice());
    }

    public function testWithoutAKeyNoClickIdIsReadFromARequest(): void
    {
        $request = Request::create('/api/v1/checkout/start', 'POST', ['referralClickId' => 'Rk4jQnU2tV9xLb1A'], ['dub_id' => 'FromTheCookie1']);

        self::assertNull($this->tracker('')->clickIdOf($request));
        self::assertSame('Rk4jQnU2tV9xLb1A', $this->tracker()->clickIdOf($request));
    }

    private function tracker(string $key = 'dub_test_not_a_real_key'): ReferralTracker
    {
        $bus = new class($this) implements MessageBusInterface {
            public function __construct(private readonly ReferralTrackerTest $test)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->test->record($message);

                return new Envelope($message, $stamps);
            }
        };

        return new ReferralTracker(new DubClient(new MockHttpClient(), $key), $this->users, $this->entitlement, $bus, $this->requests, new NullLogger());
    }

    public function record(object $message): void
    {
        if ($this->busFails) {
            throw new \RuntimeException('Redis is gone');
        }
        $this->dispatched[] = $message;
    }

    private function user(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);
        $user->setPaymentDetails([]);

        return $user;
    }

    private function referred(int $id): User
    {
        $user = $this->user($id);
        $user->setPaymentDetails(['referral' => ['provider' => 'dub', 'clickId' => 'Rk4jQnU2tV9xLb1A']]);

        return $user;
    }

    /**
     * @param array<string, mixed> $override
     */
    private function invoice(array $override = []): StripeObject
    {
        return StripeObject::constructFrom([
            'id' => 'in_1',
            'customer' => 'cus_1',
            'subscription' => 'sub_1',
            'status' => 'paid',
            'currency' => 'usd',
            'total' => 3000,
            'total_excluding_tax' => 2521,
            ...$override,
        ]);
    }
}
