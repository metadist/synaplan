<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Message\CheckAutoReloadMessage;
use App\Repository\SubscriptionRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\Reload\AutoReload;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Service\Billing\Reload\ReloadCredit;
use App\Service\RateLimitService;
use App\Tests\Support\ReloadScene;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;

/**
 * The budget reloads itself: {@see AutoReload} on the real tables, with
 * the payment provider of the test environment, which calls nobody.
 *
 * An account on EDU agreed to automatic reloads of 20 euros under its
 * running Stripe subscription. Its usage is written straight into BUSELOG,
 * so each test says what is left of the budget to the cent. The markup is
 * pinned to zero for that.
 *
 * Money rules checked here: nothing is charged without the person's
 * consent under the subscription that runs now (M2), one reload in flight
 * and one credit per paid invoice (M3), a charge that failed is not tried
 * again (M4), and the operator's switch stops every automatic charge (M10).
 */
final class AutoReloadTest extends KernelTestCase
{
    use ReloadScene;

    private const SUBSCRIPTION = 'sub_test_auto_reload';

    private const RUNNING = ['source' => 'stripe', 'stripe_subscription_id' => self::SUBSCRIPTION, 'status' => 'active', 'plan' => 'EDU'];

    /** What the person stored: 20 euros, without a click, agreed to under the subscription above. */
    private const AGREED = ['amount_eur' => 20, 'auto' => true, 'consent_at' => 1798300800, 'consent_source' => 'plan_page', 'consent_subscription_id' => self::SUBSCRIPTION];

    /** The stored settings this test changes, as [group, setting]. */
    private const SETTINGS = [
        'switch' => [BillingSetting::GROUP, 'AUTO_RELOAD'],
        'gate' => [PremiumFeatureGate::CONFIG_GROUP, PremiumFeatureGate::CONFIG_KEY],
        'markup' => [BillingSetting::GROUP, 'MARKUP_PERCENT'],
        'cap' => [BillingSetting::GROUP, 'RELOAD_MAX_PER_PERIOD'],
    ];

    private Connection $connection;
    private FakeReloadChargeGateway $gateway;

    /** @var array<string, string|null> what was stored before the test */
    private array $before = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->gateway = new FakeReloadChargeGateway();
        static::getContainer()->set(ReloadChargeGateway::class, $this->gateway);

        foreach (self::SETTINGS as $name => [$group, $setting]) {
            $stored = $this->connection->fetchOne('SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [$group, $setting]);
            $this->before[$name] = false === $stored ? null : (string) $stored;
        }
        $this->store('switch', 'true');
        $this->store('gate', 'true');
        $this->store('markup', '0');
        $this->store('cap', null);
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            $this->store($name, $value);
        }
        foreach ($this->reloadAccounts as $id) {
            $this->connection->executeStatement('DELETE FROM BUSELOG WHERE BUSERID = ?', [$id]);
        }
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testOneEuroLeftStartsOneReloadOnTheSavedCardWithoutThePerson(): void
    {
        $user = $this->agreed('cus_test_auto_pays');
        $this->leave($user, '1.00');

        $outcome = $this->autoReload()->check((int) $user->getId());

        self::assertSame('paid', $outcome?->state);
        self::assertSame(20.0, $outcome->creditEur);
        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame(['paid', 'auto', '20.00', null], [$rows[0]['BSTATUS'], $rows[0]['BTRIGGER'], $rows[0]['BAMOUNT'], $rows[0]['BOPEN']]);

        $charge = $this->gateway->callsOf('pay');
        self::assertCount(1, $charge);
        self::assertSame(['invoice' => $rows[0]['BSTRIPE_INVOICE_ID'], 'payment_method' => FakeReloadChargeGateway::METHOD_ID, 'off_session' => true], $charge[0]['params'], 'nobody is at the screen');
        self::assertSame(2000, $this->gateway->callsOf('addItem')[0]['params']['amount']);

        $budget = $this->budgetOf($user);
        self::assertSame('20.00', $budget['credit_balance']);
        self::assertSame('21.00', $budget['remaining'], 'the credit is on top of what was left');
    }

