<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stripe;

use App\Entity\User;
use App\Module\Commerce\StripeBillingModule;
use App\Repository\SubscriptionRepository;
use App\Repository\UserLevelGrantRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\LegacyPriceSlot;
use App\Service\Billing\PlanAvailability;
use App\Service\Billing\StripePriceMap;
use App\Service\Iam\LevelGrantService;
use App\Service\Iam\LevelGrantSource;
use App\Tests\Integration\Stripe\Mock\StripeMockHttpClient;
use App\Tests\Integration\Stripe\Mock\StripeSignatureHelper;
use App\Tests\Support\BillingSettingsDoubles;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Money rule M1: every Stripe price id maps to exactly one level, on every
 * way a payment reaches the account.
 *
 * The three ways are the two webhook events that carry a subscription
 * (`customer.subscription.updated`, `invoice.payment_succeeded`) and the
 * sync the account holder can start. Each is driven through its real route
 * with the price slots of the test environment (`STRIPE_PRICE_<LEVEL>` in
 * `phpunit.xml.dist`). The price a Pro subscriber was on before the seats
 * sits in the LPRO slot and gives Legacy Pro on all three. A price in no
 * slot gives no level to an account that has none, and takes none from an
 * account whose Stripe grant holds one. A price in two slots sells nothing.
 * On an install that left the old Pro price in the PRO slot, a Legacy Pro
 * subscriber still keeps Legacy Pro on all three.
 *
 * Stripe itself is never called: the SDK's HTTP client is
 * {@see StripeMockHttpClient}.
 */
final class StripeEntitlementPriceMapTest extends WebTestCase
{
    use BillingSettingsDoubles;

    use AuthenticatedTestTrait;

    private const WEBHOOK_SECRET = 'whsec_fakeWebhookSecretForTests';

    /** The slots as `phpunit.xml.dist` sets them. */
    private const PRICES = [
        'EDU' => 'price_test_edu',
        'CORE' => 'price_test_core',
        'PRO' => 'price_1TestSuitePro',
        'LPRO' => 'price_test_lpro',
        'TEAM' => 'price_1TestSuiteTeam',
        'BUSINESS' => 'price_1TestSuiteBusiness',
    ];

    /** The price the Pro plan was sold at before the seats, on an install that left it in the PRO slot. */
    private const OLD_PRO_PRICE = 'price_test_old_pro';

    /** A price id that sits in no slot: the old id of a price an operator replaced. */
    private const PRICE_IN_NO_SLOT = 'price_test_not_in_a_slot';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private StripeMockHttpClient $stripeMock;
    private User $user;
    private string $customerId;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = $this->client->getContainer()->get('doctrine')->getManager();

        $this->stripeMock = new StripeMockHttpClient();
        ApiRequestor::setHttpClient($this->stripeMock);

