<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Service\Billing\Reload\ReloadCharger;
use App\Service\Billing\Reload\ReloadCredit;
use App\Service\Billing\Reload\ReloadGatewayUnavailable;
use App\Service\Billing\Reload\ReloadInvoice;
use App\Tests\Support\HookedReloadGateway;
use App\Tests\Support\ReloadScene;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two requests of one person work on the same reload: the click on
 * "Reload" is still running when a second tab, or the dialog opened again,
 * sends `reload/retry`.
 *
 * The first request goes through the route. The second one is the code the
 * retry route runs, started by {@see HookedReloadGateway} at a chosen step
 * of the first: before the invoice is made, before its line, before it is
 * finalized, and before the charge. Money rule M3 at every step: at most
 * one payment, and every payment is credited once.
 */
final class ReloadRaceTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ReloadScene;

    private const NOW_URL = '/api/v1/subscription/reload/now';
    private const RETRY_URL = '/api/v1/subscription/reload/retry';

    private const RUNNING = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload_race', 'status' => 'active', 'plan' => 'EDU'];

    /** Longer ago than a request that makes a reload can still be running. */
    private const LONG_AGO_SECONDS = 3600;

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

    #[DataProvider('stepsOfMakingTheInvoice')]
    public function testARetryLeavesAReloadAloneThatAnotherRequestIsStillMaking(string $step): void
    {
        $user = $this->subscriber('cus_test_race_making');
        $second = null;
        $this->gateway->before[$step] = function () use ($user, &$second): void {
            $second = $this->charger()->retry($user, 10)->toArray();
        };

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame('pending', $second['state'] ?? null, 'the second request is told the reload is still being made');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('paid', $this->json()['state']);
        self::assertSame(10, $this->json()['credit_eur']);
        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertSame([], $this->fake->callsOf('discard'), 'the second request took nothing back');
        self::assertCount(1, $this->fake->callsOf('pay'));
        self::assertSame(1, $this->fake->payments(), 'one payment');
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'credited once');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stepsOfMakingTheInvoice(): iterable
    {
        yield 'before the invoice is made' => ['createInvoice'];
        yield 'before its line is added' => ['addItem'];
        yield 'before it is finalized' => ['finalize'];
    }

    public function testARetryThatArrivesAtTheChargeSharesItAndTheReloadIsCreditedOnce(): void
    {
        $user = $this->subscriber('cus_test_race_charge');
        $second = null;
        $this->gateway->before['pay'] = function () use ($user, &$second): void {
            $second = $this->charger()->retry($user, 10)->toArray();
        };

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame('paid', $second['state'] ?? null);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('paid', $this->json()['state']);
        $charges = $this->fake->callsOf('pay');
        self::assertCount(2, $charges, 'both requests asked for the charge');
        self::assertSame($charges[0]['key'], $charges[1]['key'], 'with one key, so the provider charges once');
        self::assertSame(1, $this->fake->payments(), 'one payment');
        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'credited once');
    }

    /**
     * The request hangs for so long that the second one takes its reload
     * for one that was left behind and gives it up. The first request must
     * then charge nothing.
     */
    #[DataProvider('stepsOfMakingTheInvoice')]
    public function testAReloadThatWasGivenUpWhileItsInvoiceWasMadeIsNotCharged(string $step): void
    {
        $user = $this->subscriber('cus_test_race_given_up');
        $second = null;
        $this->gateway->before[$step] = function () use ($user, &$second): void {
            $this->lastWrittenLongAgo($user);
            $second = $this->charger()->retry($user, 10)->toArray();
        };

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame('none', $second['state'] ?? null, 'the second request gave the reload up');
        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_ENDED', $this->json()['code'], 'the first request says that nothing was charged');
        self::assertSame([], $this->fake->callsOf('pay'), 'no charge for a reload that is closed');
        self::assertSame(0, $this->fake->payments());
        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('void', $rows[0]['BSTATUS']);
        self::assertNull($rows[0]['BOPEN']);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        self::assertNoInvoiceCanBePaid();

        // The slot is free: the next click is a new reload, charged and credited once.
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('paid', $this->json()['state']);
        self::assertSame(1, $this->fake->payments());
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testAReloadThatWasGivenUpBeforeItsInvoiceExistedGetsThatInvoiceTakenBack(): void
    {
        $user = $this->subscriber('cus_test_race_blocker');
        $this->gateway->before['createInvoice'] = function () use ($user): void {
            $this->lastWrittenLongAgo($user);
            $this->charger()->retry($user, 10);
        };

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_ENDED', $this->json()['code']);
        self::assertCount(1, $this->fake->callsOf('createInvoice'), 'the provider made the invoice');
        self::assertCount(1, $this->fake->callsOf('discard'), 'and it was taken back');
        self::assertSame([], $this->fake->callsOf('addItem'));
        self::assertSame([], $this->fake->callsOf('finalize'));
        self::assertSame([], $this->fake->callsOf('pay'));
        self::assertNull($this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID'], 'the closed reload did not take the invoice');
    }

    public function testAReloadThatIsEndedBetweenFinalizeAndTheChargeGetsItsOpenInvoiceVoided(): void
    {
        $user = $this->subscriber('cus_test_race_finalized');
        $this->gateway->after['finalize'] = function () use ($user): void {
            // Whoever ends it: here the row is closed the moment the provider has finalized the invoice.
            $this->reloads()->markVoid((int) $this->reloadRows($user)[0]['BID'], time());
        };

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame('RELOAD_ENDED', $this->json()['code']);
        self::assertSame([], $this->fake->callsOf('pay'));
        $invoiceId = (string) $this->reloadRows($user)[0]['BSTRIPE_INVOICE_ID'];
        self::assertSame(ReloadInvoice::STATUS_VOID, $this->fake->invoice($invoiceId)->status, 'nobody can pay it on its page either');
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testARetryDoesNotChargeAReloadThatWasEndedAfterItReadIt(): void
    {
        $user = $this->subscriber('cus_test_decline_race');
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('failed', $this->json()['state']);
        $row = $this->reloadRows($user)[0];
        $this->fake->useCard('cus_test_decline_race', FakeReloadChargeGateway::CARD_PAYS);
        $this->gateway->after['savedMethod'] = function () use ($row): void {
            // Stripe's invoice.voided arrives while the retry is on its way to the charge.
            $this->fake->void((string) $row['BSTRIPE_INVOICE_ID']);
            $this->reloads()->markVoid((int) $row['BID'], time());
        };

        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('none', $this->json()['state']);
        self::assertCount(1, $this->fake->callsOf('pay'), 'only the declined charge of the first click');
        self::assertSame(0, $this->fake->payments());
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
    }

    public function testAReloadThatARequestLeftBehindWithoutAnInvoiceIsGivenUpByARetryAfterAWhile(): void
    {
        $user = $this->subscriber('cus_test_race_left_behind');
        $reloadId = $this->reloads()->open((int) $user->getId(), '10.00', ReloadTrigger::Manual, time());
        self::assertNotNull($reloadId);

        // Right after it was started, a request may still be making it.
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('pending', $this->json()['state']);
        self::assertSame('pending', $this->reloadRows($user)[0]['BSTATUS']);

        $this->lastWrittenLongAgo($user);
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('none', $this->json()['state']);
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertNull($this->reloadRows($user)[0]['BOPEN'], 'the slot is free again');
        self::assertSame([], $this->fake->calls, 'there was no invoice to ask the provider about');
    }

    /**
     * A retry takes a reload for one that was left behind, and the request
     * that makes it was only slow: it goes on between the retry's reading
     * and its give-up. The retry gives up the reload it read and no other,
     * so this one stays open, and its payment is credited to an open reload.
     */
    public function testAReloadThatMovedWhileARetryWasGivingItUpStaysOpen(): void
    {
        $user = $this->subscriber('cus_test_race_moved');
        [$reloadId, $invoiceId] = $this->aReloadLeftWithADraft($user);
        $paid = null;
        // The retry has read the draft. Now the slow request takes its next steps, in the
        // order ReloadCharger takes them: it finalizes the invoice, stores it, and charges it.
        $this->gateway->after['invoice'] = function () use ($reloadId, $invoiceId, &$paid): void {
            $open = $this->fake->finalize($invoiceId, 'test-finalize');
            self::assertTrue($this->reloads()->attachInvoice($reloadId, $open->id, $open->hostedUrl, time()));
            $paid = $this->fake->pay($invoiceId, ['payment_method' => FakeReloadChargeGateway::METHOD_ID, 'off_session' => false], 'test-pay')->invoice;
        };

        $this->post(self::RETRY_URL, ['amount_eur' => 10, 'reload_id' => $reloadId]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('pending', $this->json()['state'], 'the retry read another state of this reload than the one it would give up');
        $row = $this->reloadRows($user)[0];
        self::assertSame('pending', $row['BSTATUS']);
        self::assertSame('1', (string) $row['BOPEN'], 'the reload keeps its slot while its request works on it');
        self::assertSame($invoiceId, $row['BSTRIPE_INVOICE_ID']);

        // The slow request gets the answer to its charge and books it.
        self::assertInstanceOf(ReloadInvoice::class, $paid);
        self::assertTrue(static::getContainer()->get(ReloadCredit::class)->settle($paid));
        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame(1, $this->fake->payments(), 'one payment');
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'credited once');
    }

    /**
     * A reload whose request made the draft and its line an hour ago and
     * has not written the row since. The steps are taken by hand, so that
     * a test can take the next ones in the middle of another request.
     *
     * @return array{int, string} the id of the reload and the id of its invoice
     */
    private function aReloadLeftWithADraft(User $user): array
    {
        $reloadId = $this->reloads()->open((int) $user->getId(), '10.00', ReloadTrigger::Manual, time());
        self::assertNotNull($reloadId);
        $customer = (string) $user->getStripeCustomerId();
        $draft = $this->fake->createInvoice(['customer' => $customer, 'metadata' => ['type' => ReloadInvoice::TYPE, 'user_id' => (string) $user->getId(), 'reload_id' => (string) $reloadId]], 'test-invoice');
        self::assertTrue($this->reloads()->attachInvoice($reloadId, $draft->id, null, time()));
        $this->fake->addItem(['customer' => $customer, 'invoice' => $draft->id, 'amount' => 1000, 'currency' => ReloadInvoice::CURRENCY, 'tax_behavior' => 'exclusive'], 'test-item');
        $this->lastWrittenLongAgo($user);

        return [$reloadId, $draft->id];
    }

    /** No invoice the provider knows of this test's account is open: nothing is left that somebody could pay. */
    private function assertNoInvoiceCanBePaid(): void
    {
        foreach ($this->fake->callsOf('createInvoice') as $made) {
            $metadata = $made['params']['metadata'];
            $id = sprintf('in_fake_%d_%d_%s', $metadata['reload_id'], $metadata['user_id'], $made['params']['customer']);
            try {
                self::assertFalse($this->fake->invoice($id)->isOpen(), $id.' is still open');
            } catch (ReloadGatewayUnavailable) {
                // A draft that was taken back is gone.
            }
        }
    }

    /** Moves the last write of the account's reloads back, as if no request had touched them for an hour. */
    private function lastWrittenLongAgo(User $user): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE BBILLING_RELOADS SET BUPDATED = BUPDATED - ? WHERE BUSERID = ?',
            [self::LONG_AGO_SECONDS, (int) $user->getId()],
        );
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

    private function charger(): ReloadCharger
    {
        return static::getContainer()->get(ReloadCharger::class);
    }

    private function reloads(): BillingReloadRepository
    {
        return static::getContainer()->get(BillingReloadRepository::class);
    }
}
