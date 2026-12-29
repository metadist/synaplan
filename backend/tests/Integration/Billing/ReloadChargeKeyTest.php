<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadCharger;
use App\Service\Billing\Reload\ReloadOutcome;
use App\Service\Billing\Reload\ReloadRefused;
use App\Tests\Support\HookedReloadGateway;
use App\Tests\Support\ReloadScene;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The idempotency key a charge of a reload is sent under.
 *
 * Stripe answers a key it has seen with the answer it gave then, and
 * refuses a key that comes back with other parameters. So the key must be
 * new for every attempt after a known answer, the same for two clicks on
 * one attempt, and never the same for two payment methods (money rule M4:
 * a failed reload is charged again only when the person asks, and then for
 * real).
 *
 * The clock stands still unless a test moves it, so two attempts in one
 * second are the usual case here and not a lucky one.
 */
final class ReloadChargeKeyTest extends KernelTestCase
{
    use ReloadScene;

    private const CUSTOMER = 'cus_test_decline_keys';

    private FakeReloadChargeGateway $fake;
    private HookedReloadGateway $gateway;
    private MockClock $clock;
    private ReloadCharger $charger;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->fake = new FakeReloadChargeGateway();
        $this->gateway = new HookedReloadGateway($this->fake);
        $this->clock = new MockClock('2026-12-11 10:00:00');
        $this->charger = $this->reloadCharger($this->gateway, $this->clock);
        $this->user = $this->reloadAccount('EDU', [
            'stripe_customer_id' => self::CUSTOMER,
            'subscription' => ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload_keys', 'status' => 'active', 'plan' => 'EDU'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testEveryAttemptAfterAnAnswerHasAKeyOfItsOwnAlsoWithinOneSecond(): void
    {
        self::assertSame('failed', $this->charger->now($this->user, 10)->state);
        self::assertSame('failed', $this->charger->retry($this->user, 10)->state, 'declined again, in the same second');

        // The person saves another card, which is declined too.
        $this->fake->useCard(self::CUSTOMER, FakeReloadChargeGateway::CARD_DECLINED, 'pm_fake_second_card');
        self::assertSame('failed', $this->charger->retry($this->user, 10)->state);

        $keys = $this->keys();
        self::assertCount(3, $keys);
        self::assertCount(3, array_unique($keys), 'three attempts, three keys');
        // A retry is pending again when it is sent, so every key names that state.
        $start = sprintf('reload-%d-%d-pay-', $this->user->getId(), $this->reloadRows($this->user)[0]['BID']);
        self::assertStringStartsWith($start.FakeReloadChargeGateway::METHOD_ID.'-pending-', $keys[0]);
        self::assertStringStartsWith($start.FakeReloadChargeGateway::METHOD_ID.'-pending-', $keys[1]);
        self::assertStringStartsWith($start.'pm_fake_second_card-pending-', $keys[2], 'the key names the method that is charged');

        // The card pays now. The fourth attempt is a new request and is charged for real.
        $this->fake->useCard(self::CUSTOMER, FakeReloadChargeGateway::CARD_PAYS);
        self::assertSame('paid', $this->charger->retry($this->user, 10)->state);
        self::assertCount(4, array_unique($this->keys()));
        self::assertSame(1, $this->fake->payments());
    }

    public function testAnAttemptLongAfterTwoDeclinesInOneSecondDoesNotGetTheKeyOfTheSecond(): void
    {
        $this->charger->now($this->user, 10);
        $this->charger->retry($this->user, 10);
        $this->clock->sleep(600);

        $this->charger->retry($this->user, 10);

        $keys = $this->keys();
        self::assertCount(3, array_unique($keys));
        self::assertNotSame($keys[1], $keys[2], 'the card is asked again, not answered from the stored decline');
    }

    public function testTwoClicksOnOneAttemptShareOneKey(): void
    {
        $this->charger->now($this->user, 10);
        $this->fake->useCard(self::CUSTOMER, FakeReloadChargeGateway::CARD_PAYS);
        $second = null;
        // The second click arrives while the first one is on its way to the provider.
        $this->gateway->before['pay'] = function () use (&$second): void {
            $second = $this->charger->retry($this->user, 10)->state;
        };

        $first = $this->charger->retry($this->user, 10)->state;

        $keys = $this->keys();
        self::assertCount(3, $keys, 'the declined charge, and the two clicks');
        self::assertSame($keys[1], $keys[2], 'one attempt, one key');
        self::assertNotSame($keys[0], $keys[1]);
        self::assertSame(['paid', 'paid'], [$first, $second]);
        self::assertSame(1, $this->fake->payments(), 'so the provider charged once');
        self::assertSame('10.00', $this->reloadRows($this->user)[0]['BAMOUNT']);
        self::assertCount(1, $this->reloadRows($this->user));
    }

    public function testAChargeWithoutAnAnswerIsRepeatedUnderTheSameKey(): void
    {
        $this->fake->useCard(self::CUSTOMER, FakeReloadChargeGateway::CARD_PAYS);
        $this->fake->unavailableAt = 'pay';
        self::assertSame(ReloadRefused::GATEWAY_UNAVAILABLE, $this->refusal(fn (): ReloadOutcome => $this->charger->now($this->user, 10)));
        $this->fake->unavailableAt = null;
        $this->clock->sleep(30);

        self::assertSame('paid', $this->charger->retry($this->user, 10)->state);

        $keys = $this->keys();
        self::assertCount(2, $keys);
        self::assertSame($keys[0], $keys[1], 'whether the first one went through is not known, so it is the same request again');
        self::assertSame(1, $this->fake->payments());
    }

    public function testACardThatWasReplacedAfterALostAnswerIsChargedUnderAnotherKey(): void
    {
        $this->fake->useCard(self::CUSTOMER, FakeReloadChargeGateway::CARD_PAYS);
        $this->fake->unavailableAt = 'pay';
        $this->refusal(fn (): ReloadOutcome => $this->charger->now($this->user, 10));
        $this->fake->unavailableAt = null;
        $this->fake->useCard(self::CUSTOMER, FakeReloadChargeGateway::CARD_PAYS, 'pm_fake_second_card');

        self::assertSame('paid', $this->charger->retry($this->user, 10)->state);

        $keys = $this->keys();
        self::assertNotSame($keys[0], $keys[1], 'Stripe refuses a key that comes back with another payment method');
        self::assertStringContainsString('-pay-pm_fake_second_card-', $keys[1]);
    }

    public function testAChargeTheProviderAnsweredWithAnErrorIsNotRepeatedUnderItsKey(): void
    {
        $this->fake->useCard(self::CUSTOMER, FakeReloadChargeGateway::CARD_PAYS);
        $this->fake->refusedAt = 'pay';
        self::assertSame(ReloadRefused::GATEWAY_UNAVAILABLE, $this->refusal(fn (): ReloadOutcome => $this->charger->now($this->user, 10)));
        self::assertSame('pending', $this->reloadRows($this->user)[0]['BSTATUS'], 'the reload stays open with its invoice');
        $this->fake->refusedAt = null;

        self::assertSame('paid', $this->charger->retry($this->user, 10)->state);

        $keys = $this->keys();
        self::assertNotSame($keys[0], $keys[1], 'Stripe would answer the old key with the old error');
        self::assertSame(1, $this->fake->payments());
    }

    /**
     * The idempotency keys of the charges, in the order they were sent.
     *
     * @return list<string>
     */
    private function keys(): array
    {
        return array_map(static fn (array $call): string => (string) $call['key'], $this->fake->callsOf('pay'));
    }

    /** The code a reload call was refused with. */
    private function refusal(\Closure $call): ?string
    {
        try {
            $call();
        } catch (ReloadRefused $refused) {
            return $refused->errorCode;
        }

        return null;
    }
}
