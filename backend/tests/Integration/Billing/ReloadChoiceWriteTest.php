<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Billing\Reload\ReloadChoice;
use App\Service\Billing\Reload\ReloadSettingsChange;
use App\Service\Billing\Reload\ReloadSettingsRejected;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Storing a person's reload choice changes the key `reload` in
 * BPAYMENTDETAILS and no other key. A Stripe webhook writes `subscription`
 * into the same column while the person is on the plan page, so a request
 * that wrote back the copy it loaded would undo the webhook.
 */
final class ReloadChoiceWriteTest extends KernelTestCase
{
    private const MAIL = 'reload-write@synaplan.internal';

    private const SUBSCRIPTION = ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_write', 'status' => 'active', 'subscription_end' => 1_800_000_000];

    private Connection $connection;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAChoiceStoredAfterAWebhookKeepsWhatTheWebhookWrote(): void
    {
        $user = $this->account(['stripe_customer_id' => 'cus_test_write', 'subscription' => self::SUBSCRIPTION]);

        // A webhook renews the subscription after this request loaded the account.
        $renewed = [...self::SUBSCRIPTION, 'subscription_end' => 1_802_592_000, 'cancel_at_period_end' => true];
        $this->writePastTheEntity($user, ['stripe_customer_id' => 'cus_test_write', 'subscription' => $renewed]);
        self::assertSame(1_800_000_000, $user->getPaymentDetails()['subscription']['subscription_end'], 'the request still holds its older copy');

        $choice = static::getContainer()->get(ReloadSettingsChange::class)->apply($user, 30, true);

        $stored = $this->stored($user);
        self::assertSame($renewed, $stored['subscription'], 'the webhook\'s write is still there');
        self::assertSame('cus_test_write', $stored['stripe_customer_id']);
        self::assertSame(30, $stored['reload']['amount_eur']);
        self::assertTrue($stored['reload']['auto']);
        self::assertSame('sub_test_write', $stored['reload']['consent_subscription_id']);
        self::assertTrue($choice->auto);

        // The loaded account is in step, so a later flush of this request writes nothing older back.
        self::assertSame($stored, $user->getPaymentDetails());
        $this->em->flush();
        self::assertSame($renewed, $this->stored($user)['subscription']);
    }

    public function testAnAccountWithoutPaymentDetailsGetsItsFirstKey(): void
    {
        $user = $this->account([]);
        self::assertSame('[]', $this->connection->fetchOne('SELECT BPAYMENTDETAILS FROM BUSER WHERE BID = ?', [(int) $user->getId()]), 'a new account holds an empty list');

        static::getContainer()->get(ReloadSettingsChange::class)->apply($user, 20, null);

        self::assertSame(['reload' => ['amount_eur' => 20]], $this->stored($user));
        self::assertSame(['reload' => ['amount_eur' => 20]], $user->getPaymentDetails());
    }

    public function testSwitchingOffStoresTheChoiceWithoutTheConsent(): void
    {
        $user = $this->account(['subscription' => self::SUBSCRIPTION]);
        $change = static::getContainer()->get(ReloadSettingsChange::class);
        $change->apply($user, 30, true);

        $change->apply($user, null, false);

        self::assertSame(['amount_eur' => 30, 'trigger_eur' => 1, 'max_per_period' => 5, 'auto' => false], $this->stored($user)['reload'], 'the key is replaced as a whole: no consent field is left behind');
        self::assertSame(self::SUBSCRIPTION, $this->stored($user)['subscription']);
    }

    /**
     * Two requests on the plan page: A loaded the account with the automatic
     * reload on, B switched it off, then A saves an amount only. A changes
     * the amount of the choice as the database holds it, so B's switch and
     * the withdrawn consent stay as B left them.
     */
    public function testAnAmountSavedAfterAnotherRequestSwitchedAutoOffKeepsItOff(): void
    {
        $consented = ['amount_eur' => 30, 'auto' => true, 'consent_at' => 1_796_990_000, 'consent_source' => 'plan_page', 'consent_subscription_id' => 'sub_test_write'];
        $user = $this->account(['subscription' => self::SUBSCRIPTION, 'reload' => $consented]);

        $this->writePastTheEntity($user, ['subscription' => self::SUBSCRIPTION, 'reload' => ['amount_eur' => 30, 'auto' => false]]);
        self::assertTrue($user->getPaymentDetails()['reload']['auto'], 'request A still holds its older copy');

        $choice = static::getContainer()->get(ReloadSettingsChange::class)->apply($user, 40, null);

        self::assertSame(['amount_eur' => 40, 'auto' => false], $this->stored($user)['reload'], 'the switch and the consent stay off');
        self::assertFalse($choice->auto);
        self::assertNull($choice->consentAt);
        self::assertSame($this->stored($user), $user->getPaymentDetails());
    }

    /**
     * A webhook moves the account to an app store after the request loaded
     * it. The amount is refused on the payer the database holds when the
     * change takes the lock, and nothing is stored.
     */
    public function testAnAmountIsRefusedWhenAWebhookMovedThePayerToAStoreFirst(): void
    {
        $user = $this->account(['subscription' => self::SUBSCRIPTION, 'reload' => ['amount_eur' => 30, 'auto' => false]]);
        $this->writePastTheEntity($user, [
            'subscription' => ['source' => 'apple', 'status' => 'active', 'original_transaction_id' => 'tx_test_moved_payer'],
            'reload' => ['amount_eur' => 30, 'auto' => false],
        ]);

        $refusal = $this->refusalOf(static fn (ReloadSettingsChange $change): ReloadChoice => $change->apply($user, 40, null));

        self::assertSame(ReloadSettingsRejected::PAYER_NOT_STRIPE, $refusal->errorCode);
        self::assertSame(409, $refusal->httpStatus);
        self::assertSame(['amount_eur' => 30, 'auto' => false], $this->stored($user)['reload']);
    }