    public function testOneCentMoreThanTheTriggerStartsNone(): void
    {
        $user = $this->agreed('cus_test_auto_enough');
        $this->leave($user, '1.01');

        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertSame([], $this->reloadRows($user));
        self::assertSame([], $this->gateway->calls);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string|null>}> */
    public static function whatStopsIt(): iterable
    {
        $agreed = ['stripe_customer_id' => 'cus_test_auto_stopped', 'subscription' => self::RUNNING, 'reload' => self::AGREED];

        yield 'the operator switched automatic reloads off' => [$agreed, ['switch' => 'false']];
        yield 'the operator never switched them on' => [$agreed, ['switch' => null]];
        yield 'a used-up budget stops nothing on this install' => [$agreed, ['gate' => 'false']];
        yield 'the person did not switch it on' => [[...$agreed, 'reload' => ['amount_eur' => 20, 'auto' => false]], []];
        yield 'the person chose an amount and gave no consent' => [[...$agreed, 'reload' => ['amount_eur' => 20, 'auto' => true]], []];
        yield 'the consent was given under another subscription' => [[...$agreed, 'reload' => [...self::AGREED, 'consent_subscription_id' => 'sub_test_of_before']], []];
        yield 'the last payment of the subscription failed' => [[...$agreed, 'subscription' => [...self::RUNNING, 'payment_failed' => true]], []];
        yield 'the subscription has ended' => [[...$agreed, 'subscription' => [...self::RUNNING, 'status' => 'canceled']], []];
        yield 'an app store bills the account' => [[...$agreed, 'subscription' => [...self::RUNNING, 'source' => 'apple']], []];
        yield 'the cap of the month is zero' => [$agreed, ['cap' => '0']];
    }

    /** @return iterable<string, array{string}> */
    public static function accountsThatAreNotActive(): iterable
    {
        yield 'suspended' => [User::ACCOUNT_STATUS_SUSPENDED];
        yield 'banned' => [User::ACCOUNT_STATUS_BANNED];
        yield 'has not paid its plan yet' => [User::ACCOUNT_STATUS_PENDING_PAYMENT];
    }

    /** Such a person cannot sign in to switch the reload off, and the sweep asks without any use. */
    #[DataProvider('accountsThatAreNotActive')]
    public function testAnAccountThatIsNotActiveIsNeverCharged(string $status): void
    {
        $user = $this->agreed('cus_test_auto_inactive');
        $user->setAccountStatus($status);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->leave($user, '0.00');

        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertSame([], $this->reloadRows($user));
        self::assertSame([], $this->gateway->calls, 'the payment provider was not asked');
        self::assertSame([], $this->mails());
    }

    /**
     * @param array<string, mixed>       $paymentDetails
     * @param array<string, string|null> $settings
     */
    #[DataProvider('whatStopsIt')]
    public function testNothingIsChargedWhen(array $paymentDetails, array $settings): void
    {
        foreach ($settings as $name => $value) {
            $this->store($name, $value);
        }
        $user = $this->reloadAccount('EDU', $paymentDetails);
        $this->leave($user, '0.00');

        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertSame([], $this->reloadRows($user));
        self::assertSame([], $this->gateway->calls, 'the payment provider was not asked');
        self::assertSame([], $this->mails());
    }

    public function testADeclinedCardLeavesTheReloadOpenAndNothingIsTriedAgain(): void
    {
        $user = $this->agreed('cus_test_auto_decline');
        $this->leave($user, '0.40');

        $outcome = $this->autoReload()->check((int) $user->getId());

        self::assertSame('failed', $outcome?->state);
        self::assertSame('0.00', $this->budgetOf($user)['credit_balance'], 'a declined card is no credit');
        $mails = $this->mails();
        self::assertCount(1, $mails, 'the person is told once, and the operator is told nothing');
        self::assertSame([$user->getMail()], array_map(static fn ($address): string => $address->getAddress(), $mails[0]->getTo()));
        self::assertSame('We could not reload your usage budget', $mails[0]->getSubject());
        self::assertStringContainsString('€20.00', (string) $mails[0]->getHtmlBody());
        self::assertStringContainsString('/settings/billing', (string) $mails[0]->getHtmlBody());

        // More usage arrives: the open reload is the person's to settle.
        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertNull($this->autoReload()->check((int) $user->getId()));

        self::assertCount(1, $this->reloadRows($user));
        self::assertCount(1, $this->gateway->callsOf('pay'), 'one charge, never a second one by itself');
        self::assertCount(1, $this->mails());
    }

