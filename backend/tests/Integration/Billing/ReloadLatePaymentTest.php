<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Service\Billing\Reload\ReloadGatewayUnavailable;
use App\Service\Billing\Reload\ReloadInvoiceHandler;
use App\Tests\Support\HookedReloadGateway;
use App\Tests\Support\ReloadScene;
use App\Tests\Trait\AuthenticatedTestTrait;
use Stripe\StripeObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Money that arrives is credited, also when its reload was given up by
 * then.
 *
 * A reload is given up when the provider did not answer a call. The call
 * may have been carried out all the same, and an invoice that is paid
 * cannot be taken back: the customer's balance paid it when it was
 * finalized, or the person paid it on its page before it was voided. Stripe
 * reports that payment, and the reload it was made for is credited then.
 *
 * Money rule M3 from this side: such a payment is one credit, however often
 * it is reported, only the reload's own invoice credits it, and a reload
 * the person started in the meantime is a reload of its own. The last four
 * tests are about the answer of a call: it never says that nothing was
 * charged while the row says paid.
 */
final class ReloadLatePaymentTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ReloadScene;

    private const NOW_URL = '/api/v1/subscription/reload/now';
    private const RETRY_URL = '/api/v1/subscription/reload/retry';

    private const RUNNING = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload_late', 'status' => 'active', 'plan' => 'EDU'];

    private KernelBrowser $client;
    private FakeReloadChargeGateway $fake;
    private HookedReloadGateway $gateway;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        // One kernel for every request of a test, so the provider below keeps its invoices.
        $this->client->disableReboot();
        $this->fake = new FakeReloadChargeGateway();
        $this->gateway = new HookedReloadGateway($this->fake);
        static::getContainer()->set(ReloadChargeGateway::class, $this->gateway);
    }

    protected function tearDown(): void
    {
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testAnInvoiceThatWasPaidWhenItsFinalizeGotNoAnswerIsCreditedOnceWhenItIsReported(): void
    {
        $user = $this->subscriber('cus_test_late_balance');
        $this->fake->paidAtFinalize = true;
        $this->gateway->after['finalize'] = self::theAnswerIsLost(...);

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_GATEWAY_UNAVAILABLE', $this->json()['code']);
        $row = $this->reloadRows($user)[0];
        $reloadId = (int) $row['BID'];
        $invoiceId = (string) $row['BSTRIPE_INVOICE_ID'];
        self::assertSame('void', $row['BSTATUS'], 'the reload was given up');
        self::assertNull($row['BOPEN']);
        self::assertSame([], $this->fake->callsOf('pay'), 'no card was charged');
        self::assertTrue($this->fake->invoice($invoiceId)->isPaid(), 'the balance of the customer paid it, and a paid invoice cannot be taken back');
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'nothing is credited before the payment is reported');

        // Stripe reports the payment under both names, and once more.
        $this->reportPaid($user, $reloadId, $invoiceId);
        $this->reportPaid($user, $reloadId, $invoiceId, 'invoice.payment_succeeded');
        $this->reportPaid($user, $reloadId, $invoiceId);

        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS'], 'the money arrived, so it is credited');
        self::assertNull($rows[0]['BOPEN']);
        self::assertSame($invoiceId, $rows[0]['BSTRIPE_INVOICE_ID']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'once');

        // The dialog asks about the reload it started.
        $this->post(self::RETRY_URL, ['amount_eur' => 10, 'reload_id' => $reloadId]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'paid', 'reload_id' => $reloadId, 'amount_eur' => 10, 'credit_eur' => 10, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());
    }

    public function testAnInvoiceThatIsPaidOnItsPageWhileARetryGivesItsReloadUpIsCredited(): void
    {
        $user = $this->subscriber('cus_test_late_confirm');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('action_required', $this->json()['state']);
        $row = $this->reloadRows($user)[0];
        $reloadId = (int) $row['BID'];
        $invoiceId = (string) $row['BSTRIPE_INVOICE_ID'];
        $this->fake->writeOff($invoiceId);
        // The retry has read the invoice as written off. The person pays it on its page before the retry voids it.
        $this->gateway->before['discard'] = function () use ($invoiceId): void {
            $this->fake->payOnItsPage($invoiceId);
        };

        $this->post(self::RETRY_URL, ['amount_eur' => 10, 'reload_id' => $reloadId]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('none', $this->json()['state']);
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS'], 'the retry gave the reload up');
        self::assertTrue($this->fake->invoice($invoiceId)->isPaid());
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);

        $this->reportPaid($user, $reloadId, $invoiceId);

        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        $this->post(self::RETRY_URL, ['amount_eur' => 10, 'reload_id' => $reloadId]);
        self::assertSame('paid', $this->json()['state']);
        self::assertSame(10, $this->json()['credit_eur']);
    }

    public function testAReloadThatWasGivenUpIsCreditedByItsOwnInvoiceOnly(): void
    {
        $user = $this->subscriber('cus_test_late_own');
        $other = $this->subscriber('cus_test_late_stranger');
        $reloadId = (int) $this->reloads()->open((int) $user->getId(), '10.00', ReloadTrigger::Manual, time());
        self::assertTrue($this->reloads()->attachInvoice($reloadId, 'in_test_its_own', null, time()));
        self::assertTrue($this->reloads()->markVoid($reloadId, time()));

        // Another invoice than the one the reload holds.
        $this->reportPaid($user, $reloadId, 'in_test_another');
        // Its own invoice, in the name of another account.
        $this->reportPaid($other, $reloadId, 'in_test_its_own');

        $row = $this->reloadRows($user)[0];
        self::assertSame('void', $row['BSTATUS']);
        self::assertSame('in_test_its_own', $row['BSTRIPE_INVOICE_ID']);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $other->getId())->paid);

        $this->reportPaid($user, $reloadId, 'in_test_its_own');

        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS'], 'the right one is credited');
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testAReloadThatEndedBecauseItsPaidInvoiceHeldNothingIsNotCreditedWhenTheEventIsRepeated(): void
    {
        $user = $this->subscriber('cus_test_late_nothing');
        $reloadId = (int) $this->reloads()->open((int) $user->getId(), '10.00', ReloadTrigger::Manual, time());
        $nothing = $this->reloadInvoiceObject('in_test_late_nothing', $user, $reloadId, 'paid', ['total' => 0, 'total_excluding_tax' => 0]);
        $this->postStripeEvent($this->client, 'invoice.paid', $nothing);
        self::assertSame('paid_not_credited', $this->reloadRows($user)[0]['BERROR_CODE']);

        $this->postStripeEvent($this->client, 'invoice.paid', $nothing);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->postStripeEvent($this->client, 'invoice.payment_succeeded', $nothing);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $row = $this->reloadRows($user)[0];
        self::assertSame('void', $row['BSTATUS'], 'there is still nothing to credit');
        self::assertSame('paid_not_credited', $row['BERROR_CODE']);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testALatePaymentAndTheReloadThatWasStartedAfterTheGiveUpAreTwoCredits(): void
    {
        $user = $this->subscriber('cus_test_late_two');
        $this->fake->paidAtFinalize = true;
        $this->gateway->after['finalize'] = self::theAnswerIsLost(...);
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame(Response::HTTP_BAD_GATEWAY, $this->client->getResponse()->getStatusCode());
        $first = $this->reloadRows($user)[0];

        // The person clicks again. This time nothing is lost, and their bank asks them to confirm.
        $this->fake->paidAtFinalize = false;
        $this->fake->useCard('cus_test_late_two', FakeReloadChargeGateway::CARD_NEEDS_THE_PERSON);
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('action_required', $this->json()['state']);
        $second = $this->reloadRows($user)[1];

        // The payment of the first reload is reported while the second one is open.
        $this->reportPaid($user, (int) $first['BID'], (string) $first['BSTRIPE_INVOICE_ID']);

        $rows = $this->reloadRows($user);
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertNull($rows[0]['BOPEN'], 'the reload that was given up takes no slot when it is paid');
        self::assertSame('action_required', $rows[1]['BSTATUS'], 'the reload that is open is not touched');
        self::assertSame('1', (string) $rows[1]['BOPEN']);
        self::assertSame($second['BSTRIPE_INVOICE_ID'], $rows[1]['BSTRIPE_INVOICE_ID']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);

        // The person pays the second one on its page.
        $this->fake->payOnItsPage((string) $second['BSTRIPE_INVOICE_ID']);
        $this->reportPaid($user, (int) $second['BID'], (string) $second['BSTRIPE_INVOICE_ID']);

        $rows = $this->reloadRows($user);
        self::assertCount(2, $rows);
        self::assertSame(['paid', 'paid'], array_column($rows, 'BSTATUS'));
        self::assertNotSame($rows[0]['BSTRIPE_INVOICE_ID'], $rows[1]['BSTRIPE_INVOICE_ID']);
        self::assertSame('20.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'two payments are two credits');
    }

    public function testALostAnswerToFinalizeIsAnsweredAsPaidWhenTheEventCreditedTheReloadFirst(): void
    {
        $user = $this->subscriber('cus_test_late_answer_finalize');
        $this->fake->paidAtFinalize = true;
        $this->gateway->after['finalize'] = function () use ($user): void {
            $this->stripeReportsThePayment($user);
            self::theAnswerIsLost();
        };

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        $this->assertAnsweredAsPaidOnce($user, 'not a 502 that says nothing was credited');
        self::assertSame([], $this->fake->callsOf('pay'));
    }

    public function testAReloadThatTheEventPaidBeforeItsFinalizedInvoiceWasStoredIsAnsweredAsPaid(): void
    {
        $user = $this->subscriber('cus_test_late_answer_stored');
        $this->fake->paidAtFinalize = true;
        // The row is paid, and so closed, when the request comes back to store the invoice on it.
        $this->gateway->after['finalize'] = function () use ($user): void {
            $this->stripeReportsThePayment($user);
        };

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        $this->assertAnsweredAsPaidOnce($user, 'not a 409 that says the reload ended');
        self::assertSame([], $this->fake->callsOf('pay'));
    }

    public function testALostAnswerToTheChargeIsAnsweredAsPaidWhenTheEventCreditedTheReloadFirst(): void
    {
        $user = $this->subscriber('cus_test_late_answer_charge');
        $this->gateway->after['pay'] = function () use ($user): void {
            $this->stripeReportsThePayment($user);
            self::theAnswerIsLost();
        };

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        $this->assertAnsweredAsPaidOnce($user, 'not a 502 that says nothing was credited');
        self::assertSame(1, $this->fake->payments(), 'one payment');
    }

    public function testARetryThatGetsNoAnswerIsAnsweredAsPaidWhenTheEventCreditedTheReloadFirst(): void
    {
        $user = $this->subscriber('cus_test_late_confirm_answer');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('action_required', $this->json()['state']);
        $row = $this->reloadRows($user)[0];
        $this->fake->payOnItsPage((string) $row['BSTRIPE_INVOICE_ID']);
        // The event arrives while the retry is on its way to the provider, which does not answer it.
        $this->gateway->before['invoice'] = function () use ($user): void {
            $this->stripeReportsThePayment($user);
        };
        $this->fake->unavailableAt = 'invoice';

        $this->post(self::RETRY_URL, ['amount_eur' => 10, 'reload_id' => (int) $row['BID']]);

        $this->assertAnsweredAsPaidOnce($user, 'not a 502 that says nothing was credited');
    }

    /** The last call was answered as paid with the credit, and the account has one reload, credited once. */
    private function assertAnsweredAsPaidOnce(User $user, string $message): void
    {
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), $message);
        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame(['state' => 'paid', 'reload_id' => (int) $rows[0]['BID'], 'amount_eur' => 10, 'credit_eur' => 10, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertNull($rows[0]['BOPEN']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'credited once');
    }

    /** What a call to the provider ends as when the provider carried it out and its answer did not arrive. */
    private static function theAnswerIsLost(): never
    {
        throw new ReloadGatewayUnavailable('The provider carried the call out and its answer was lost.');
    }

    /**
     * Stripe's event for the paid invoice of the reload $user started last,
     * handled in the middle of a request: the code the webhook route runs
     * for it.
     */
    private function stripeReportsThePayment(User $user): void
    {
        $rows = $this->reloadRows($user);
        $row = $rows[array_key_last($rows)];
        $invoice = $this->reloadInvoiceObject((string) $row['BSTRIPE_INVOICE_ID'], $user, (int) $row['BID'], 'paid');

        self::assertTrue(static::getContainer()->get(ReloadInvoiceHandler::class)->handle('invoice.paid', StripeObject::constructFrom($invoice)));
    }

    /** Posts Stripe's event for the paid invoice of a reload to the webhook route. */
    private function reportPaid(User $user, int $reloadId, string $invoiceId, string $event = 'invoice.paid'): void
    {
        $this->postStripeEvent($this->client, $event, $this->reloadInvoiceObject($invoiceId, $user, $reloadId, 'paid'));
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    /** An account on EDU with a running Stripe subscription, signed in. */
    private function subscriber(string $customerId): User
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => $customerId, 'subscription' => self::RUNNING]);
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    /** @param array<string, mixed> $body */
    private function post(string $url, array $body = []): void
    {
        $this->client->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function reloads(): BillingReloadRepository
    {
        return static::getContainer()->get(BillingReloadRepository::class);
    }
}
