<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Tests\Support\HookedReloadGateway;
use App\Tests\Support\ReloadScene;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the billing page does besides reloading: it ends a reload the
 * person does not want to pay (`POST …/reload/cancel`), lists the reloads
 * they had (`GET …/reload/history`), opens the invoice of one
 * (`POST …/reload/invoice`), and names the saved card
 * (`GET …/reload/card`).
 *
 * The payment provider is {@see FakeReloadChargeGateway}, one instance for
 * the whole test. Every route acts on the signed-in account only; what
 * another account sends for a reload that is not its own is checked here.
 */
final class ReloadEndAndRecordsTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ReloadScene;

    private const URL = '/api/v1/subscription/reload';

    private const RUNNING = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload_records', 'status' => 'active', 'plan' => 'EDU'];

    private KernelBrowser $client;
    private FakeReloadChargeGateway $gateway;
    private HookedReloadGateway $hooked;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        // One kernel for every request of a test, so the provider below keeps its invoices.
        $this->client->disableReboot();
        $this->gateway = new FakeReloadChargeGateway();
        // The hooks let a test act between two calls of one request. Without a hook every call passes through.
        $this->hooked = new HookedReloadGateway($this->gateway);
        static::getContainer()->set(ReloadChargeGateway::class, $this->hooked);
    }

    protected function tearDown(): void
    {
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testAReloadThatFailedIsEndedAndItsInvoiceTakenBack(): void
    {
        $user = $this->subscriber('cus_test_end_decline');
        $this->post('/now', ['amount_eur' => 10]);
        self::assertSame('failed', $this->json()['state'] ?? null);
        $reloadId = $this->reloadIdOf($user);

        $this->post('/cancel', ['reload_id' => $reloadId]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['state' => 'none', 'reload_id' => $reloadId, 'amount_eur' => 10, 'credit_eur' => null, 'hosted_invoice_url' => null, 'error_code' => null], $this->json());
        $row = $this->reloadRows($user)[0];
        self::assertSame(['void', null], [$row['BSTATUS'], $row['BOPEN']]);
        self::assertCount(1, $this->gateway->callsOf('discard'), 'nobody can pay for a reload that is closed');
        self::assertCount(1, $this->gateway->callsOf('pay'), 'ending charges nothing');

        // The account is free for a new reload.
        $this->gateway->useCard('cus_test_end_decline', FakeReloadChargeGateway::CARD_PAYS);
        $this->post('/now', ['amount_eur' => 10]);
        self::assertSame('paid', $this->json()['state'] ?? null);
    }

    public function testWithoutAnIdTheOpenReloadIsEnded(): void
    {
        $user = $this->subscriber('cus_test_end_nomethod');
        $this->post('/now', ['amount_eur' => 10]);
        self::assertSame('action_required', $this->json()['state'] ?? null);

        $this->post('/cancel');

        self::assertSame('none', $this->json()['state'] ?? null);
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
    }

    /**
     * The person took a charge back while their budget is low. Left on, the
     * automatic reload would charge the same card again a moment later,
     * without them.
     */
    public function testEndingAReloadSwitchesTheAutomaticReloadOffWithItsConsent(): void
    {
        $agreed = ['amount_eur' => 10, 'auto' => true, 'trigger_eur' => 1, 'max_per_period' => 5, 'consent_at' => 1_798_300_800, 'consent_source' => 'plan_page', 'consent_subscription_id' => self::RUNNING['stripe_subscription_id']];
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_end_decline', 'subscription' => self::RUNNING, 'reload' => $agreed]);
        $this->authenticateClient($this->client, $user);
        $this->post('/now', ['amount_eur' => 10]);
        self::assertSame('failed', $this->json()['state'] ?? null);

        $this->post('/cancel');

        self::assertSame('none', $this->json()['state'] ?? null);
        self::assertSame(['amount_eur' => 10, 'auto' => false, 'trigger_eur' => 1, 'max_per_period' => 5], $this->storedReloadOf($user), 'the numbers stay, the switch and the consent are gone');
        $this->client->request('GET', self::URL);
        self::assertFalse($this->json()['auto'] ?? null);
        self::assertNull($this->json()['consent_at'] ?? null);
    }

    public function testAReloadThatWasPaidAfterAllLeavesTheAutomaticReloadOn(): void
    {
        $agreed = ['amount_eur' => 10, 'auto' => true, 'trigger_eur' => 1, 'max_per_period' => 5, 'consent_at' => 1_798_300_800, 'consent_source' => 'plan_page', 'consent_subscription_id' => self::RUNNING['stripe_subscription_id']];
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_end_confirm', 'subscription' => self::RUNNING, 'reload' => $agreed]);
        $this->authenticateClient($this->client, $user);
        $this->post('/now', ['amount_eur' => 10]);
        self::assertSame('action_required', $this->json()['state'] ?? null);
        $this->gateway->payOnItsPage((string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID']);

        $this->post('/cancel');

        self::assertSame('paid', $this->json()['state'] ?? null);
        self::assertTrue($this->storedReloadOf($user)['auto'] ?? null, 'nothing was ended, so nothing is switched off');
    }

    public function testAReloadWhoseInvoiceWasPaidOnItsPageIsCreditedInstead(): void
    {
        $user = $this->subscriber('cus_test_end_confirm');
        $this->post('/now', ['amount_eur' => 10]);
        self::assertSame('action_required', $this->json()['state'] ?? null);
        $this->gateway->payOnItsPage((string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID']);

        $this->post('/cancel', ['reload_id' => $this->reloadIdOf($user)]);

        self::assertSame('paid', $this->json()['state'] ?? null, 'the money arrived, so it is credit');
        self::assertSame(10.0, (float) ($this->json()['credit_eur'] ?? 0));
        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame([], $this->gateway->callsOf('discard'));
    }

    public function testAReloadThatIsPaidWhileItIsEndedIsCreditedToo(): void
    {
        $user = $this->subscriber('cus_test_end_race_confirm');
        $this->post('/now', ['amount_eur' => 10]);
        self::assertSame('action_required', $this->json()['state'] ?? null);
        $invoiceId = (string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID'];

        // The person pays on the page of the invoice after it was read and before it is taken back.
        $this->hooked->before['discard'] = function () use ($invoiceId): void {
            $this->gateway->payOnItsPage($invoiceId);
        };

        $this->post('/cancel', ['reload_id' => $this->reloadIdOf($user)]);

        self::assertSame('paid', $this->json()['state'] ?? null, 'a paid invoice is not taken back, so its money is credit');
        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS']);
    }

    public function testSwitchingTheAutomaticReloadOnWithALowBudgetReloadsWithoutWaitingForUsage(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $rows = [['BILLING', 'AUTO_RELOAD', 'true'], ['SYSTEM_FLAGS', 'COST_BUDGET_GATE_ENABLED', 'true'], ['BILLING', 'MARKUP_PERCENT', '0']];
        $before = [];
        foreach ($rows as [$group, $setting, $value]) {
            $before[] = $connection->fetchOne('SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [$group, $setting]);
            $connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [$group, $setting]);
            $connection->executeStatement('INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)', [$group, $setting, $value]);
        }

        try {
            $user = $this->subscriber('cus_test_consent_low');
            // The whole budget of the plan is used up: no turn runs, so no usage row would ask.
            $connection->executeStatement(
                "INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
                 VALUES (?, ?, 'MESSAGES', 'test', 'test-model', 10, 5, 5, 0, 0, 0, '500.00', 1, 'success', '', '{}')",
                [(int) $user->getId(), time()],
            );

            $this->client->request('PUT', self::URL, server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount_eur":20,"auto":true}');

            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
            $reloads = $this->reloadRows($user);
            self::assertCount(1, $reloads);
            self::assertSame(['paid', 'auto', '20.00'], [$reloads[0]['BSTATUS'], $reloads[0]['BTRIGGER'], $reloads[0]['BAMOUNT']]);
        } finally {
            foreach ($rows as $index => [$group, $setting]) {
                $connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [$group, $setting]);
                if (false !== $before[$index]) {
                    $connection->executeStatement('INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)', [$group, $setting, (string) $before[$index]]);
                }
            }
            if (isset($user)) {
                $connection->executeStatement('DELETE FROM BUSELOG WHERE BUSERID = ?', [(int) $user->getId()]);
            }
        }
    }

    public function testInsideTheMobileAppNobodyAgreesToACharge(): void
    {
        $user = $this->subscriber('cus_test_consent_app');
        $app = ['CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => 'Synaplan Mobile V2.4'];

        foreach (['{"auto":true}', '{"amount_eur":20}', '{"amount_eur":20,"auto":true}'] as $body) {
            $this->client->request('PUT', self::URL, server: $app, content: $body);
            self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), $body);
            self::assertSame('NATIVE_CHANNEL_REQUIRES_IAP', $this->json()['code'] ?? null);
        }
        self::assertArrayNotHasKey('reload', $this->storedDetails($user), 'nothing was stored');

        // Switching it off is no charge, so the app may do that.
        $this->client->request('PUT', self::URL, server: $app, content: '{"auto":false}');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testAReloadWhosePaymentIsStillSettlingIsNotEnded(): void
    {
        $user = $this->subscriber('cus_test_end_processing');
        $this->gateway->useCard('cus_test_end_processing', FakeReloadChargeGateway::CARD_PROCESSING);
        $this->post('/now', ['amount_eur' => 10]);
        self::assertSame('pending', $this->json()['state'] ?? null);

        $this->post('/cancel', ['reload_id' => $this->reloadIdOf($user)]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_IN_PROGRESS', $this->json()['code'] ?? null);
        self::assertSame('pending', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame([], $this->gateway->callsOf('discard'));
    }

    public function testWhenTheProviderDoesNotAnswerTheReloadStaysOpen(): void
    {
        $user = $this->subscriber('cus_test_end_decline_outage');
        $this->post('/now', ['amount_eur' => 10]);
        $this->gateway->unavailableAt = 'invoice';

        $this->post('/cancel');

        self::assertSame(Response::HTTP_BAD_GATEWAY, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_GATEWAY_UNAVAILABLE', $this->json()['code'] ?? null);
        self::assertSame('failed', $this->reloadRows($user)[0]['BSTATUS'], 'an invoice that might still be paid keeps its reload');
    }

    public function testNobodyEndsOrOpensTheReloadOfAnotherAccount(): void
    {
        $owner = $this->subscriber('cus_test_end_decline_owner');
        $this->post('/now', ['amount_eur' => 10]);
        $reloadId = $this->reloadIdOf($owner);

        // Another person, signed in, names the owner's reload.
        $this->subscriber('cus_test_end_other');
        $this->post('/cancel', ['reload_id' => $reloadId]);
        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('NO_OPEN_RELOAD', $this->json()['code'] ?? null);

        $this->post('/invoice', ['reload_id' => $reloadId]);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_INVOICE_NOT_FOUND', $this->json()['code'] ?? null);

        $this->client->request('GET', self::URL.'/history');
        self::assertSame(['reloads' => []], $this->json(), 'the history is the caller\'s own');

        self::assertSame('failed', $this->reloadRows($owner)[0]['BSTATUS'], 'the owner\'s reload stands as it was');
        self::assertSame([], $this->gateway->callsOf('discard'));
    }

    public function testTheHistoryListsPaidAndOpenReloadsNewestFirst(): void
    {
        $user = $this->subscriber('cus_test_history');
        $userId = (int) $user->getId();
        $reloads = static::getContainer()->get(BillingReloadRepository::class);

        // An automatic reload that was paid, one that was given up, and one by hand that is open.
        $this->post('/now', ['amount_eur' => 10]);
        $paid = $this->reloadIdOf($user);
        $givenUp = (int) $reloads->open($userId, '10.00', ReloadTrigger::Auto, time());
        $reloads->markVoid($givenUp, time());
        $this->gateway->useCard('cus_test_history', FakeReloadChargeGateway::CARD_DECLINED);
        $this->post('/now', ['amount_eur' => 10]);
        $open = $this->reloadIdOf($user);

        $this->client->request('GET', self::URL.'/history');

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $listed = $this->json()['reloads'] ?? [];
        self::assertSame([$open, $paid], array_column($listed, 'id'), 'newest first, and nothing that was given up');
        self::assertSame(['failed', 'paid'], array_column($listed, 'state'));
        self::assertSame(['manual', 'manual'], array_column($listed, 'trigger'));
        self::assertSame([10, 10], array_map('intval', array_column($listed, 'amount_eur')));
        self::assertSame([true, true], array_column($listed, 'has_invoice'));
        self::assertNull($listed[0]['paid_at']);
        self::assertIsInt($listed[1]['paid_at']);
        self::assertSame(['id', 'created_at', 'paid_at', 'amount_eur', 'trigger', 'state', 'has_invoice'], array_keys($listed[0]));
    }

    public function testTheInvoiceOfAReloadIsAskedOfTheProviderWhenItIsOpened(): void
    {
        $user = $this->subscriber('cus_test_invoice');
        $this->post('/now', ['amount_eur' => 10]);
        $reloadId = $this->reloadIdOf($user);
        $invoiceId = (string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID'];
        $before = \count($this->gateway->callsOf('invoice'));

        $this->post('/invoice', ['reload_id' => $reloadId]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['url' => 'https://invoice.example.test/'.rawurlencode($invoiceId)], $this->json());
        self::assertCount($before + 1, $this->gateway->callsOf('invoice'), 'the page is the one the provider gives now');

        // The provider does not answer: the page stored with the reload is given.
        $this->gateway->unavailableAt = 'invoice';
        $this->post('/invoice', ['reload_id' => $reloadId]);
        self::assertSame(['url' => 'https://invoice.example.test/'.rawurlencode($invoiceId)], $this->json());
    }

    public function testTheInvoiceRouteWantsTheIdOfAReload(): void
    {
        $this->subscriber('cus_test_invoice_body');

        foreach (['{}', '{"reload_id":"7"}', '{"reload_id":null}', 'not json'] as $body) {
            $this->client->request('POST', self::URL.'/invoice', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
            self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), $body);
        }

        $this->post('/invoice', ['reload_id' => 2147483000]);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());

        $this->client->request('POST', self::URL.'/cancel', server: ['CONTENT_TYPE' => 'application/json'], content: '{"reload_id":"7"}');
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testTheSavedCardIsNamedForAnAccountStripeBills(): void
    {
        $this->subscriber('cus_test_card');

        $this->client->request('GET', self::URL.'/card');

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['card' => ['kind' => 'card', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2031], 'known' => true], $this->json());
        self::assertSame(['customer' => 'cus_test_card', 'subscription' => 'sub_test_reload_records'], $this->gateway->callsOf('savedCard')[0]['params']);
    }

    public function testAnAccountWithoutAChargeableMethodHasNoCard(): void
    {
        $this->subscriber('cus_test_card_nomethod');
        $this->client->request('GET', self::URL.'/card');
        self::assertSame(['card' => null, 'known' => true], $this->json());
    }

    public function testWithoutARunningSubscriptionTheProviderIsNotAsked(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_card_ended', 'subscription' => [...self::RUNNING, 'status' => 'canceled']]);
        $this->authenticateClient($this->client, $user);
        $asked = \count($this->gateway->callsOf('savedCard'));
        $this->client->request('GET', self::URL.'/card');
        self::assertSame(['card' => null, 'known' => true], $this->json());
        self::assertCount($asked, $this->gateway->callsOf('savedCard'));
    }

    public function testWhenTheProviderDoesNotSayTheCardIsNotKnown(): void
    {
        $this->subscriber('cus_test_card_outage');
        $this->gateway->unavailableAt = 'savedCard';

        $this->client->request('GET', self::URL.'/card');

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(['card' => null, 'known' => false], $this->json());
    }

    public function testWithoutASignInNothingIsReadOrEnded(): void
    {
        foreach ([['GET', '/history'], ['GET', '/card'], ['POST', '/invoice'], ['POST', '/cancel']] as [$method, $route]) {
            $this->client->request($method, self::URL.$route, server: ['CONTENT_TYPE' => 'application/json'], content: 'POST' === $method ? '{"reload_id":1}' : null);
            self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode(), $route);
        }
        self::assertSame([], $this->gateway->calls);
    }

    /** An EDU account with a running Stripe subscription, signed in. How its card behaves is in the customer id. */
    private function subscriber(string $customerId): User
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => $customerId, 'subscription' => self::RUNNING]);
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    /**
     * The reload choice of $user as the database holds it now.
     *
     * @return array<string, mixed>
     */
    private function storedReloadOf(User $user): array
    {
        $details = json_decode((string) static::getContainer()->get(Connection::class)->fetchOne('SELECT BPAYMENTDETAILS FROM BUSER WHERE BID = ?', [$user->getId()]), true);

        return \is_array($details) && \is_array($details['reload'] ?? null) ? $details['reload'] : [];
    }

    /** The id of the reload $user started last. */
    private function reloadIdOf(User $user): int
    {
        $rows = $this->reloadRows($user);

        return (int) $rows[array_key_last($rows)]['BID'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $route, array $body = []): void
    {
        $this->client->request('POST', self::URL.$route, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($decoded) ? $decoded : [];
    }
}
