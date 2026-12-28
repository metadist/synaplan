<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use App\Repository\BillingReloadRepository;
use App\Repository\UserRepository;
use App\Service\Billing\Reload\ReloadAdmission;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Service\Billing\Reload\ReloadCharger;
use App\Service\Billing\Reload\ReloadCredit;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\Reload\ReloadSettingsChange;
use App\Tests\Integration\Stripe\Mock\StripeSignatureHelper;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * What the reload tests share: an account with the payment details a test
 * needs, the rows of BBILLING_RELOADS as they are stored, a signed Stripe
 * event posted to the webhook, and the charging code on a clock of the
 * test's own.
 *
 * Every account made here is removed again by {@see forgetReloadAccounts()},
 * with its reload rows. Nothing in here calls Stripe: the events are signed
 * with the fake secret of the test environment.
 */
trait ReloadScene
{
    /** @var list<int> */
    private array $reloadAccounts = [];

    /**
     * A new account on $level with these payment details.
     *
     * @param array<string, mixed> $paymentDetails
     */
    private function reloadAccount(string $level, array $paymentDetails): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())
            ->setMail('reload-'.bin2hex(random_bytes(6)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('reload-'.bin2hex(random_bytes(6)))
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $user->setPaymentDetails($paymentDetails);
        $em->persist($user);
        $em->flush();
        $this->reloadAccounts[] = (int) $user->getId();

        return $user;
    }

    /**
     * The code that charges a reload, with the services of the container
     * and two things of the test's own: the payment provider and the clock.
     * A test that needs two attempts within one second, or an hour apart,
     * sets the clock itself.
     */
    private function reloadCharger(ReloadChargeGateway $gateway, ClockInterface $clock): ReloadCharger
    {
        $container = static::getContainer();
        $reloads = $container->get(BillingReloadRepository::class);

        return new ReloadCharger(
            $container->get(ReloadAdmission::class),
            $reloads,
            $container->get(UserRepository::class),
            $gateway,
            new ReloadCredit($reloads, $clock, new NullLogger()),
            $container->get(ReloadLimits::class),
            $container->get(ReloadSettingsChange::class),
            $clock,
            new NullLogger(),
            false,
        );
    }

    /** Removes the accounts of this test and their reloads. */
    private function forgetReloadAccounts(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        foreach ($this->reloadAccounts as $id) {
            $connection->executeStatement('DELETE FROM BBILLING_RELOADS WHERE BUSERID = ?', [$id]);
            $user = $em->find(User::class, $id);
            if ($user instanceof User) {
                $em->remove($user);
            }
        }
        $em->flush();
        $this->reloadAccounts = [];
    }

    /**
     * The reloads of $user as they are stored, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function reloadRows(User $user): array
    {
        return static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT BID, BAMOUNT, BSTATUS, BTRIGGER, BOPEN, BSTRIPE_INVOICE_ID, BHOSTED_URL, BERROR_CODE FROM BBILLING_RELOADS WHERE BUSERID = ? ORDER BY BID',
            [(int) $user->getId()],
        );
    }

    /**
     * BPAYMENTDETAILS of $user as it is stored now.
     *
     * @return array<string, mixed>
     */
    private function storedDetails(User $user): array
    {
        $stored = static::getContainer()->get(Connection::class)->fetchOne('SELECT BPAYMENTDETAILS FROM BUSER WHERE BID = ?', [(int) $user->getId()]);
        $decoded = json_decode((string) $stored, true);

        return \is_array($decoded) ? $decoded : [];
    }

    /**
     * A Stripe invoice of a reload, as an event carries it.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function reloadInvoiceObject(string $invoiceId, User $user, int $reloadId, string $status, array $overrides = []): array
    {
        return array_merge([
            'id' => $invoiceId,
            'object' => 'invoice',
            'customer' => $user->getStripeCustomerId(),
            'status' => $status,
            'currency' => 'eur',
            'total' => 1000,
            'total_excluding_tax' => 1000,
            'hosted_invoice_url' => 'https://invoice.example.test/'.$invoiceId,
            'metadata' => ['type' => 'reload', 'user_id' => (string) $user->getId(), 'reload_id' => (string) $reloadId],
        ], $overrides);
    }

    /**
     * Posts one signed Stripe event to the webhook. Every call is a new
     * event to Stripe's idempotency check unless $eventId repeats one.
     *
     * @param array<string, mixed> $object
     */
    private function postStripeEvent(KernelBrowser $client, string $type, array $object, ?string $eventId = null): void
    {
        $payload = json_encode([
            'id' => $eventId ?? 'evt_'.bin2hex(random_bytes(8)),
            'object' => 'event',
            'api_version' => '2024-06-20',
            'created' => time(),
            'type' => $type,
            'livemode' => false,
            'data' => ['object' => $object],
        ], \JSON_THROW_ON_ERROR);

        $client->request('POST', '/api/v1/stripe/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => StripeSignatureHelper::header($payload, 'whsec_fakeWebhookSecretForTests'),
        ], content: $payload);
    }
}