    public function testABankThatAsksLeavesTheReloadWaitingForThePerson(): void
    {
        $user = $this->agreed('cus_test_auto_confirm');
        $this->leave($user, '0.90');

        $outcome = $this->autoReload()->check((int) $user->getId());

        self::assertSame('action_required', $outcome?->state);
        self::assertNotNull($outcome->hostedInvoiceUrl);
        self::assertSame('action_required', $this->reloadRows($user)[0]['BSTATUS']);
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertStringContainsString('your bank wants the payment confirmed', (string) $mails[0]->getHtmlBody());
    }

    public function testACreditedReloadSendsTheReceiptInThePersonsLanguageAndTellsTheOperator(): void
    {
        $user = $this->agreed('cus_test_auto_receipt', 'de');
        $this->leave($user, '1.00');

        $this->autoReload()->check((int) $user->getId());

        $receipt = $this->mailTo($user->getMail());
        self::assertNotNull($receipt);
        self::assertSame("Dein Nutzungsguthaben wurde nachgeladen: 20,00\u{00A0}€", $receipt->getSubject());
        $body = (string) $receipt->getHtmlBody();
        self::assertStringContainsString('von selbst gestartet', $body);
        self::assertStringContainsString('das automatische Nachladen 1 von 5', $body);
        self::assertStringContainsString('https://invoice.example.test/', $body, 'the receipt links the invoice');
        self::assertStringContainsString('/settings/billing', $body, 'and the page where it is switched off');

        $operator = array_values(array_filter($this->mails(), static fn (Email $mail): bool => str_starts_with((string) $mail->getSubject(), 'Reload credited')));
        self::assertCount(1, $operator);
        self::assertStringContainsString(sprintf('Account %d (%s)', $user->getId(), $user->getMail()), (string) $operator[0]->getTextBody());
        self::assertStringContainsString('started by itself', (string) $operator[0]->getTextBody());
    }

    public function testTheCapOfTheMonthStopsTheNextOne(): void
    {
        $user = $this->agreed('cus_test_auto_cap');
        $this->leave($user, '1.00');

        // Five reloads, each used up again down to the trigger.
        for ($n = 1; $n <= 5; ++$n) {
            self::assertSame('paid', $this->autoReload()->check((int) $user->getId())?->state, 'reload '.$n);
            $this->spend($user, '20.00');
        }
        self::assertSame('1.00', $this->budgetOf($user)['remaining']);

        self::assertNull($this->autoReload()->check((int) $user->getId()), 'the sixth of the month is not started');
        self::assertCount(5, $this->reloadRows($user));
        self::assertCount(5, $this->gateway->callsOf('pay'));

        // The receipt of the fifth said that it was the last one.
        $receipts = array_values(array_filter($this->mails(), static fn (Email $mail): bool => str_starts_with((string) $mail->getSubject(), 'Your usage budget was reloaded')));
        self::assertCount(5, $receipts);
        self::assertStringContainsString('automated reload 1 of 5', (string) $receipts[0]->getHtmlBody());
        self::assertStringContainsString('the last automated reload of this billing month (5 of 5)', (string) $receipts[4]->getHtmlBody());
    }

