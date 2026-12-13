<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Billing\Reload\ReloadSettingsChange;
use App\Service\Billing\StripeEntitlement;
use App\Tests\Support\ReloadScene;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Stripe\Invoice;
use Stripe\Subscription;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The two ways BPAYMENTDETAILS is written, and what each leaves alone.
 *
 * A write of one key ({@see UserRepository::storePaymentDetail()}) keeps
 * the column in the form the account lookups search, so a Stripe webhook
 * still finds the account afterwards. A write of the whole column, which
 * is what every flush of a changed account is, takes the stored `reload`
 * along unless that write changes it: a webhook that loaded the account
 * before the person switched the automatic reload off does not switch it
 * back on.
 */
final class PaymentDetailWritesTest extends KernelTestCase
{
    use ReloadScene;

    private const SUBSCRIPTION = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_details', 'status' => 'active'];

    private Connection $connection;
    private EntityManagerInterface $em;
    private UserRepository $users;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->users = static::getContainer()->get(UserRepository::class);
    }

    protected function tearDown(): void
    {
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    public function testAnAccountIsStillFoundByItsStripeCustomerAfterOneKeyWasWritten(): void
    {
        $customer = 'cus_test_'.bin2hex(random_bytes(6));
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => $customer, 'subscription' => self::SUBSCRIPTION]);

        static::getContainer()->get(ReloadSettingsChange::class)->apply($user, 30, null);

        $this->em->clear();
        self::assertSame($user->getId(), $this->users->findByStripeCustomerId($customer)?->getId(), 'the next Stripe event must find the account');
    }

    public function testAnAccountIsStillFoundByItsStorePurchaseAfterOneKeyWasWritten(): void
    {
        $purchase = 'tx_test_'.bin2hex(random_bytes(6));
        $user = $this->reloadAccount('EDU', ['subscription' => ['source' => 'apple', 'status' => 'active', 'original_transaction_id' => $purchase]]);

        $this->users->storePaymentDetail($user, 'reload', ['amount_eur' => 20]);

        $this->em->clear();
        self::assertSame($user->getId(), $this->users->findByIapPurchaseId($purchase)?->getId());
    }

    public function testOneKeyCanHoldAPlainText(): void
    {
        $user = $this->reloadAccount('EDU', ['subscription' => self::SUBSCRIPTION, 'reload' => ['amount_eur' => 20]]);

        $this->users->storePaymentDetail($user, 'stripe_customer_id', 'cus_test_single_key');

        self::assertSame(
            ['subscription' => self::SUBSCRIPTION, 'reload' => ['amount_eur' => 20], 'stripe_customer_id' => 'cus_test_single_key'],
            $this->storedDetails($user),
        );
        self::assertSame('cus_test_single_key', $user->getStripeCustomerId(), 'the loaded account is in step');
        $this->em->clear();
        self::assertSame($user->getId(), $this->users->findByStripeCustomerId('cus_test_single_key')?->getId());
    }

    public function testAWriteOfTheWholeColumnDoesNotBringAnOlderReloadChoiceBack(): void
    {
        $consent = ['amount_eur' => 30, 'auto' => true, 'consent_at' => 1_797_000_000, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_details'];
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_guard', 'subscription' => self::SUBSCRIPTION, 'reload' => $consent]);

        // The person switches the automatic reload off after this request loaded the account.
        $this->writeReloadPastTheEntity($user, ['amount_eur' => 30, 'auto' => false]);
        self::assertTrue($user->getPaymentDetails()['reload']['auto'], 'the request still holds the consent');

        // A webhook handler changes the subscription and flushes the account.
        $details = $user->getPaymentDetails();
        $details['subscription']['status'] = 'past_due';
        $user->setPaymentDetails($details);
        $this->em->flush();

        $stored = $this->storedDetails($user);
        self::assertSame('past_due', $stored['subscription']['status'], 'the handler\'s own change is stored');
        self::assertSame(['amount_eur' => 30, 'auto' => false], $stored['reload'], 'the consent the person withdrew stays withdrawn');
        self::assertSame($stored['reload'], $user->getPaymentDetails()['reload'], 'the loaded account is in step');
    }

    public function testAWriteOfTheWholeColumnDoesNotDropAReloadChoiceItNeverSaw(): void
    {
        $user = $this->reloadAccount('EDU', ['stripe_customer_id' => 'cus_test_guard_new', 'subscription' => self::SUBSCRIPTION]);
        $this->writeReloadPastTheEntity($user, ['amount_eur' => 50]);

        $user->setStripeCustomerId('cus_test_guard_changed');
        $this->em->flush();

        $stored = $this->storedDetails($user);
        self::assertSame('cus_test_guard_changed', $stored['stripe_customer_id']);
        self::assertSame(['amount_eur' => 50], $stored['reload']);
    }

    public function testAWriteOfTheWholeColumnDoesNotRecreateAReloadChoiceThatWasRemoved(): void
    {
        $user = $this->reloadAccount('EDU', ['subscription' => self::SUBSCRIPTION, 'reload' => ['amount_eur' => 30]]);
        $this->connection->executeStatement("UPDATE BUSER SET BPAYMENTDETAILS = JSON_REMOVE(BPAYMENTDETAILS, '$.reload') WHERE BID = ?", [(int) $user->getId()]);

        $user->setStripeCustomerId('cus_test_guard_removed');
        $this->em->flush();

        self::assertArrayNotHasKey('reload', $this->storedDetails($user));
    }

    public function testAStripeSubscriptionRecordedOnAStaleAccountKeepsTheStoredChoice(): void
    {
        $consent = ['amount_eur' => 30, 'auto' => true, 'consent_at' => 1_797_000_000, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_details'];
        $user = $this->reloadAccount('NEW', ['stripe_customer_id' => 'cus_test_entitled', 'subscription' => self::SUBSCRIPTION, 'reload' => $consent]);
        $this->writeReloadPastTheEntity($user, ['amount_eur' => 30, 'auto' => false]);

        // What a webhook and the sync with Stripe both do: record the subscription and grant its level.
        $subscription = Subscription::constructFrom([
            'id' => 'sub_test_details',
            'status' => 'active',
            'items' => ['data' => [['price' => ['id' => 'price_test_edu'], 'current_period_start' => 1_797_000_000, 'current_period_end' => 1_799_592_000]]],
        ]);
        $settled = static::getContainer()->get(StripeEntitlement::class)->apply($user, $subscription, Invoice::constructFrom(['id' => 'in_test_entitled', 'status' => 'paid']));
        $this->em->flush();

        self::assertTrue($settled);
        $stored = $this->storedDetails($user);
        self::assertSame('EDU', $stored['subscription']['plan'], 'the subscription was recorded');
        self::assertSame(['amount_eur' => 30, 'auto' => false], $stored['reload'], 'and the consent stays withdrawn');
    }

    public function testAWriteThatChangesTheReloadChoiceItselfIsStored(): void
    {
        $user = $this->reloadAccount('EDU', ['subscription' => self::SUBSCRIPTION, 'reload' => ['amount_eur' => 30]]);

        $user->setPaymentDetails(['subscription' => self::SUBSCRIPTION, 'reload' => ['amount_eur' => 40]]);
        $this->em->flush();
        self::assertSame(['amount_eur' => 40], $this->storedDetails($user)['reload']);

        $user->setPaymentDetails(['subscription' => self::SUBSCRIPTION]);
        $this->em->flush();
        self::assertArrayNotHasKey('reload', $this->storedDetails($user), 'a write that removes the choice removes it');
    }

    /**
     * Stores a reload choice the way another request does, without the
     * loaded account learning of it.
     *
     * @param array<string, mixed> $choice
     */
    private function writeReloadPastTheEntity(User $user, array $choice): void
    {
        $this->connection->executeStatement(
            "UPDATE BUSER SET BPAYMENTDETAILS = JSON_COMPACT(JSON_SET(BPAYMENTDETAILS, '$.reload', JSON_EXTRACT(?, '$'))) WHERE BID = ?",
            [json_encode($choice, \JSON_THROW_ON_ERROR), (int) $user->getId()],
        );
    }
}
