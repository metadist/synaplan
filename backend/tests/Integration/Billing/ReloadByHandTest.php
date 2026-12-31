<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Controller\ReloadController;
use App\Entity\User;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Service\Auth\TokenService;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Service\Billing\Reload\ReloadCredit;
use App\Service\Billing\Reload\ReloadInvoice;
use App\Service\Billing\Reload\ReloadInvoiceHandler;
use App\Tests\Support\HookedReloadGateway;
use App\Tests\Support\ReloadScene;
use App\Tests\Trait\AuthenticatedTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\StripeObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person reloads their budget by hand: `POST /api/v1/subscription/reload/now`
 * and `POST /api/v1/subscription/reload/retry`, from the click to the credit.
 *
 * The payment provider is {@see FakeReloadChargeGateway}, one instance for
 * the whole test, so every call the reload makes can be read back and no
 * request leaves the process. Stripe's events are posted to the webhook
 * route, signed with the fake secret of the test environment.
 *
 * Money rules checked here: one reload in flight and one credit per paid
 * invoice (M3), nothing is retried or collected without the person (M4),
 * and an account that an app store bills never gets an invoice (M7).
 */
final class ReloadByHandTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ReloadScene;

    private const NOW_URL = '/api/v1/subscription/reload/now';
    private const RETRY_URL = '/api/v1/subscription/reload/retry';

    private const RUNNING = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload_hand', 'status' => 'active', 'plan' => 'EDU'];

    private KernelBrowser $client;
    private FakeReloadChargeGateway $gateway;

    /** What the reload code talks to: the fake above, with a way to change what an invoice reads as. */
    private HookedReloadGateway $provider;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        // One kernel for every request of a test, so the provider below keeps its invoices.
        $this->client->disableReboot();
        $this->gateway = new FakeReloadChargeGateway();
        $this->provider = new HookedReloadGateway($this->gateway);
        static::getContainer()->set(ReloadChargeGateway::class, $this->provider);
    }

    protected function tearDown(): void
    {
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testAReloadByHandWithASavedCardIsOneInvoiceAndOneCredit(): void
    {
        $user = $this->subscriber('cus_test_saved_card');

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'paid', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => 10, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());

        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertSame('manual', $rows[0]['BTRIGGER']);
        self::assertNull($rows[0]['BOPEN']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);

        // One invoice with one line, finalized once and charged once.
        $key = sprintf('reload-%d-%d', $user->getId(), $rows[0]['BID']);
        $invoice = $this->gateway->callsOf('createInvoice');
        self::assertCount(1, $invoice);
        self::assertSame(
            [
                'customer' => 'cus_test_saved_card',
                'collection_method' => 'charge_automatically',
                'auto_advance' => false,
                'automatic_tax' => ['enabled' => false],
                'currency' => 'eur',
                'pending_invoice_items_behavior' => 'exclude',
                // Empty on purpose: no discount of the customer comes off the amount on the button.
                'discounts' => '',
                'metadata' => ['type' => 'reload', 'user_id' => (string) $user->getId(), 'reload_id' => (string) $rows[0]['BID']],
            ],
            $invoice[0]['params'],
        );
        self::assertSame($key.'-invoice', $invoice[0]['key']);

        $line = $this->gateway->callsOf('addItem');
        self::assertCount(1, $line);
        self::assertSame(
            ['customer' => 'cus_test_saved_card', 'invoice' => $rows[0]['BSTRIPE_INVOICE_ID'], 'amount' => 1000, 'currency' => 'eur', 'tax_behavior' => 'exclusive', 'description' => 'Synaplan usage reload'],
            $line[0]['params'],
        );
        self::assertSame($key.'-item', $line[0]['key']);
        self::assertSame($key.'-finalize', $this->gateway->callsOf('finalize')[0]['key']);

        $charge = $this->gateway->callsOf('pay');
        self::assertCount(1, $charge);
        self::assertSame(['invoice' => $rows[0]['BSTRIPE_INVOICE_ID'], 'payment_method' => FakeReloadChargeGateway::METHOD_ID, 'off_session' => false], $charge[0]['params'], 'the person is present');
        self::assertStringStartsWith($key.'-pay-', (string) $charge[0]['key']);
        self::assertSame(['customer' => 'cus_test_saved_card', 'subscription' => 'sub_test_reload_hand'], $this->gateway->callsOf('savedMethod')[0]['params']);
        self::assertSame([], $this->gateway->callsOf('createCustomer'), 'the account has its customer');
        self::assertSame(self::RUNNING, $this->storedDetails($user)['subscription'], 'a reload does not touch the subscription');
    }

    public function testWithoutASavedMethodThePersonPaysOnThePageOfTheInvoice(): void
    {
        $user = $this->subscriber('cus_test_nomethod');

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $invoiceId = (string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID'];
        $page = 'https://invoice.example.test/'.rawurlencode($invoiceId);
        self::assertSame(['state' => 'action_required', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => null, 'hosted_invoice_url' => $page, 'error_code' => null], $this->json());
        self::assertSame('action_required', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame([], $this->gateway->callsOf('pay'), 'nothing was charged');
        self::assertCount(1, $this->gateway->callsOf('finalize'), 'the invoice is finalized, so it has a page');
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);

        // The person pays on the page; Stripe reports it.
        $this->reportPaid($user, $this->gateway->payOnItsPage($invoiceId));

        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testAnAccountThatNeverPaidGetsItsCustomerOnceAndPaysOnThePage(): void
    {
        // A sign-up code gave the level: no subscription, no Stripe customer.
        $user = $this->reloadAccount('EDU', ['reload' => ['amount_eur' => 20]]);
        $this->authenticateClient($this->client, $user);

        $this->post(self::NOW_URL, ['amount_eur' => 20]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('action_required', $this->json()['state']);
        $created = $this->gateway->callsOf('createCustomer');
        self::assertCount(1, $created);
        self::assertSame(['email' => $user->getMail(), 'metadata' => ['user_id' => (string) $user->getId()]], $created[0]['params']);
        $customer = $this->storedDetails($user)['stripe_customer_id'] ?? null;
        self::assertIsString($customer);
        self::assertStringStartsWith('cus_fake_', $customer);
        self::assertSame(['reload' => ['amount_eur' => 20], 'stripe_customer_id' => $customer], $this->storedDetails($user), 'the id was stored as one key');
        self::assertSame($customer, $this->gateway->callsOf('createInvoice')[0]['params']['customer']);
        self::assertSame(2000, $this->gateway->callsOf('addItem')[0]['params']['amount']);
        self::assertSame([], $this->gateway->callsOf('savedMethod'), 'without a running subscription no saved card is looked for');
        self::assertSame([], $this->gateway->callsOf('pay'));

        // The first reload is paid on its page. The second one uses the same customer.
        $this->reportPaid($user, $this->gateway->payOnItsPage((string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID']), 2000);
        $this->post(self::NOW_URL, ['amount_eur' => 20]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->gateway->callsOf('createCustomer'), 'the customer is created once');
        self::assertSame($customer, $this->gateway->callsOf('createInvoice')[1]['params']['customer']);
        self::assertCount(2, $this->reloadRows($user));
        self::assertSame('20.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'only the paid one is credit');
    }

    public function testAnAccountAnAppStoreBillsIsRefusedBeforeAnythingIsSent(): void
    {
        $user = $this->reloadAccount('EDU', ['subscription' => ['source' => 'apple', 'status' => 'active', 'original_transaction_id' => 'tx_test_reload']]);
        $this->authenticateClient($this->client, $user);

        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('PAYER_NOT_STRIPE', $this->json()['code']);

        $this->post(self::RETRY_URL, ['amount_eur' => 10]);
        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('PAYER_NOT_STRIPE', $this->json()['code']);

        self::assertSame([], $this->gateway->calls, 'the payment provider was never asked');
        self::assertSame([], $this->reloadRows($user));
        self::assertArrayNotHasKey('stripe_customer_id', $this->storedDetails($user), 'no Stripe customer was made for it');
    }

    /** A reload charges the person: an administrator acting as them cannot start or retry one. */
    public function testAnAdministratorActingAsThePersonChargesNothing(): void
    {
        $user = $this->subscriber('cus_test_acted_for');
        $administrator = $this->reloadAccount('ADMIN', []);
        $this->client->getCookieJar()->set(new Cookie(
            TokenService::ACCESS_COOKIE,
            static::getContainer()->get(TokenService::class)->generateAccessToken($user, (int) $administrator->getId()),
            (string) (time() + TokenService::ACCESS_TOKEN_TTL),
            '/',
            'localhost',
        ));

        foreach ([self::NOW_URL, self::RETRY_URL] as $url) {
            $this->post($url, ['amount_eur' => 10]);
            self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), $url);
            self::assertSame(ReloadController::IMPERSONATION, $this->json()['code'] ?? null, $url);
        }

        self::assertSame([], $this->gateway->calls, 'the payment provider was never asked');
        self::assertSame([], $this->reloadRows($user));
    }

    public function testAPaidInvoiceSeenByTheRetryAndReportedTwiceIsOneCredit(): void
    {
        $user = $this->subscriber('cus_test_nomethod_twice');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $paid = $this->gateway->payOnItsPage((string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID']);

        // The person comes back before Stripe's event does.
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'paid', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => 10, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());

        $this->reportPaid($user, $paid);
        $this->reportPaid($user, $paid, event: 'invoice.payment_succeeded');

        self::assertCount(1, $this->reloadRows($user));
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        self::assertSame([], $this->gateway->callsOf('pay'), 'nobody charged a card');
    }

    public function testAPaidInvoiceReportedTwiceAndThenSeenByTheAppIsOneCredit(): void
    {
        $user = $this->subscriber('cus_test_nomethod_hook_first');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $started = $this->json();
        $paid = $this->gateway->payOnItsPage((string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID']);

        $this->reportPaid($user, $paid);
        $this->reportPaid($user, $paid, event: 'invoice.payment_succeeded');
        // What the answer to a charge and a retry both call.
        self::assertTrue(static::getContainer()->get(ReloadCredit::class)->settle($paid), 'the reload is paid by this invoice');

        self::assertCount(1, $this->reloadRows($user));
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);

        // The person clicks "I have paid". The app asks about the reload it started, which Stripe's event has credited by now.
        $this->post(self::RETRY_URL, ['amount_eur' => $started['amount_eur'], 'reload_id' => $started['reload_id']]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'a person who paid is told so, whoever booked the payment');
        self::assertSame(['state' => 'paid', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => 10, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());
        self::assertSame([], $this->gateway->callsOf('pay'), 'and nothing is charged for a reload that is paid');
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        self::assertCount(1, $this->reloadRows($user));
    }

    public function testOnlyAnAccountWithoutAReloadToAskAboutIsToldThatNothingIsOpen(): void
    {
        $user = $this->subscriber('cus_test_nothing_open');
        $other = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_decline_other', 'subscription' => self::RUNNING]);
        $theirs = $this->reloads()->open((int) $other->getId(), '10.00', ReloadTrigger::Manual, time() - 3600);

        foreach ([['amount_eur' => 10], ['amount_eur' => 10, 'reload_id' => $theirs], ['amount_eur' => 10, 'reload_id' => 2_000_000_000]] as $body) {
            $this->post(self::RETRY_URL, $body);

            self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
            self::assertSame('NO_OPEN_RELOAD', $this->json()['code']);
        }
        self::assertSame([], $this->gateway->calls);
        self::assertSame('pending', $this->reloadRows($other)[0]['BSTATUS'], 'the reload of another account is not touched');
        self::assertSame([], $this->reloadRows($user));
    }

    public function testARetryAboutAReloadThatWasGivenUpSaysSoAndChargesNothing(): void
    {
        $user = $this->subscriber('cus_test_decline_asked_late');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $reloadId = $this->reloadIdOf($user);
        $this->reloads()->markVoid($reloadId, time());
        $this->gateway->useCard('cus_test_decline_asked_late', FakeReloadChargeGateway::CARD_PAYS);

        $this->post(self::RETRY_URL, ['amount_eur' => 10, 'reload_id' => $reloadId]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'none', 'reload_id' => $reloadId, 'amount_eur' => 10, 'credit_eur' => null, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());
        self::assertCount(1, $this->gateway->callsOf('pay'), 'only the declined charge of the first click');
    }

    public function testARetryChargesTheAmountTheReloadWasStartedWithAndTheClickHasToNameIt(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_decline_thirty', 'subscription' => self::RUNNING, 'reload' => ['amount_eur' => 30]]);
        $this->authenticateClient($this->client, $user);
        $this->post(self::NOW_URL, ['amount_eur' => 30]);
        self::assertSame('failed', $this->json()['state']);

        // The person lowers their amount. The reload that is open stays the one of 30 euros.
        $this->client->request('PUT', '/api/v1/subscription/reload', server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount_eur":10}');
        $shown = $this->json();
        self::assertSame(10, $shown['amount_eur']);
        self::assertSame('failed', $shown['state']);
        self::assertSame(30, $shown['reload_amount_eur'], 'what the retry button names');
        self::assertSame($this->reloadIdOf($user), $shown['reload_id']);

        $this->gateway->useCard('cus_test_decline_thirty', FakeReloadChargeGateway::CARD_PAYS);
        $this->post(self::RETRY_URL, ['amount_eur' => 10, 'reload_id' => $shown['reload_id']]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_AMOUNT_CHANGED', $this->json()['code']);
        self::assertCount(1, $this->gateway->callsOf('pay'), 'a click that names another amount charges nothing');
        self::assertSame('failed', $this->reloadRows($user)[0]['BSTATUS']);

        $this->post(self::RETRY_URL, ['amount_eur' => 30, 'reload_id' => $shown['reload_id']]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('paid', $this->json()['state']);
        self::assertSame(30, $this->json()['credit_eur']);
        self::assertSame('30.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testARetryWithoutTheAmountOrWithAnIdThatIsNoNumberIsRefused(): void
    {
        $user = $this->subscriber('cus_test_decline_bodies');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        foreach ([[], ['amount_eur' => '10'], ['amount_eur' => 10.5], ['reload_id' => $this->reloadIdOf($user)], ['amount_eur' => 10, 'reload_id' => 'latest']] as $body) {
            $this->post(self::RETRY_URL, $body);
            self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        }

        self::assertCount(1, $this->gateway->callsOf('pay'), 'nothing was charged again');
    }

    public function testADeclinedCardIsNotTriedAgainUntilThePersonRetries(): void
    {
        $user = $this->subscriber('cus_test_decline');

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $row = $this->reloadRows($user)[0];
        $invoiceId = (string) $row['BSTRIPE_INVOICE_ID'];
        self::assertSame(
            ['state' => 'failed', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => null, 'hosted_invoice_url' => 'https://invoice.example.test/'.rawurlencode($invoiceId), 'error_code' => 'card_declined'],
            $this->json(),
        );
        self::assertSame('failed', $row['BSTATUS']);
        self::assertSame('card_declined', $row['BERROR_CODE']);
        self::assertSame('1', (string) $row['BOPEN']);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'a declined card is no credit');
        self::assertCount(1, $this->gateway->callsOf('pay'), 'one attempt and no more');
        self::assertSame([], $this->gateway->callsOf('discard'), 'the invoice is left open');
        self::assertTrue($this->gateway->invoice($invoiceId)->isOpen());
        self::assertFalse($this->gateway->callsOf('createInvoice')[0]['params']['auto_advance'], 'Stripe does not collect it either');

        // The person puts another card on the subscription and asks again.
        $this->gateway->useCard('cus_test_decline', FakeReloadChargeGateway::CARD_PAYS);
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'paid', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => 10, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());
        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertSame($invoiceId, $rows[0]['BSTRIPE_INVOICE_ID'], 'the same invoice was paid');
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        self::assertCount(1, $this->gateway->callsOf('createInvoice'), 'a retry makes no second invoice');
        $charges = $this->gateway->callsOf('pay');
        self::assertCount(2, $charges);
        self::assertNotSame($charges[0]['key'], $charges[1]['key'], 'a new attempt is a new request to Stripe');
        self::assertFalse($charges[1]['params']['off_session']);
    }

    /**
     * The two states a person retries from: a declined card, and a payment
     * the bank wanted confirmed.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function statesARetryStartsFrom(): iterable
    {
        yield 'declined' => ['cus_test_decline_then_processing', 'failed'];
        yield 'waiting for the person' => ['cus_test_confirm_then_processing', 'action_required'];
    }

    /**
     * A reload ends in one known state, and the person can always act
     * again. A retry that Stripe accepts and settles later makes the reload
     * pending again, without the old error. So Stripe's report that this
     * payment failed shows on the reload, and the next retry is a new
     * attempt, not the stored answer of the one that failed.
     */
    #[DataProvider('statesARetryStartsFrom')]
    public function testARetryThatStripeAcceptedAndThatFailedLaterShowsTheFailureAndCanBeRetried(string $customer, string $before): void
    {
        $user = $this->subscriber($customer);
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame($before, $this->reloadRows($user)[0]['BSTATUS']);

        // The person puts another card on the subscription, whose payment settles later.
        $this->gateway->useCard($customer, FakeReloadChargeGateway::CARD_PROCESSING);
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $row = $this->reloadRows($user)[0];
        self::assertSame('pending', $row['BSTATUS'], 'the accepted retry is the attempt that runs now');
        self::assertNull($row['BERROR_CODE'], 'no reason of the earlier attempt is left');
        self::assertSame('pending', $this->json()['state'] ?? null);

        // Stripe reports that this payment failed.
        $this->postStripeEvent($this->client, 'invoice.payment_failed', $this->reloadInvoiceObject((string) $row['BSTRIPE_INVOICE_ID'], $user, (int) $row['BID'], 'open'));
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $row = $this->reloadRows($user)[0];
        self::assertSame('failed', $row['BSTATUS'], 'the reload shows the failure');
        self::assertSame(ReloadInvoiceHandler::PAYMENT_FAILED, $row['BERROR_CODE']);

        // The person retries with a card that pays.
        $this->gateway->useCard($customer, FakeReloadChargeGateway::CARD_PAYS);
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame('paid', $this->json()['state'] ?? null);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        $keys = array_column($this->gateway->callsOf('pay'), 'key');
        self::assertCount(3, $keys);
        self::assertCount(3, array_unique($keys), 'every attempt was sent under a key of its own');
    }

    /**
     * Stripe's report about a retry can arrive before its answer to the
     * charge: a failed payment, or a bank that wants the payment confirmed.
     * Each from both states a person retries from.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function reportsBeforeTheAnswer(): iterable
    {
        foreach (self::statesARetryStartsFrom() as $from => [$customer, $before]) {
            yield $from.', the payment failed' => [$customer, $before, 'invoice.payment_failed'];
            yield $from.', the bank asks the person' => [$customer, $before, 'invoice.payment_action_required'];
        }
    }

    /**
     * A retry is pending before its charge is sent, so Stripe's report about
     * it moves the reload even when it arrives before the answer. The answer
     * that the payment is accepted and not settled yet then leaves the
     * reload where the report put it, and the dialog shows the person the
     * next step.
     */
    #[DataProvider('reportsBeforeTheAnswer')]
    public function testAReportThatArrivesBeforeTheAnswerToARetryIsKept(string $customer, string $before, string $event): void
    {
        $user = $this->subscriber($customer);
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $row = $this->reloadRows($user)[0];
        self::assertSame($before, $row['BSTATUS']);
        $invoice = $this->reloadInvoiceObject((string) $row['BSTRIPE_INVOICE_ID'], $user, (int) $row['BID'], 'open');

        $this->gateway->useCard($customer, FakeReloadChargeGateway::CARD_PROCESSING);
        // Stripe has charged the card and sends its report before the charge's answer is read.
        $this->provider->after['pay'] = static function () use ($event, $invoice): void {
            self::assertTrue(static::getContainer()->get(ReloadInvoiceHandler::class)->handle($event, StripeObject::constructFrom($invoice)));
        };
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $expected = 'invoice.payment_failed' === $event ? 'failed' : 'action_required';
        $row = $this->reloadRows($user)[0];
        self::assertSame($expected, $row['BSTATUS'], 'the reload keeps what Stripe reported');
        self::assertSame('failed' === $expected ? ReloadInvoiceHandler::PAYMENT_FAILED : null, $row['BERROR_CODE']);
        self::assertSame($expected, $this->json()['state'] ?? null, 'the dialog shows the next step');
        self::assertNotNull($this->json()['hosted_invoice_url'] ?? null);
        self::assertCount(2, $this->gateway->callsOf('pay'));
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    /**
     * A retry that Stripe answers with an error of its own never ran. The
     * reload goes back to where it stood, with its reason, and is not shown
     * as a payment in progress. The next retry is a new request.
     */
    public function testARetryTheProviderRefusesLeavesTheReloadWhereItStood(): void
    {
        $user = $this->subscriber('cus_test_decline_refused_retry');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('failed', $this->json()['state']);

        $this->gateway->refusedAt = 'pay';
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_GATEWAY_UNAVAILABLE', $this->json()['code']);
        $row = $this->reloadRows($user)[0];
        self::assertSame('failed', $row['BSTATUS']);
        self::assertSame('card_declined', $row['BERROR_CODE']);

        $this->gateway->refusedAt = null;
        $this->gateway->useCard('cus_test_decline_refused_retry', FakeReloadChargeGateway::CARD_PAYS);
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame('paid', $this->json()['state']);
        $keys = array_column($this->gateway->callsOf('pay'), 'key');
        self::assertCount(3, $keys);
        self::assertCount(3, array_unique($keys), 'Stripe would answer the refused key with its error');
        self::assertSame(1, $this->gateway->payments());
    }

    public function testACardTheBankWantsConfirmedSendsThePersonToThePageOfTheInvoice(): void
    {
        $user = $this->subscriber('cus_test_confirm');

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $invoiceId = (string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID'];
        self::assertSame(
            ['state' => 'action_required', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => null, 'hosted_invoice_url' => 'https://invoice.example.test/'.rawurlencode($invoiceId), 'error_code' => null],
            $this->json(),
        );
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);

        // Stripe reports the failed attempt too; the reload keeps waiting for the person.
        $open = $this->gateway->invoice($invoiceId);
        $this->postStripeEvent($this->client, 'invoice.payment_failed', $this->reloadInvoiceObject($invoiceId, $user, (int) $open->reloadId, 'open'));
        self::assertSame('action_required', $this->reloadRows($user)[0]['BSTATUS']);

        $this->reportPaid($user, $this->gateway->payOnItsPage($invoiceId));

        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testASecondReloadIsRefusedWhileOneIsOpen(): void
    {
        $user = $this->subscriber('cus_test_decline_open');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('failed', $this->json()['state']);

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_ALREADY_OPEN', $this->json()['code']);
        self::assertCount(1, $this->reloadRows($user));
        self::assertCount(1, $this->gateway->callsOf('createInvoice'), 'no second invoice');
        self::assertCount(1, $this->gateway->callsOf('pay'), 'and no second charge');
    }

    public function testAReloadByHandDoesNotCountAgainstTheMonthlyCap(): void
    {
        $user = $this->subscriber('cus_test_many');

        // The cap of automatic reloads is five a month.
        for ($i = 0; $i < 6; ++$i) {
            $this->post(self::NOW_URL, ['amount_eur' => 10]);
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
            self::assertSame('paid', $this->json()['state']);
        }

        self::assertSame('60.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        $this->client->request('GET', '/api/v1/subscription/reload');
        self::assertSame(5, $this->json()['cap']);
        self::assertSame(0, $this->json()['reloads_this_period'], 'none of them is an automatic reload');
    }

    public function testTheClickChargesTheAmountThePersonSawOrNothing(): void
    {
        $user = $this->subscriber('cus_test_amount');

        $this->post(self::NOW_URL, ['amount_eur' => 500]);
        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_AMOUNT_CHANGED', $this->json()['code']);

        foreach ([[], ['amount_eur' => '10'], ['amount_eur' => 10.5], ['amount_eur' => null]] as $body) {
            $this->post(self::NOW_URL, $body);
            self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        }

        self::assertSame([], $this->gateway->calls);
        self::assertSame([], $this->reloadRows($user));
    }

    public function testWhenStripeDoesNotAnswerBeforeTheChargeTheReloadIsGivenUp(): void
    {
        $user = $this->subscriber('cus_test_outage');
        $this->gateway->unavailableAt = 'finalize';

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_GATEWAY_UNAVAILABLE', $this->json()['code']);
        $row = $this->reloadRows($user)[0];
        self::assertSame('void', $row['BSTATUS']);
        self::assertNull($row['BOPEN'], 'the slot is free for the next click');
        self::assertCount(1, $this->gateway->callsOf('discard'), 'the invoice was taken back');
        self::assertSame([], $this->gateway->callsOf('pay'));

        // The next click starts over, with a new reload and new keys.
        $this->gateway->unavailableAt = null;
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('paid', $this->json()['state']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testWhenStripeDoesNotAnswerTheChargeTheReloadStaysOpenUntilItIsKnown(): void
    {
        $user = $this->subscriber('cus_test_lost_answer');
        $this->gateway->unavailableAt = 'pay';

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $this->client->getResponse()->getStatusCode());
        $row = $this->reloadRows($user)[0];
        self::assertSame('pending', $row['BSTATUS'], 'the charge may have gone through');
        self::assertSame('1', (string) $row['BOPEN']);
        self::assertSame([], $this->gateway->callsOf('discard'), 'the invoice is kept');
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'nothing is credited on a guess');

        // It did go through: the retry finds the invoice paid and charges nothing.
        $this->gateway->unavailableAt = null;
        $this->gateway->payOnItsPage((string) $row['BSTRIPE_INVOICE_ID']);
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame('paid', $this->json()['state']);
        self::assertCount(1, $this->gateway->callsOf('pay'), 'no second charge');
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testARetryGivesAReloadUpWhoseInvoiceWasVoided(): void
    {
        $user = $this->subscriber('cus_test_decline_voided');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $this->gateway->void((string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID']);

        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'none', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => null, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertCount(1, $this->gateway->callsOf('pay'), 'a voided invoice is not charged');
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testARetryVoidsAnInvoiceThatWasWrittenOffBeforeItGivesTheReloadUp(): void
    {
        $user = $this->subscriber('cus_test_confirm_written_off');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('action_required', $this->json()['state']);
        $invoiceId = (string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID'];
        // Written off at the provider: nothing charges it any more, but its page still takes a payment.
        $this->gateway->writeOff($invoiceId);

        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('none', $this->json()['state']);
        self::assertSame(ReloadInvoice::STATUS_VOID, $this->gateway->invoice($invoiceId)->status, 'nobody can pay any more for a reload that was given up');
        $row = $this->reloadRows($user)[0];
        self::assertSame('void', $row['BSTATUS']);
        self::assertNull($row['BOPEN']);
        self::assertCount(1, $this->gateway->callsOf('pay'), 'only the charge of the first click: an invoice that was written off is not charged');
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testAnInvoiceThatIsPaidWhenItIsFinalizedIsCreditedAndNotCharged(): void
    {
        // The customer's balance at the provider covers the invoice.
        $user = $this->subscriber('cus_test_balance');
        $this->gateway->paidAtFinalize = true;

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'paid', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => 10, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());
        self::assertSame([], $this->gateway->callsOf('pay'), 'a paid invoice is not charged');
        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testAnInvoiceThatIsPaidWhenItIsFinalizedDoesNotSendAPersonWithoutACardToItsPage(): void
    {
        $user = $this->subscriber('cus_test_nomethod_balance');
        $this->gateway->paidAtFinalize = true;

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame('paid', $this->json()['state'], 'not action_required with a link to a paid invoice');
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testAReloadWhoseInvoiceIsPaidWithoutAnAmountEndsAndFreesTheSlot(): void
    {
        $user = $this->subscriber('cus_test_nomethod_discount');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $invoiceId = (string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID'];
        // A discount of the customer covers the line, so the provider reads the invoice as paid with a total of zero.
        $this->gateway->discountAway($invoiceId);
        $this->gateway->payOnItsPage($invoiceId);

        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'none', 'reload_id' => $this->reloadIdOf($user), 'amount_eur' => 10, 'credit_eur' => null, 'hosted_invoice_url' => null, 'error_code' => 'paid_not_credited'], $this->json());
        $row = $this->reloadRows($user)[0];
        self::assertSame('void', $row['BSTATUS']);
        self::assertSame('paid_not_credited', $row['BERROR_CODE']);
        self::assertNull($row['BOPEN']);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);

        // The slot is free: the next click is a new reload and not RELOAD_ALREADY_OPEN.
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertCount(2, $this->reloadRows($user));
    }

    public function testAReloadWhoseOwnPaidInvoiceNamesNoReloadEndsWithoutCredit(): void
    {
        $user = $this->subscriber('cus_test_nomethod_edited');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $this->gateway->payOnItsPage((string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID']);
        // Somebody took the metadata off the invoice at the provider: it does not say any more that it is a reload.
        $this->provider->readAs = static fn (ReloadInvoice $read): ReloadInvoice => new ReloadInvoice($read->id, $read->status, $read->currency, $read->netCents, null, null, $read->hostedUrl);

        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('none', $this->json()['state']);
        self::assertSame('paid_not_credited', $this->json()['error_code']);
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'an invoice that does not name the reload is never credit');
    }

    public function testAReloadWhoseInvoiceTheProviderNoLongerKnowsIsGivenUp(): void
    {
        $user = $this->subscriber('cus_test_decline_gone');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('failed', $this->json()['state']);
        $this->gateway->forget((string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID']);

        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'not a 502 for ever');
        self::assertSame('none', $this->json()['state']);
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertNull($this->reloadRows($user)[0]['BOPEN']);
        self::assertCount(1, $this->gateway->callsOf('pay'), 'nothing was charged for an invoice that is gone');

        $this->gateway->useCard('cus_test_decline_gone', FakeReloadChargeGateway::CARD_PAYS);
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('paid', $this->json()['state'], 'the next click starts a new reload');
    }

    public function testAnAccountWhoseSubscriptionIsUnpaidPaysOnThePageAndItsCardIsNotCharged(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_past_due', 'subscription' => [...self::RUNNING, 'status' => 'past_due']]);
        $this->authenticateClient($this->client, $user);

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('action_required', $this->json()['state']);
        self::assertSame([], $this->gateway->callsOf('savedMethod'), 'the card that just failed is not looked for');
        self::assertSame([], $this->gateway->callsOf('pay'));
        self::assertSame([], $this->gateway->callsOf('createCustomer'), 'the account keeps its customer');
        self::assertSame('cus_test_past_due', $this->gateway->callsOf('createInvoice')[0]['params']['customer']);
    }

    /** An account on EDU with a running Stripe subscription, signed in. */
    private function subscriber(string $customerId): User
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => $customerId, 'subscription' => self::RUNNING]);
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    /** The id of the reload $user started last. */
    private function reloadIdOf(User $user): int
    {
        $rows = $this->reloadRows($user);

        return (int) $rows[array_key_last($rows)]['BID'];
    }

    /** Posts Stripe's event for a paid reload invoice of $netCents excluding tax. */
    private function reportPaid(User $user, ReloadInvoice $invoice, int $netCents = 1000, string $event = 'invoice.paid'): void
    {
        $this->postStripeEvent($this->client, $event, $this->reloadInvoiceObject($invoice->id, $user, (int) $invoice->reloadId, 'paid', ['total' => $netCents, 'total_excluding_tax' => $netCents]));
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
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