    public function testThePersonsOwnNumberStopsTheReloadsBeforeTheOperatorsDoes(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_auto_own_cap', 'subscription' => self::RUNNING, 'reload' => [...self::AGREED, 'max_per_period' => 2]]);
        $this->leave($user, '1.00');

        for ($n = 1; $n <= 2; ++$n) {
            self::assertSame('paid', $this->autoReload()->check((int) $user->getId())?->state, 'reload '.$n);
            $this->spend($user, '20.00');
        }

        self::assertNull($this->autoReload()->check((int) $user->getId()), 'the third is one more than the person allowed');
        self::assertCount(2, $this->reloadRows($user));
        $receipts = array_values(array_filter($this->mails(), static fn (Email $mail): bool => str_starts_with((string) $mail->getSubject(), 'Your usage budget was reloaded')));
        self::assertCount(2, $receipts);
        self::assertStringContainsString('the last automated reload of this billing month (2 of 2)', (string) $receipts[1]->getHtmlBody());
    }

    public function testThePersonsOwnThresholdStartsTheReloadEarlier(): void
    {
        $early = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_auto_own_line', 'subscription' => self::RUNNING, 'reload' => [...self::AGREED, 'trigger_eur' => 2]]);
        $this->leave($early, '2.00');
        $usual = $this->agreed('cus_test_auto_usual_line');
        $this->leave($usual, '2.00');

        self::assertSame('paid', $this->autoReload()->check((int) $early->getId())?->state, 'two euros left is the line this person chose');
        self::assertNull($this->autoReload()->check((int) $usual->getId()), 'and above the line of one euro of an account that chose none');
        self::assertStringContainsString('2.00', (string) $this->mailTo($early->getMail())?->getHtmlBody(), 'the receipt names the line the person chose');
    }

    public function testAfterAnAttemptWasGivenUpTheNextOneWaits(): void
    {
        $user = $this->agreed('cus_test_auto_outage');
        $this->leave($user, '0.50');

        // The provider does not answer: the reload is given up, nothing is charged.
        $this->gateway->unavailableAt = 'createInvoice';
        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertSame('void', $this->reloadRows($user)[0]['BSTATUS']);
        $this->gateway->unavailableAt = null;

        // The next usage row does not knock again at once.
        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertCount(1, $this->reloadRows($user));
        self::assertCount(1, $this->gateway->callsOf('createInvoice'));

        // A quarter of an hour later it does, and the card is charged.
        $this->connection->executeStatement('UPDATE BBILLING_RELOADS SET BUPDATED = BUPDATED - ? WHERE BUSERID = ?', [AutoReload::RETRY_AFTER_SECONDS, (int) $user->getId()]);
        self::assertSame('paid', $this->autoReload()->check((int) $user->getId())?->state);
        self::assertCount(2, $this->reloadRows($user));
    }

    public function testAnAttemptThatWasGivenUpIsAskedForAgainWithoutAUsageRow(): void
    {
        $user = $this->agreed('cus_test_auto_retry');
        $this->leave($user, '0.00');

        $this->gateway->unavailableAt = 'createInvoice';
        $first = $this->autoReload()->attempt((int) $user->getId());
        self::assertNull($first->outcome);
        self::assertSame(AutoReload::RETRY_AFTER_SECONDS, $first->retryInSeconds, 'a used-up budget writes no usage row that would ask again');

        // A check that only waits asks for nothing more: the retry is already on its way.
        $waiting = $this->autoReload()->attempt((int) $user->getId());
        self::assertNull($waiting->outcome);
        self::assertNull($waiting->retryInSeconds);
        self::assertSame([], $this->mails(), 'an outage that may pass is not worth a mail');
    }

    public function testTheHandlerAsksAgainOnceAndDoesNotLoop(): void
    {
        $user = $this->agreed('cus_test_auto_handler');
        $this->leave($user, '0.00');
        $this->gateway->unavailableAt = 'createInvoice';

        // The test transport runs the delayed message at once: it finds the wait and ends there.
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new CheckAutoReloadMessage((int) $user->getId()));

