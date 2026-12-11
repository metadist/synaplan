<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\Subscription;
use App\Entity\User;
use App\Service\Billing\BillingService;
use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadChargeGateway;
use App\Service\Billing\StripePriceMap;
use App\Tests\Support\ReloadScene;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The reloads the two charging routes refuse, `POST
 * /api/v1/subscription/reload/now` and `.../retry`: for each, the status
 * and the code the app reacts to, and that the payment provider was not
 * asked for anything a person could be charged for.
 *
 * An account another payer bills never gets a Stripe invoice (money rule
 * M7). An install without billing, a plan without a usage limit, and an
 * account without a reload amount have nothing to reload. And a customer
 * the provider cannot place for tax is told to give an address, with the
 * reload ended and its invoice taken back.
 *
 * The payment provider is {@see FakeReloadChargeGateway}, one instance for
 * the whole test, so every call can be read back.
 */
final class ReloadRefusalsTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use ReloadScene;

    private const NOW_URL = '/api/v1/subscription/reload/now';
    private const RETRY_URL = '/api/v1/subscription/reload/retry';
    private const SETTINGS_URL = '/api/v1/subscription/reload';

    private KernelBrowser $client;
    private FakeReloadChargeGateway $gateway;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        // One kernel for every request of a test, so the provider below keeps its invoices.
        $this->client->disableReboot();
        $this->gateway = new FakeReloadChargeGateway();
        static::getContainer()->set(ReloadChargeGateway::class, $this->gateway);
    }

    protected function tearDown(): void
    {
        $this->forgetReloadAccounts();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function payersThatAreNotStripe(): iterable
    {
        yield 'a partner' => ['partner'];
        yield 'a source this code does not know' => ['carrier_billing'];
    }

    #[DataProvider('payersThatAreNotStripe')]
    public function testAnAccountAnotherPayerBillsIsRefusedOnBothRoutes(string $source): void
    {
        $user = $this->signedIn('EDU', ['subscription' => ['source' => $source, 'status' => 'active', 'plan' => 'EDU']]);

        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $this->assertRefused(Response::HTTP_CONFLICT, 'PAYER_NOT_STRIPE');
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);
        $this->assertRefused(Response::HTTP_CONFLICT, 'PAYER_NOT_STRIPE');

        $this->assertNothingWasSent($user);
    }

    public function testAPlanWithoutAUsageLimitHasNothingToReload(): void
    {
        $user = $this->signedIn('EDU', ['stripe_customer_id' => 'cus_test_unlimited', 'subscription' => $this->running('EDU')]);
        $this->planBudget('EDU', '0.00');

        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $this->assertRefused(Response::HTTP_CONFLICT, 'RELOAD_PLAN_UNLIMITED');
        // A retry has no reload to ask about, and makes none.
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);
        $this->assertRefused(Response::HTTP_CONFLICT, 'NO_OPEN_RELOAD');

        $this->assertNothingWasSent($user);
    }

    public function testAnInstallWithoutBillingRefusesBothRoutes(): void
    {
        static::getContainer()->set(BillingService::class, new BillingService('', new StripePriceMap([])));
        $user = $this->signedIn('EDU', ['stripe_customer_id' => 'cus_test_billing_off', 'subscription' => $this->running('EDU')]);

        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $this->assertRefused(Response::HTTP_SERVICE_UNAVAILABLE, 'STRIPE_NOT_CONFIGURED');
        $this->post(self::RETRY_URL, ['amount_eur' => 10]);
        $this->assertRefused(Response::HTTP_SERVICE_UNAVAILABLE, 'STRIPE_NOT_CONFIGURED');

        $this->assertNothingWasSent($user);
    }

    public function testALevelWithoutADefaultReloadIsRefusedBeforeAnythingIsSent(): void
    {
        // Team has no default reload, and this account never paid: it has no Stripe customer.
        $user = $this->signedIn('TEAM', ['subscription' => $this->running('TEAM')]);

        $this->client->request('GET', self::SETTINGS_URL);
        self::assertNull($this->json()['amount_eur'], 'nothing chosen and no default');
        self::assertFalse($this->json()['replaces_topup']);

        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        $this->assertRefused(Response::HTTP_CONFLICT, 'RELOAD_AMOUNT_NOT_SET');

        $this->assertNothingWasSent($user);
    }

    public function testALevelWithoutADefaultReloadReloadsTheAmountItsPersonStored(): void
    {
        $user = $this->signedIn('TEAM', ['stripe_customer_id' => 'cus_test_team_opted_in', 'subscription' => $this->running('TEAM')]);

        // The person opts in: they store an amount of their own.
        $this->client->request('PUT', self::SETTINGS_URL, server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount_eur":40}');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(40, $this->json()['amount_eur']);

        $this->post(self::NOW_URL, ['amount_eur' => 40]);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('paid', $this->json()['state']);
        self::assertSame(40, $this->json()['credit_eur']);
        self::assertSame(4000, $this->gateway->callsOf('addItem')[0]['params']['amount']);
        self::assertSame(1, $this->gateway->payments());
        self::assertSame('paid', $this->reloadRows($user)[0]['BSTATUS']);
    }

    public function testACustomerTheProviderCannotPlaceForTaxIsToldToGiveAnAddress(): void
    {
        $user = $this->signedIn('EDU', ['stripe_customer_id' => 'cus_test_no_address', 'subscription' => $this->running('EDU')]);
        $this->gateway->taxLocationMissing = true;

        $this->post(self::NOW_URL, ['amount_eur' => 10]);

        $this->assertRefused(Response::HTTP_CONFLICT, 'RELOAD_TAX_LOCATION_MISSING');
        $row = $this->reloadRows($user)[0];
        self::assertSame('void', $row['BSTATUS'], 'the reload ended');
        self::assertNull($row['BOPEN'], 'and the slot is free');
        self::assertCount(1, $this->gateway->callsOf('discard'), 'the draft was taken back');
        self::assertSame([], $this->gateway->callsOf('pay'), 'nothing was charged');

        // With an address at the provider the next click reloads.
        $this->gateway->taxLocationMissing = false;
        $this->post(self::NOW_URL, ['amount_eur' => 10]);
        self::assertSame('paid', $this->json()['state']);
        self::assertSame(1, $this->gateway->payments());
    }

    /**
     * A running Stripe subscription on $plan, as BPAYMENTDETAILS holds it.
     *
     * @return array<string, string>
     */
    private function running(string $plan): array
    {
        return ['source' => 'stripe', 'stripe_subscription_id' => 'sub_test_reload_refusals', 'status' => 'active', 'plan' => $plan];
    }

    /**
     * A new account on $level with these payment details, signed in.
     *
     * @param array<string, mixed> $paymentDetails
     */
    private function signedIn(string $level, array $paymentDetails): User
    {
        $user = $this->reloadAccount($level, $paymentDetails);
        $this->authenticateClient($this->client, $user);

        return $user;
    }

    /** Gives the plan of $level this included budget a month, for this test only. */
    private function planBudget(string $level, string $budget): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $plan = $em->getRepository(Subscription::class)->findOneBy(['level' => $level]);
        self::assertInstanceOf(Subscription::class, $plan, 'the test database has a plan for '.$level);
        $plan->setCostBudgetMonthly($budget);
        $em->flush();
    }

    private function assertRefused(int $status, string $code): void
    {
        self::assertSame($status, $this->client->getResponse()->getStatusCode());
        self::assertSame($code, $this->json()['code'] ?? null);
    }

    /** No call reached the payment provider, no reload was written, and no Stripe customer was made. */
    private function assertNothingWasSent(User $user): void
    {
        self::assertSame([], $this->gateway->calls, 'the payment provider was never asked');
        self::assertSame([], $this->reloadRows($user));
        if (!\array_key_exists('stripe_customer_id', $user->getPaymentDetails())) {
            self::assertArrayNotHasKey('stripe_customer_id', $this->storedDetails($user), 'no Stripe customer was made for it');
        }
    }

    /** @param array<string, mixed> $body */
    private function post(string $url, array $body): void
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
}
