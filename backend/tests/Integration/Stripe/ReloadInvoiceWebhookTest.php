<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stripe;

use App\Entity\User;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Tests\Support\ReloadScene;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a Stripe event about a reload invoice does, and what it leaves
 * alone. A reload invoice carries `metadata.type = reload`. It moves the
 * reload it names and nothing else: not the level, not the subscription,
 * and not the flag that says the subscription's own payment failed.
 *
 * Money rule M3 is checked here from the webhook's side: the same paid
 * invoice, reported any number of times, is one credit, also for a reload
 * that was given up before the payment was reported.
 *
 * The last test is about every Stripe event, not only a reload's: a
 * handler that writes the account's payment details does not write an
 * older copy of the person's reload choice back.
 */
final class ReloadInvoiceWebhookTest extends WebTestCase
{
    use ReloadScene;

    private const NOW = 1_797_000_000;

    private const RUNNING = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload_hook', 'status' => 'active', 'plan' => 'EDU'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testTheSamePaidInvoiceIsOneCreditHoweverOftenStripeReportsIt(): void
    {
        $user = $this->subscriber();
        $reloadId = $this->openReload($user);
        $invoice = $this->reloadInvoiceObject('in_test_twice', $user, $reloadId, 'paid');

        // Stripe sends both names for one payment, and repeats an event it
        // got no answer for under a new id.
        $this->postStripeEvent($this->client, 'invoice.paid', $invoice);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->postStripeEvent($this->client, 'invoice.payment_succeeded', $invoice);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->postStripeEvent($this->client, 'invoice.paid', $invoice);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertNull($rows[0]['BOPEN'], 'the slot is free again');
        self::assertSame('in_test_twice', $rows[0]['BSTRIPE_INVOICE_ID']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'one credit of the amount excluding tax');
    }