        $this->customerId = 'cus_test_'.bin2hex(random_bytes(8));
        $this->user = new User();
        $this->user->setMail('price-map-'.bin2hex(random_bytes(6)).'@test.synaplan.com');
        $this->user->setPw(password_hash('Test1234!', PASSWORD_BCRYPT));
        $this->user->setUserLevel('NEW');
        $this->user->setProviderId('local');
        $this->user->setCreated(date('YmdHis'));
        $this->user->setStripeCustomerId($this->customerId);
        $this->em->persist($this->user);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());

        if (isset($this->user) && $this->em->isOpen()) {
            $this->em->getConnection()->executeStatement('DELETE FROM BUSER_LEVEL_GRANTS WHERE BUSERID = ?', [$this->user->getId()]);
            $managed = $this->em->find(User::class, $this->user->getId());
            if ($managed) {
                $this->em->remove($managed);
                $this->em->flush();
            }
        }

        self::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testTheTestEnvironmentFillsEverySlotWithItsOwnPrice(): void
    {
        $map = $this->client->getContainer()->get(StripePriceMap::class);

        self::assertSame(self::PRICES, $map->all());
        self::assertSame([], $map->shared());
    }

    public function testASubscriptionUpdateOnTheLegacyPriceKeepsLegacyPro(): void
    {
        $subscriptionId = $this->givenALegacyProSubscriber();
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'invoices/'.$invoiceId, $this->invoice($invoiceId, $subscriptionId));

        $this->postWebhook('customer.subscription.updated', $this->subscription($subscriptionId, self::PRICES['LPRO'], $invoiceId));

        self::assertResponseIsSuccessful();
        $this->assertLevel('LPRO');
    }

    public function testARenewalInvoiceOnTheLegacyPriceKeepsLegacyPro(): void
    {
        $subscriptionId = $this->givenALegacyProSubscriber();
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'subscriptions/'.$subscriptionId, $this->subscription($subscriptionId, self::PRICES['LPRO'], $invoiceId));

        $this->postWebhook('invoice.payment_succeeded', $this->invoice($invoiceId, $subscriptionId));

        self::assertResponseIsSuccessful();
        $this->assertLevel('LPRO');
    }

    public function testASyncOnTheLegacyPriceKeepsLegacyPro(): void
    {
        $subscriptionId = $this->givenALegacyProSubscriber();
        $this->expectSubscriptionList([$this->subscription($subscriptionId, self::PRICES['LPRO'], 'in_legacy_1')]);
        $this->stripeMock->expect('GET', 'invoices/in_legacy_1', $this->invoice('in_legacy_1', $subscriptionId));

        $body = $this->sync();

        self::assertSame('LPRO', $body['level']);
        $this->assertLevel('LPRO');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function seats(): iterable
    {
        yield 'EDU' => ['EDU'];
        yield 'CORE' => ['CORE'];
        yield 'PRO' => ['PRO'];
    }

    #[DataProvider('seats')]
    public function testThePriceOfASeatGivesThatSeat(string $seat): void
    {
        $subscriptionId = 'sub_test_'.bin2hex(random_bytes(4));
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'invoices/'.$invoiceId, $this->invoice($invoiceId, $subscriptionId));

        $this->postWebhook('customer.subscription.updated', $this->subscription($subscriptionId, self::PRICES[$seat], $invoiceId));

        self::assertResponseIsSuccessful();
        $this->assertLevel($seat);
    }

    public function testAPriceInNoSlotGivesNoLevel(): void
    {
        $subscriptionId = 'sub_test_'.bin2hex(random_bytes(4));
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'invoices/'.$invoiceId, $this->invoice($invoiceId, $subscriptionId));

        $this->postWebhook('customer.subscription.updated', $this->subscription($subscriptionId, self::PRICE_IN_NO_SLOT, $invoiceId));

        self::assertResponseIsSuccessful();
        $this->assertLevel('NEW');
    }

    /**
     * An operator who puts a new price id into a slot still has subscribers
     * on the old id. Their renewal arrives on a price that is in no slot
     * now. It gives no level, and it takes none: the grant, the level and
     * the plan of the record stay, and the record says the payment settled.
     */
    public function testARenewalOnAPriceInNoSlotKeepsTheLevelTheAccountHolds(): void
    {
        $subscriptionId = $this->givenALegacyProSubscriber();
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'subscriptions/'.$subscriptionId, $this->subscription($subscriptionId, self::PRICE_IN_NO_SLOT, $invoiceId));

        $this->postWebhook('invoice.payment_succeeded', $this->invoice($invoiceId, $subscriptionId));

        self::assertResponseIsSuccessful();
        $this->assertLevel('LPRO');
        $this->assertStripeGrant('LPRO', $subscriptionId);
        self::assertTrue($this->record()['settled']);
    }

    public function testASubscriptionUpdateOnAPriceInNoSlotKeepsTheLevelTheAccountHolds(): void
    {
        $subscriptionId = $this->givenALegacyProSubscriber();
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'invoices/'.$invoiceId, $this->invoice($invoiceId, $subscriptionId));

        $this->postWebhook('customer.subscription.updated', $this->subscription($subscriptionId, self::PRICE_IN_NO_SLOT, $invoiceId));

        self::assertResponseIsSuccessful();
        $this->assertLevel('LPRO');
        $this->assertStripeGrant('LPRO', $subscriptionId);
        self::assertTrue($this->record()['settled']);
    }

    /** The sync answers as for any paid subscription: the level held, the status of the subscription, and no "payment pending". */
    public function testASyncOnAPriceInNoSlotAnswersAsForAPaidSubscription(): void
    {
        $subscriptionId = $this->givenALegacyProSubscriber();
        $this->expectSubscriptionList([$this->subscription($subscriptionId, self::PRICE_IN_NO_SLOT, 'in_old_price_1')]);
        $this->stripeMock->expect('GET', 'invoices/in_old_price_1', $this->invoice('in_old_price_1', $subscriptionId));

        $body = $this->sync();

        self::assertSame('LPRO', $body['level']);
        self::assertSame('active', $body['status']);
        self::assertSame($subscriptionId, $body['subscriptionId']);
        $this->assertLevel('LPRO');
        $this->assertStripeGrant('LPRO', $subscriptionId);
        self::assertTrue($this->record()['settled']);
    }

    /** Without a Stripe grant there is nothing to keep: the sync of a price in no slot gives no level. */
    public function testASyncOnAPriceInNoSlotGivesNoLevelToAnAccountWithoutAGrant(): void
    {
        $subscriptionId = 'sub_test_'.bin2hex(random_bytes(4));
        $this->expectSubscriptionList([$this->subscription($subscriptionId, self::PRICE_IN_NO_SLOT, 'in_old_price_2')]);
        $this->stripeMock->expect('GET', 'invoices/in_old_price_2', $this->invoice('in_old_price_2', $subscriptionId));

        $body = $this->sync();

        self::assertSame('NEW', $body['level']);
        $this->assertLevel('NEW');
        self::assertSame([], $this->client->getContainer()->get(LevelGrantService::class)->views($this->reloaded()));
    }

    /**
     * An install that updated and left its variables as they were: the
     * price of the Pro plan of before is still in the PRO slot and the LPRO
     * slot is empty. The renewal of a Legacy Pro subscriber arrives on
     * that price. Level, grant and the plan of the record stay Legacy Pro.
     */
    public function testARenewalOnTheOldPriceLeftInTheProSlotKeepsLegacyPro(): void
    {
        $this->givenTheVariablesWereLeftAsTheyWere();
        $subscriptionId = $this->givenALegacyProSubscriber();
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'subscriptions/'.$subscriptionId, $this->subscription($subscriptionId, self::OLD_PRO_PRICE, $invoiceId));

        $this->postWebhook('invoice.payment_succeeded', $this->invoice($invoiceId, $subscriptionId));

        self::assertResponseIsSuccessful();
        $this->assertLevel('LPRO');
        $this->assertStripeGrant('LPRO', $subscriptionId);
        self::assertTrue($this->record()['settled']);
    }

    public function testASubscriptionUpdateOnTheOldPriceLeftInTheProSlotKeepsLegacyPro(): void
    {
        $this->givenTheVariablesWereLeftAsTheyWere();
        $subscriptionId = $this->givenALegacyProSubscriber();
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'invoices/'.$invoiceId, $this->invoice($invoiceId, $subscriptionId));

        $this->postWebhook('customer.subscription.updated', $this->subscription($subscriptionId, self::OLD_PRO_PRICE, $invoiceId));

        self::assertResponseIsSuccessful();
        $this->assertLevel('LPRO');
        $this->assertStripeGrant('LPRO', $subscriptionId);
        self::assertTrue($this->record()['settled']);
    }

    public function testASyncOnTheOldPriceLeftInTheProSlotKeepsLegacyPro(): void
    {
        $this->givenTheVariablesWereLeftAsTheyWere();
        $subscriptionId = $this->givenALegacyProSubscriber();
        $this->expectSubscriptionList([$this->subscription($subscriptionId, self::OLD_PRO_PRICE, 'in_old_pro_1')]);
        $this->stripeMock->expect('GET', 'invoices/in_old_pro_1', $this->invoice('in_old_pro_1', $subscriptionId));

        $body = $this->sync();

        self::assertSame('LPRO', $body['level']);
        self::assertSame('active', $body['status']);
        $this->assertLevel('LPRO');
        $this->assertStripeGrant('LPRO', $subscriptionId);
        self::assertTrue($this->record()['settled']);
    }

    /** Outside that one case the slots decide: an account without a Stripe grant of Legacy Pro gets what the slot says. */
    public function testWithTheVariablesLeftAsTheyWereAnAccountWithoutLegacyProIsMappedByTheSlots(): void
    {
        $this->givenTheVariablesWereLeftAsTheyWere();
        $subscriptionId = 'sub_test_'.bin2hex(random_bytes(4));
        $invoiceId = 'in_'.bin2hex(random_bytes(4));
        $this->stripeMock->expect('GET', 'invoices/'.$invoiceId, $this->invoice($invoiceId, $subscriptionId));

        $this->postWebhook('customer.subscription.updated', $this->subscription($subscriptionId, self::OLD_PRO_PRICE, $invoiceId));

        self::assertResponseIsSuccessful();
        $this->assertLevel('PRO');
    }

    public function testCoreOutranksEduWhenBothAreSettled(): void
    {
        $edu = 'sub_test_edu_'.bin2hex(random_bytes(4));
        $core = 'sub_test_core_'.bin2hex(random_bytes(4));
        $this->expectSubscriptionList([
            $this->subscription($core, self::PRICES['CORE'], 'in_core_1'),
            $this->subscription($edu, self::PRICES['EDU'], 'in_edu_1'),
        ]);
        $this->stripeMock->expect('GET', 'invoices/in_core_1', $this->invoice('in_core_1', $core));
        $this->stripeMock->expect('GET', 'invoices/in_edu_1', $this->invoice('in_edu_1', $edu));

        $body = $this->sync();

        self::assertSame('CORE', $body['level']);
        self::assertSame($core, $body['subscriptionId']);
        $this->assertLevel('CORE');
    }

    /**
     * Legacy Pro ranks above the new PRO, so an account that holds both
     * keeps what it had.
     */
    public function testLegacyProOutranksTheNewProWhenBothAreSettled(): void
    {
        $legacy = 'sub_test_legacy_'.bin2hex(random_bytes(4));
        $pro = 'sub_test_pro_'.bin2hex(random_bytes(4));
        $this->expectSubscriptionList([
            $this->subscription($legacy, self::PRICES['LPRO'], 'in_legacy_2'),
            $this->subscription($pro, self::PRICES['PRO'], 'in_pro_2'),
        ]);
        $this->stripeMock->expect('GET', 'invoices/in_legacy_2', $this->invoice('in_legacy_2', $legacy));
        $this->stripeMock->expect('GET', 'invoices/in_pro_2', $this->invoice('in_pro_2', $pro));

        $body = $this->sync();

        self::assertSame('LPRO', $body['level']);
        self::assertSame($legacy, $body['subscriptionId']);
    }

    /**
     * An operator who copies the Pro price into the LPRO slot instead of
     * moving it has one id in two slots. The map cannot say which level a
     * payment on it buys, so it names none, the module says what is wrong,
     * and nothing is sold until the slots are fixed.
     */
    public function testAPriceIdInTwoSlotsIsReportedAndSellsNothing(): void
    {
        $map = new StripePriceMap(['EDU' => 'price_test_edu', 'PRO' => 'price_test_shared', 'LPRO' => 'price_test_shared']);
        $billing = new BillingService('sk_test_valid_key', $map);

        self::assertSame(['price_test_shared' => ['PRO', 'LPRO']], $map->shared());
        self::assertNull($map->levelOf('price_test_shared'));
        self::assertSame('EDU', $map->levelOf('price_test_edu'), 'A price that sits in one slot keeps its level');

        self::assertTrue($billing->isEnabled(), 'Limits and budgets keep applying while the slots are wrong');
        $legacySlot = new LegacyPriceSlot($map, $this->createStub(UserLevelGrantRepository::class));
        $status = (new StripeBillingModule($billing, $map, $legacySlot, $this->appOnlyPlans(), 'sk_test_valid_key', 'whsec_test'))->status();
        self::assertFalse($status->healthy);
        self::assertSame('Stripe price id used twice: STRIPE_PRICE_PRO, STRIPE_PRICE_LPRO', $status->message);

        $plans = new PlanAvailability($billing, $this->createStub(SubscriptionRepository::class), $map, $legacySlot, $this->appOnlyPlans());
        self::assertFalse($plans->isPurchasable('EDU'));
        self::assertFalse($plans->isPurchasable('PRO'));
        self::assertNull($plans->checkoutPrice('EDU'));
    }

    /**
     * The price slots of an install that updated without touching its
     * variables: no slot for EDU, CORE or Legacy Pro, and the price of the
     * Pro plan of before where it always was. Storing the account in
     * setUp() already asked for the map, so the kernel is booted again and
     * the map is replaced before anything asks for it.
     */
    private function givenTheVariablesWereLeftAsTheyWere(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->getContainer()->set(StripePriceMap::class, new StripePriceMap([
            'PRO' => self::OLD_PRO_PRICE,
            'TEAM' => self::PRICES['TEAM'],
            'BUSINESS' => self::PRICES['BUSINESS'],
        ]));
        $this->em = $this->client->getContainer()->get('doctrine')->getManager();
        $user = $this->em->find(User::class, $this->user->getId());
        self::assertNotNull($user);
        $this->user = $user;
    }

    /** An account that paid for Pro before the seats: level, grant and record all read LPRO. */
    private function givenALegacyProSubscriber(): string
    {
        $subscriptionId = 'sub_test_legacy_'.bin2hex(random_bytes(4));
        $this->user->setPaymentDetails([
            'stripe_customer_id' => $this->customerId,
            'subscription' => [
                'source' => 'stripe',
                'stripe_subscription_id' => $subscriptionId,
                'status' => 'active',
                'subscription_start' => time() - 86400,
                'subscription_end' => time() + 30 * 86400,
                'plan' => 'LPRO',
                'settled' => true,
            ],
        ]);
        $this->client->getContainer()->get(LevelGrantService::class)->replace($this->user, LevelGrantSource::STRIPE, 'LPRO', $subscriptionId, null);
        $this->em->flush();
        self::assertSame('LPRO', $this->user->getUserLevel());

        return $subscriptionId;
    }

    private function assertLevel(string $level): void
    {
        $reloaded = $this->reloaded();
        self::assertSame($level, $reloaded->getUserLevel());
        self::assertSame($level, $reloaded->getPaymentDetails()['subscription']['plan'] ?? null, 'The subscription record names the same level');
    }

    /** The account holds a Stripe grant of this level for this subscription. */
    private function assertStripeGrant(string $level, string $subscriptionId): void
    {
        $grants = $this->client->getContainer()->get(LevelGrantService::class)->views($this->reloaded());

        self::assertCount(1, $grants);
        self::assertSame([LevelGrantSource::STRIPE, $level, $subscriptionId], [$grants[0]['source'], $grants[0]['level'], $grants[0]['reference']]);
    }

    /**
     * The stored subscription record of the account.
     *
     * @return array<string, mixed>
     */
    private function record(): array
    {
        return $this->reloaded()->getPaymentDetails()['subscription'] ?? [];
    }

    /** The browser rebooted the kernel for the request, so the row is read through the current entity manager. */
    private function reloaded(): User
    {
        $reloaded = $this->client->getContainer()->get('doctrine')->getManager()->find(User::class, $this->user->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    /**
     * @param list<array<string, mixed>> $subscriptions
     */
    private function expectSubscriptionList(array $subscriptions): void
    {
        $this->stripeMock->expect('GET', 'subscriptions', ['object' => 'list', 'has_more' => false, 'url' => '/v1/subscriptions', 'data' => $subscriptions]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sync(): array
    {
        $token = $this->authenticateClient($this->client, $this->user);
        $this->client->request('POST', '/api/v1/subscription/sync', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], '{}');
        self::assertResponseIsSuccessful();

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function subscription(string $id, string $priceId, string $latestInvoice): array
    {
        $now = time();

        return [
            'id' => $id,
            'object' => 'subscription',
            'customer' => $this->customerId,
            'status' => 'active',
            'latest_invoice' => $latestInvoice,
            'cancel_at_period_end' => false,
            'cancel_at' => null,
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_'.bin2hex(random_bytes(4)),
                    'object' => 'subscription_item',
                    'current_period_start' => $now,
                    'current_period_end' => $now + 30 * 86400,
                    'price' => ['id' => $priceId, 'object' => 'price'],
                ]],
            ],
        ];
    }

    /**
     * A paid invoice of the given subscription.
     *
     * @return array<string, mixed>
     */
    private function invoice(string $id, string $subscriptionId): array
    {
        return [
            'id' => $id,
            'object' => 'invoice',
            'customer' => $this->customerId,
            'subscription' => $subscriptionId,
            'status' => 'paid',
            'paid' => true,
            'amount_paid' => 1000,
            'amount_due' => 1000,
        ];
    }

    /**
     * @param array<string, mixed> $object
     */
    private function postWebhook(string $type, array $object): void
    {
        $payload = json_encode([
            'id' => 'evt_'.bin2hex(random_bytes(8)),
            'object' => 'event',
            'api_version' => '2024-06-20',
            'created' => time(),
            'type' => $type,
            'livemode' => false,
            'data' => ['object' => $object],
        ], \JSON_THROW_ON_ERROR);

        $this->client->request(
            'POST',
            '/api/v1/stripe/webhook',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => StripeSignatureHelper::header($payload, self::WEBHOOK_SECRET)],
            $payload,
        );
    }
}