        self::assertCount(1, $this->reloadRows($user));
        self::assertCount(1, $this->gateway->callsOf('createInvoice'));
    }

    public function testTheThirdAttemptThatIsGivenUpTellsThePersonAndEndsTheMonth(): void
    {
        $user = $this->agreed('cus_test_auto_stopped');
        $this->leave($user, '0.50');
        $this->gateway->unavailableAt = 'createInvoice';

        for ($attempt = 1; $attempt <= AutoReload::GIVEN_UP_PER_PERIOD; ++$attempt) {
            $check = $this->autoReload()->attempt((int) $user->getId());
            self::assertNull($check->outcome);
            self::assertSame($attempt < AutoReload::GIVEN_UP_PER_PERIOD ? AutoReload::RETRY_AFTER_SECONDS : null, $check->retryInSeconds, 'attempt '.$attempt);
            $this->connection->executeStatement('UPDATE BBILLING_RELOADS SET BUPDATED = BUPDATED - ? WHERE BUSERID = ?', [AutoReload::RETRY_AFTER_SECONDS, (int) $user->getId()]);
        }

        $mails = $this->mails();
        self::assertCount(1, $mails, 'one mail, for the last attempt');
        self::assertStringContainsString('could not be started', (string) $mails[0]->getHtmlBody());
        self::assertStringContainsString('reload by hand', (string) $mails[0]->getHtmlBody());

        // The provider answers again: this billing month has no further automatic attempt.
        $this->gateway->unavailableAt = null;
        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertCount(AutoReload::GIVEN_UP_PER_PERIOD, $this->reloadRows($user));
        self::assertSame([], $this->gateway->callsOf('pay'));
    }

    public function testAChargeWithoutAnAnswerLeavesTheReloadOpenAndTellsThePerson(): void
    {
        $user = $this->agreed('cus_test_auto_unanswered');
        $this->leave($user, '0.50');
        $this->gateway->unavailableAt = 'pay';

        $check = $this->autoReload()->attempt((int) $user->getId());

        self::assertNull($check->outcome);
        self::assertNull($check->retryInSeconds, 'whether the card was charged is not known: nothing more happens without the person');
        $rows = $this->reloadRows($user);
        self::assertSame(['pending', '1'], [$rows[0]['BSTATUS'], (string) $rows[0]['BOPEN']]);
        $mail = $this->mailTo((string) $user->getMail());
        self::assertNotNull($mail);
        self::assertStringContainsString('did not answer in time', (string) $mail->getHtmlBody());

        // The open reload keeps every later check from charging.
        $this->gateway->unavailableAt = null;
        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertCount(1, $this->gateway->callsOf('pay'));
        self::assertCount(1, $this->mails());
    }

    public function testAChargeWithoutThePersonHasAKeyOfItsOwn(): void
    {
        $user = $this->agreed('cus_test_auto_key');
        $this->leave($user, '1.00');

        $this->autoReload()->check((int) $user->getId());

        $key = (string) $this->gateway->callsOf('pay')[0]['key'];
        self::assertStringEndsWith('-off', $key, 'a click that follows sends other parameters, so it needs another key');
    }

    public function testAReloadThatWasPaidAMomentAgoIsInTheBudgetTheCheckReads(): void
    {
        $user = $this->agreed('cus_test_auto_fresh');
        $this->leave($user, '1.00');

        self::assertSame('paid', $this->autoReload()->check((int) $user->getId())?->state);
        self::assertNull($this->autoReload()->check((int) $user->getId()), 'the credit of the first reload is counted before a second one is thought of');
        self::assertCount(1, $this->reloadRows($user));
    }

    public function testAPaymentThatGaveNoCreditStopsTheAutomaticReloadsOfTheMonth(): void
    {
        $user = $this->agreed('cus_test_auto_uncredited');
        $this->leave($user, '0.50');
        // An automatic reload of this month was paid and could not be credited: a person has to look at it.
        $this->connection->executeStatement(
            "INSERT INTO BBILLING_RELOADS (BUSERID, BAMOUNT, BSTATUS, BTRIGGER, BOPEN, BSTRIPE_INVOICE_ID, BERROR_CODE, BCREATED, BUPDATED) VALUES (?, '20.00', 'void', 'auto', NULL, ?, ?, ?, ?)",
            [(int) $user->getId(), 'in_test_uncredited_'.$user->getId(), ReloadCredit::NOT_CREDITED, time(), time()],
        );

        self::assertNull($this->autoReload()->check((int) $user->getId()));
        self::assertCount(1, $this->reloadRows($user), 'no second charge follows a payment that gave no credit');
        self::assertSame([], $this->gateway->calls);
    }

    public function testAUsageRowOfAnAccountThatAgreedStartsTheReload(): void
    {
        $user = $this->agreed('cus_test_auto_wire');
        $this->leave($user, '1.00');

        // What every paid call ends with. The row itself costs nothing here.
        static::getContainer()->get(RateLimitService::class)->recordUsage($user, 'MESSAGES', ['provider' => 'test', 'model' => 'test-model', 'zero_cost' => true, 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);

        $rows = $this->reloadRows($user);
        self::assertCount(1, $rows);
        self::assertSame(['paid', 'auto'], [$rows[0]['BSTATUS'], $rows[0]['BTRIGGER']]);
    }

    public function testAUsageRowOfAnAccountThatDidNotAgreeAsksNobody(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_auto_silent', 'subscription' => self::RUNNING, 'reload' => ['amount_eur' => 20, 'auto' => false]]);
        $this->leave($user, '0.00');

        static::getContainer()->get(RateLimitService::class)->recordUsage($user, 'MESSAGES', ['provider' => 'test', 'model' => 'test-model', 'zero_cost' => true, 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);

        self::assertSame([], $this->reloadRows($user));
        self::assertSame([], $this->gateway->calls);
    }

    /** An EDU account that agreed to automatic reloads of 20 euros under its running subscription. */
    private function agreed(string $customerId, ?string $language = null): User
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => $customerId, 'subscription' => self::RUNNING, 'reload' => self::AGREED]);
        if (null !== $language) {
            $user->applySignupLanguage($language);
            static::getContainer()->get(EntityManagerInterface::class)->flush();
        }

        return $user;
    }

    /** Writes usage for $user so that exactly $euros of the included budget are left. */
    private function leave(User $user, string $euros): void
    {
        $plan = static::getContainer()->get(SubscriptionRepository::class)->findOneBy(['level' => 'EDU']);
        self::assertNotNull($plan);
        $included = (float) $plan->getCostBudgetMonthly();
        self::assertGreaterThan(1.01, $included, 'the EDU plan of the test database has a budget');

        $this->spend($user, number_format($included - (float) $euros, 2, '.', ''));
    }

    /** One usage row of $euros for $user, now. */
    private function spend(User $user, string $euros): void
    {
        $this->connection->executeStatement(
            "INSERT INTO BUSELOG (BUSERID, BUNIXTIMES, BACTION, BPROVIDER, BMODEL, BTOKENS, BPROMPT_TOKENS, BCOMPLETION_TOKENS, BCACHED_TOKENS, BCACHE_CREATION_TOKENS, BESTIMATED, BCOST, BLATENCY, BSTATUS, BERROR, BMETADATA)
             VALUES (?, ?, 'MESSAGES', 'test', 'test-model', 10, 5, 5, 0, 0, 0, ?, 1, 'success', '', '{}')",
            [(int) $user->getId(), time(), $euros],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function budgetOf(User $user): array
    {
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $fresh = static::getContainer()->get(EntityManagerInterface::class)->find(User::class, (int) $user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return static::getContainer()->get(RateLimitService::class)->checkCostBudget($fresh);
    }

    private function autoReload(): AutoReload
    {
        // A request, and a worker between two messages, starts with an empty entity manager.
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        return static::getContainer()->get(AutoReload::class);
    }

    /** Writes one stored setting past the entity manager. Null removes the row. */
    private function store(string $name, ?string $value): void
    {
        [$group, $setting] = self::SETTINGS[$name];
        $this->connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [$group, $setting]);
        if (null !== $value) {
            $this->connection->executeStatement('INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)', [$group, $setting, $value]);
        }
        static::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * Every mail this test sent, in order.
     *
     * @return list<Email>
     */
    private function mails(): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn ($message): bool => $message instanceof Email));
    }

    private function mailTo(string $address): ?Email
    {
        foreach ($this->mails() as $mail) {
            foreach ($mail->getTo() as $to) {
                if ($to->getAddress() === $address) {
                    return $mail;
                }
            }
        }

        return null;
    }
}