    public function testAFailedReloadInvoiceDoesNotMarkTheSubscriptionAsUnpaid(): void
    {
        $user = $this->subscriber();
        $reloadId = $this->openReload($user);

        $this->postStripeEvent($this->client, 'invoice.payment_failed', $this->reloadInvoiceObject('in_test_declined', $user, $reloadId, 'open'));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $subscription = $this->storedDetails($user)['subscription'];
        self::assertArrayNotHasKey('payment_failed', $subscription, 'the subscription was paid; only the reload failed');
        self::assertArrayNotHasKey('payment_failed_at', $subscription);
        self::assertSame(self::RUNNING, $subscription, 'nothing of the subscription moved');
        self::assertSame('EDU', $this->levelOf($user));

        $rows = $this->reloadRows($user);
        self::assertSame('failed', $rows[0]['BSTATUS']);
        self::assertSame('1', (string) $rows[0]['BOPEN'], 'a failed reload keeps the slot until it is paid');
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'nothing is credited');
    }

    public function testAPaidReloadInvoiceDoesNotClearAFailedSubscriptionPayment(): void
    {
        $unpaid = [...self::RUNNING, 'status' => 'past_due', 'payment_failed' => true, 'payment_failed_at' => self::NOW - 3600];
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_'.bin2hex(random_bytes(6)), 'subscription' => $unpaid]);
        $reloadId = $this->openReload($user);

        $this->postStripeEvent($this->client, 'invoice.payment_succeeded', $this->reloadInvoiceObject('in_test_paid_reload', $user, $reloadId, 'paid'));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame($unpaid, $this->storedDetails($user)['subscription'], 'the subscription invoice is still unpaid');
        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS']);
    }

    public function testAnInvoiceThatIsNoReloadGoesWhereItWentBefore(): void
    {
        $user = $this->subscriber();
        $this->openReload($user);
        $plain = ['id' => 'in_test_subscription', 'object' => 'invoice', 'customer' => $user->getStripeCustomerId(), 'status' => 'open'];

        // The subscription's own invoice fails: the flag is set, as it always was.
        $this->postStripeEvent($this->client, 'invoice.payment_failed', $plain);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertTrue($this->storedDetails($user)['subscription']['payment_failed'] ?? null);

        // Metadata of another kind is no reload either.
        $this->postStripeEvent($this->client, 'invoice.payment_succeeded', [...$plain, 'id' => 'in_test_other', 'status' => 'paid', 'metadata' => ['type' => 'something_else', 'reload_id' => '1']]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertArrayNotHasKey('payment_failed', $this->storedDetails($user)['subscription'], 'and a paid one clears it, as it always did');

        $rows = $this->reloadRows($user);
        self::assertSame('pending', $rows[0]['BSTATUS'], 'neither of them moved the reload');
        self::assertNull($rows[0]['BSTRIPE_INVOICE_ID']);
    }

    public function testAFailedReloadThatIsPaidLaterIsCreditedOnce(): void
    {
        $user = $this->subscriber();
        $reloadId = $this->openReload($user);
        $this->postStripeEvent($this->client, 'invoice.payment_failed', $this->reloadInvoiceObject('in_test_later', $user, $reloadId, 'open'));
        self::assertSame('failed', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame('payment_failed', $this->reloadRows($user)[0]['BERROR_CODE']);

        // The person pays the open invoice on its page, days later.
        $paid = $this->reloadInvoiceObject('in_test_later', $user, $reloadId, 'paid');
        $this->postStripeEvent($this->client, 'invoice.paid', $paid);
        $this->postStripeEvent($this->client, 'invoice.payment_succeeded', $paid);
        // A failure that is reported late does not take the credit back.
        $this->postStripeEvent($this->client, 'invoice.payment_failed', $this->reloadInvoiceObject('in_test_later', $user, $reloadId, 'open'));

        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS']);
        self::assertNull($rows[0]['BOPEN']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
    }

    public function testTheCreditIsTheInvoiceWithoutItsTax(): void
    {
        $onTop = $this->subscriber();
        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_tax_on_top', $onTop, $this->openReload($onTop), 'paid', ['total' => 1190, 'total_excluding_tax' => 1000]));
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $onTop->getId())->paid, 'tax on top: the person paid 11.90 and has 10.00 of credit');

        $included = $this->subscriber();
        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_tax_included', $included, $this->openReload($included), 'paid', ['total' => 1000, 'total_excluding_tax' => 840]));
        self::assertSame('8.40', $this->reloads()->totalsFor((int) $included->getId())->paid, 'tax included: the person paid 10.00 and has 8.40 of credit');
        self::assertSame('8.40', $this->reloadRows($included)[0]['BAMOUNT']);

        $more = $this->subscriber();
        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_more', $more, $this->openReload($more), 'paid', ['total' => 5000, 'total_excluding_tax' => 5000]));
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $more->getId())->paid, 'never more than the reload was started with');
    }

    public function testStripeAskingForAConfirmationMakesTheReloadWaitForThePerson(): void
    {
        $user = $this->subscriber();
        $reloadId = $this->openReload($user);

        $this->postStripeEvent($this->client, 'invoice.payment_action_required', $this->reloadInvoiceObject('in_test_confirm', $user, $reloadId, 'open'));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $row = $this->reloadRows($user)[0];
        self::assertSame('action_required', $row['BSTATUS']);
        self::assertSame('https://invoice.example.test/in_test_confirm', $row['BHOSTED_URL']);
        self::assertSame('1', (string) $row['BOPEN']);
        self::assertSame(self::RUNNING, $this->storedDetails($user)['subscription']);
    }

    public function testAVoidedInvoiceEndsItsReloadWithoutCredit(): void
    {
        $user = $this->subscriber();
        $reloadId = $this->openReload($user);

        $this->postStripeEvent($this->client, 'invoice.voided', $this->reloadInvoiceObject('in_test_voided', $user, $reloadId, 'void'));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $row = $this->reloadRows($user)[0];
        self::assertSame('void', $row['BSTATUS']);
        self::assertNull($row['BOPEN'], 'the account can start a new reload');
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);

        // A failure or a request for a confirmation that is reported late does not open it again.
        $this->postStripeEvent($this->client, 'invoice.payment_failed', $this->reloadInvoiceObject('in_test_voided', $user, $reloadId, 'void'));
        $this->postStripeEvent($this->client, 'invoice.payment_action_required', $this->reloadInvoiceObject('in_test_voided', $user, $reloadId, 'void'));
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertNull($this->reloadRows($user)[0]['BOPEN']);
    }

    public function testAPaidInvoiceCreditsItsReloadAlsoAfterTheReloadWasGivenUp(): void
    {
        $user = $this->subscriber();
        $reloadId = $this->openReload($user);
        $this->reloads()->attachInvoice($reloadId, 'in_test_given_up', null, self::NOW);
        // The app gave the reload up: the provider did not answer, and the invoice was paid all the same.
        $this->reloads()->markVoid($reloadId, self::NOW + 1);
        $paid = $this->reloadInvoiceObject('in_test_given_up', $user, $reloadId, 'paid', ['total' => 1190, 'total_excluding_tax' => 1000]);

        $this->postStripeEvent($this->client, 'invoice.paid', $paid);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->postStripeEvent($this->client, 'invoice.payment_succeeded', $paid);

        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame('paid', $rows[0]['BSTATUS'], 'the money arrived, so it is credited');
        self::assertNull($rows[0]['BOPEN']);
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'once, and without the tax');
    }

    public function testOnlyAPaidInvoiceOfTheSameAccountAndTheSameReloadIsCredit(): void
    {
        $user = $this->subscriber();
        $other = $this->subscriber();
        $reloadId = $this->openReload($user);
        $this->reloads()->attachInvoice($reloadId, 'in_test_the_one', null, self::NOW);

        // Reported as paid, but the invoice is still open.
        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_the_one', $user, $reloadId, 'open'));
        // Names the reload of another account.
        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_the_one', $other, $reloadId, 'paid'));
        // Another invoice than the one the reload holds.
        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_another', $user, $reloadId, 'paid'));
        // A reload that does not exist.
        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_nobody', $user, 2_000_000_000, 'paid'));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'Stripe is not asked to send it again');
        self::assertSame('pending', $this->reloadRows($user)[0]['BSTATUS']);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $other->getId())->paid);

        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_the_one', $user, $reloadId, 'paid'));
        self::assertSame('10.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'the right one is credited');
    }

    /**
     * A paid invoice cannot be voided. So a reload whose own invoice is paid
     * and holds nothing to credit has to end, or it keeps the account's one
     * open slot for good.
     *
     * @param array<string, mixed> $paidWith
     */
    #[DataProvider('paidInvoicesWithoutCredit')]
    public function testAPaidInvoiceWithNothingToCreditEndsItsReloadAndFreesTheSlot(array $paidWith): void
    {
        $user = $this->subscriber();
        $reloadId = $this->openReload($user);
        $this->reloads()->markActionRequired($reloadId, 'https://invoice.example.test/in_test_nothing', self::NOW);

        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_nothing', $user, $reloadId, 'paid', $paidWith));

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'Stripe is not asked to send it again');
        $row = $this->reloadRows($user)[0];
        self::assertSame('void', $row['BSTATUS']);
        self::assertSame('paid_not_credited', $row['BERROR_CODE']);
        self::assertNull($row['BOPEN']);
        self::assertSame('0.00', $this->reloads()->totalsFor((int) $user->getId())->paid, 'nothing was credited');
        self::assertNotNull($this->reloads()->open((int) $user->getId(), '10.00', ReloadTrigger::Manual, self::NOW + 60), 'the account can start a new reload');

        // The same event again changes nothing.
        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_nothing', $user, $reloadId, 'paid', $paidWith));
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function paidInvoicesWithoutCredit(): iterable
    {
        yield 'a discount took the whole amount off' => [['total' => 0, 'total_excluding_tax' => 0]];
        yield 'not in euros' => [['currency' => 'usd']];
    }

    public function testAPaidInvoiceWithoutAnAmountDoesNotEndAReloadThatHoldsAnotherInvoice(): void
    {
        $user = $this->subscriber();
        $reloadId = $this->openReload($user);
        $this->reloads()->attachInvoice($reloadId, 'in_test_its_own', null, self::NOW);

        $this->postStripeEvent($this->client, 'invoice.paid', $this->reloadInvoiceObject('in_test_another', $user, $reloadId, 'paid', ['total' => 0, 'total_excluding_tax' => 0]));

        self::assertSame('pending', $this->reloadRows($user)[0]['BSTATUS'], 'only its own invoice ends a reload');
        self::assertNull($this->reloadRows($user)[0]['BERROR_CODE']);
    }

    public function testAWebhookThatLoadedTheAccountEarlierDoesNotBringAWithdrawnConsentBack(): void
    {
        // One kernel for the whole test: the account stays loaded, as it does in a request that takes a while.
        $this->client->disableReboot();
        $consent = ['amount_eur' => 30, 'auto' => true, 'consent_at' => self::NOW, 'consent_source' => 'plan_page', 'consent_subscription_id' => self::RUNNING['stripe_subscription_id']];
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_'.bin2hex(random_bytes(6)), 'subscription' => self::RUNNING, 'reload' => $consent]);

        // The person switches the automatic reload off while the webhook is on its way.
        static::getContainer()->get('doctrine')->getConnection()->executeStatement(
            "UPDATE BUSER SET BPAYMENTDETAILS = JSON_COMPACT(JSON_SET(BPAYMENTDETAILS, '$.reload', JSON_EXTRACT(?, '$'))) WHERE BID = ?",
            ['{"amount_eur":30,"auto":false}', (int) $user->getId()],
        );

        // The subscription's invoice fails: the handler changes `subscription` and writes the column.
        $this->postStripeEvent($this->client, 'invoice.payment_failed', ['id' => 'in_test_stale', 'object' => 'invoice', 'customer' => $user->getStripeCustomerId(), 'status' => 'open']);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $stored = $this->storedDetails($user);
        self::assertTrue($stored['subscription']['payment_failed'] ?? null, 'the handler\'s own change is stored');
        self::assertSame(['amount_eur' => 30, 'auto' => false], $stored['reload'], 'and the consent stays withdrawn');
    }

    /** An account on EDU with a Stripe customer and a running subscription. */
    private function subscriber(): User
    {
        return $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_'.bin2hex(random_bytes(6)), 'subscription' => self::RUNNING]);
    }

    /** Starts a reload of 10 euros by hand and returns its id. */
    private function openReload(User $user): int
    {
        $id = $this->reloads()->open((int) $user->getId(), '10.00', ReloadTrigger::Manual, self::NOW);
        self::assertNotNull($id);

        return $id;
    }

    private function levelOf(User $user): string
    {
        return (string) static::getContainer()->get('doctrine')->getConnection()->fetchOne('SELECT BUSERLEVEL FROM BUSER WHERE BID = ?', [(int) $user->getId()]);
    }

    private function reloads(): BillingReloadRepository
    {
        return static::getContainer()->get(BillingReloadRepository::class);
    }
}