    /**
     * A webhook marks the subscription's payment as not settled after the
     * request loaded the account. The consent is refused on what the
     * database holds when the change takes the lock.
     */
    public function testAConsentIsRefusedWhenAWebhookMarkedThePaymentUnsettledFirst(): void
    {
        $user = $this->account(['subscription' => self::SUBSCRIPTION, 'reload' => ['amount_eur' => 30, 'auto' => false]]);
        $this->writePastTheEntity($user, [
            'subscription' => [...self::SUBSCRIPTION, 'settled' => false],
            'reload' => ['amount_eur' => 30, 'auto' => false],
        ]);
        self::assertArrayNotHasKey('settled', $user->getPaymentDetails()['subscription'], 'the request still holds its older copy');

        $refusal = $this->refusalOf(static fn (ReloadSettingsChange $change): ReloadChoice => $change->apply($user, null, true));

        self::assertSame(ReloadSettingsRejected::NEEDS_SAVED_CARD, $refusal->errorCode);
        self::assertSame(['amount_eur' => 30, 'auto' => false], $this->stored($user)['reload'], 'no consent is stored');
    }

    public function testARefusedChangeLeavesTheStoredChoiceAsItWas(): void
    {
        $user = $this->account(['reload' => ['amount_eur' => 30, 'auto' => false]]);

        try {
            static::getContainer()->get(ReloadSettingsChange::class)->apply($user, 40, true);
            self::fail('An account without a subscription cannot switch the automatic reload on.');
        } catch (ReloadSettingsRejected $refusal) {
            self::assertSame(ReloadSettingsRejected::NEEDS_SAVED_CARD, $refusal->errorCode);
        }

        self::assertSame(['amount_eur' => 30, 'auto' => false], $this->stored($user)['reload'], 'the amount of the same request is not stored either');
    }

    public function testAnAccountIsStillFoundByItsStripeCustomerAfterAChoiceWasStored(): void
    {
        $customer = 'cus_test_'.bin2hex(random_bytes(6));
        $user = $this->account(['stripe_customer_id' => $customer, 'subscription' => self::SUBSCRIPTION]);

        static::getContainer()->get(ReloadSettingsChange::class)->apply($user, 30, null);

        // The lookup searches the text of the column, so the write must leave it in the form the lookup expects.
        $this->em->clear();
        $found = static::getContainer()->get(UserRepository::class)->findByStripeCustomerId($customer);
        self::assertSame($user->getId(), $found?->getId(), 'the next Stripe event must find the account');
    }

    public function testAnAccountIsStillFoundByItsStorePurchaseAfterAChoiceWasStored(): void
    {
        $purchase = 'tx_test_'.bin2hex(random_bytes(6));
        $user = $this->account(['subscription' => ['source' => 'apple', 'status' => 'active', 'original_transaction_id' => $purchase]]);

        static::getContainer()->get(UserRepository::class)->storePaymentDetail($user, 'reload', ['amount_eur' => 20]);

        $this->em->clear();
        $found = static::getContainer()->get(UserRepository::class)->findByIapPurchaseId($purchase);
        self::assertSame($user->getId(), $found?->getId(), 'the next store notification must find the account');
    }

    public function testOnlyAPlainKeyIsWritten(): void
    {
        $user = $this->account(['subscription' => self::SUBSCRIPTION]);

        $this->expectException(\InvalidArgumentException::class);

        static::getContainer()->get(UserRepository::class)->storePaymentDetail($user, 'subscription.status', ['x' => 1]);
    }

    /**
     * The test account, loaded through the entity manager as a request has it.
     *
     * @param array<string, mixed> $paymentDetails
     */
    private function account(array $paymentDetails): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['mail' => self::MAIL]);
        if (!$user instanceof User) {
            $user = (new User())
                ->setMail(self::MAIL)
                ->setType('WEB')
                ->setProviderId('reload-write')
                ->setUserLevel('PRO');
            $user->setCreated(date('YmdHis'));
            $user->setEmailVerified(true);
            $this->em->persist($user);
        }
        $user->setPaymentDetails($paymentDetails);
        $this->em->flush();

        return $user;
    }

    /**
     * The refusal $change ends with.
     *
     * @param \Closure(ReloadSettingsChange): mixed $change
     */
    private function refusalOf(\Closure $change): ReloadSettingsRejected
    {
        try {
            $change(static::getContainer()->get(ReloadSettingsChange::class));
        } catch (ReloadSettingsRejected $refusal) {
            return $refusal;
        }
        self::fail('The change was stored.');
    }

    /**
     * Writes the column the way another process does: the entity this test
     * holds does not see it.
     *
     * @param array<string, mixed> $paymentDetails
     */
    private function writePastTheEntity(User $user, array $paymentDetails): void
    {
        $this->connection->executeStatement(
            'UPDATE BUSER SET BPAYMENTDETAILS = ? WHERE BID = ?',
            [json_encode($paymentDetails, \JSON_THROW_ON_ERROR), (int) $user->getId()],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(User $user): array
    {
        $decoded = json_decode((string) $this->connection->fetchOne('SELECT BPAYMENTDETAILS FROM BUSER WHERE BID = ?', [(int) $user->getId()]), true);

        return \is_array($decoded) ? $decoded : [];
    }
}
