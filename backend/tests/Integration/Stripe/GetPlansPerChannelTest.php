<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stripe;

use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\SubscriptionRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\StripePriceMap;
use App\Service\Iap\IapPricingService;
use App\Tests\Trait\AuthenticatedTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Each channel lists the plans it can sell.
 *
 * The app adds `Synaplan Mobile V<major>.<minor>[.<patch>]` to its
 * User-Agent and buys through the store, so it gets the plans that have a
 * store product: Legacy Pro (the store product "Pro"), Team and Business.
 * Every other caller buys through Stripe and gets the plans that have a
 * Stripe price. Builds of the app that are already in the stores cannot be
 * changed, so the server answers for them.
 *
 * An account has one payer: the app offers nothing to an account that
 * Stripe or a partner bills.
 *
 * The price map and the store products of the booted kernel are replaced
 * before the first request, so the real route, controller and catalogue
 * answer for exactly the slots and products a test names. The database
 * writes are rolled back after each test (DAMA).
 */
final class GetPlansPerChannelTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    /** Every Stripe price slot filled, the slot of Legacy Pro included. */
    private const EVERY_SLOT = [
        'EDU' => 'price_test_edu',
        'CORE' => 'price_test_core',
        'PRO' => 'price_test_pro',
        'LPRO' => 'price_test_lpro',
        'TEAM' => 'price_test_team',
        'BUSINESS' => 'price_test_business',
    ];

    private const STORE_PRO = 'store_test_pro';
    private const STORE_TEAM = 'store_test_team';
    private const STORE_BUSINESS = 'store_test_business';

    private const APP_V62 = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Synaplan Mobile V6.2';

    /**
     * Team has a store product and no Stripe price: the web cannot sell it.
     * The store product of Legacy Pro does not put it on the web either.
     */
    public function testTheWebListsThePlansWithAStripePriceAndNeverLegacyPro(): void
    {
        $slots = array_diff_key(self::EVERY_SLOT, ['TEAM' => true]);

        $plans = $this->plans(null, $slots);

        self::assertSame(['EDU', 'CORE', 'PRO', 'BUSINESS'], array_column($plans['plans'], 'id'));
        foreach ($plans['plans'] as $plan) {
            self::assertNotNull($plan['stripePriceId'], $plan['id'].' is listed on the web with its Stripe price');
        }
        self::assertTrue($plans['stripeConfigured']);
        self::assertTrue($plans['iapConfigured']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function appUserAgents(): iterable
    {
        yield 'V6.2 inside a WebView User-Agent' => [self::APP_V62];
        yield 'V6.3.0 alone' => ['Synaplan Mobile V6.3.0'];
    }

    #[DataProvider('appUserAgents')]
    public function testTheAppListsThePlansWithAStoreProductLegacyProIncluded(string $userAgent): void
    {
        $plans = $this->plans($userAgent);

        self::assertSame(['LPRO', 'TEAM', 'BUSINESS'], array_column($plans['plans'], 'id'), 'No seat: the seats have no store product');
        $byId = array_column($plans['plans'], null, 'id');
        self::assertSame(self::STORE_PRO, $byId['LPRO']['iapProductId'], 'The store product "Pro" grants Legacy Pro');
        self::assertSame(self::STORE_TEAM, $byId['TEAM']['iapProductId']);
        self::assertSame(self::STORE_BUSINESS, $byId['BUSINESS']['iapProductId']);
        self::assertNull($byId['LPRO']['stripePriceId'], 'Legacy Pro never carries a Stripe price, though its slot holds one');
        self::assertFalse($byId['LPRO']['seat']);
        self::assertSame($this->storedNameOrNull('LPRO') ?? 'Legacy Pro', $byId['LPRO']['name'], 'The name comes from the plan row, as for every plan');
        self::assertGreaterThanOrEqual($byId['LPRO']['price'], $byId['LPRO']['appPrice'], 'The app never shows less than the web price');
        self::assertNotSame([], $byId['LPRO']['features']);
        self::assertTrue($plans['stripeConfigured']);
        self::assertTrue($plans['iapConfigured']);
    }

    public function testATeamRowAnOperatorDeactivatedIsInNeitherList(): void
    {
        $this->deactivateTeam();

        self::assertSame(['EDU', 'CORE', 'PRO', 'BUSINESS'], array_column($this->plans(null)['plans'], 'id'));
        self::assertSame(['LPRO', 'BUSINESS'], array_column($this->plans(self::APP_V62)['plans'], 'id'));
    }

    /**
     * Team and Business keep their Stripe price and their active row. The
     * variable alone takes them off the web, and the app sells them on.
     */
    public function testAPlanKeptForTheAppIsListedInTheAppAndNotOnTheWeb(): void
    {
        $this->keepForTheApp('team, business');

        self::assertSame(['EDU', 'CORE', 'PRO'], array_column($this->plans(null)['plans'], 'id'));
        $app = array_column($this->plans(self::APP_V62)['plans'], null, 'id');
        self::assertSame(['LPRO', 'TEAM', 'BUSINESS'], array_keys($app));
        self::assertSame(self::STORE_TEAM, $app['TEAM']['iapProductId']);
        self::assertNull($app['TEAM']['stripePriceId'], 'The app is not handed a price no checkout takes');
    }

    /**
     * The list is chosen by the User-Agent, which anyone can send. The
     * checkout is not: it refuses the plan whoever asks, before anything
     * reaches Stripe.
     */
    #[DataProvider('checkoutCallers')]
    public function testNoRequestCanBuyAPlanKeptForTheAppThroughStripe(?string $userAgent, int $status): void
    {
        $this->keepForTheApp('TEAM');
        self::ensureKernelShutdown();
        $client = static::createClient();
        $slots = new StripePriceMap(self::EVERY_SLOT);
        $client->getContainer()->set(StripePriceMap::class, $slots);
        $client->getContainer()->set(BillingService::class, new BillingService('sk_test_valid_key', $slots));
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->signIn($client, [])];
        if (null !== $userAgent) {
            $server['HTTP_USER_AGENT'] = $userAgent;
        }

        $client->request('POST', '/api/v1/subscription/checkout', server: $server, content: '{"planId":"TEAM"}');

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @return iterable<string, array{?string, int}>
     */
    public static function checkoutCallers(): iterable
    {
        yield 'the web' => [null, 400];
        yield 'a caller that says it is the app' => [self::APP_V62, 403];
    }

    public function testTheAppOffersNothingToAnAccountThatStripeBills(): void
    {
        $plans = $this->plans(self::APP_V62, account: [
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_plans_channel',
            'status' => 'active',
            'plan' => 'TEAM',
        ]);

        self::assertSame([], $plans['plans'], 'An account has one payer');
        self::assertTrue($plans['iapConfigured'], 'The channel is still set up');
    }

    /** Stripe still collects the open invoice: the store must not sell a second subscription. */
    public function testTheAppOffersNothingWhileStripeCollectsAnOpenInvoice(): void
    {
        $plans = $this->plans(self::APP_V62, account: [
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_plans_channel_past_due',
            'status' => 'past_due',
            'plan' => 'TEAM',
        ]);

        self::assertSame([], $plans['plans']);
    }

    public function testTheAppOffersNothingToAnAccountThatAPartnerBills(): void
    {
        $plans = $this->plans(self::APP_V62, account: [
            'source' => 'partner_test',
            'status' => 'active',
            'plan' => 'TEAM',
        ]);

        self::assertSame([], $plans['plans']);
    }

    public function testTheAppOffersTheStorePlansToAnAccountThatTheStoreBills(): void
    {
        $plans = $this->plans(self::APP_V62, account: [
            'source' => 'apple',
            'status' => 'active',
            'plan' => 'TEAM',
            'subscription_end' => time() + 86400,
        ]);

        self::assertSame(['LPRO', 'TEAM', 'BUSINESS'], array_column($plans['plans'], 'id'));
    }

    /** The payer decides what the app offers. The web lists its plans to every account. */
    public function testTheWebListsItsPlansToAnAccountThatStripeBills(): void
    {
        $plans = $this->plans(null, array_diff_key(self::EVERY_SLOT, ['TEAM' => true]), [
            'source' => 'stripe',
            'stripe_subscription_id' => 'sub_test_plans_channel_web',
            'status' => 'active',
            'plan' => 'BUSINESS',
        ]);

        self::assertSame(['EDU', 'CORE', 'PRO', 'BUSINESS'], array_column($plans['plans'], 'id'));
    }

    /**
     * The body of the plan list on an install with the given Stripe slots and
     * a store product for Legacy Pro, Team and Business.
     *
     * @param string|null               $userAgent null for the default User-Agent of the test client, a web caller
     * @param array<string, string>     $slots     level to Stripe price id
     * @param array<string, mixed>|null $account   the stored subscription of an account the request signs in with; null for a guest
     *
     * @return array{plans: list<array<string, mixed>>, stripeConfigured: bool, iapConfigured: bool}
     */
    private function plans(?string $userAgent, array $slots = self::EVERY_SLOT, ?array $account = null): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        // Nothing has asked for either service yet, so every service that needs one gets this one.
        $client->getContainer()->set(StripePriceMap::class, new StripePriceMap($slots));
        $client->getContainer()->set(IapPricingService::class, new IapPricingService(self::STORE_PRO, self::STORE_TEAM, self::STORE_BUSINESS));

        $server = null === $userAgent ? [] : ['HTTP_USER_AGENT' => $userAgent];
        if (null !== $account) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$this->signIn($client, $account);
        }
        $client->request('GET', '/api/v1/subscription/plans', server: $server);

        self::assertResponseIsSuccessful();
        /** @var array{plans: list<array<string, mixed>>, stripeConfigured: bool, iapConfigured: bool} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $body;
    }

    /**
     * Stores an account with the given subscription record and returns its access token.
     *
     * @param array<string, mixed> $subscription
     */
    private function signIn(KernelBrowser $client, array $subscription): string
    {
        $em = $client->getContainer()->get('doctrine')->getManager();
        $user = new User();
        $user->setMail('plans-channel-'.bin2hex(random_bytes(6)).'@test.synaplan.com');
        $user->setPw(password_hash('Test1234!', PASSWORD_BCRYPT));
        $user->setUserLevel('NEW');
        $user->setProviderId('local');
        $user->setCreated(date('YmdHis'));
        $user->setSubscriptionData($subscription);
        $em->persist($user);
        $em->flush();

        return $this->authenticateClient($client, $user);
    }

    /** The name on the plan row of a level, or null when the install has no row for it. */
    private function storedNameOrNull(string $level): ?string
    {
        $row = static::getContainer()->get(SubscriptionRepository::class)->findByLevelAnyState($level);

        return $row instanceof Subscription ? $row->getName() : null;
    }

    /** Stores the setting as an operator does; the rows of Team and Business stay active. */
    private function keepForTheApp(string $plans): void
    {
        self::ensureKernelShutdown();
        $connection = static::createClient()->getContainer()->get('doctrine')->getManager()->getConnection();
        $connection->executeStatement(
            'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)',
            [BillingSetting::GROUP, BillingSetting::APP_ONLY_PLANS->value, $plans],
        );
    }

    private function deactivateTeam(): void
    {
        self::ensureKernelShutdown();
        $connection = static::createClient()->getContainer()->get('doctrine')->getManager()->getConnection();
        $changed = $connection->executeStatement("UPDATE BSUBSCRIPTIONS SET BACTIVE = 0 WHERE BLEVEL = 'TEAM' AND BACTIVE = 1");
        self::assertSame(1, (int) $changed, 'The seeded Team row is active before the test');
    }
}
