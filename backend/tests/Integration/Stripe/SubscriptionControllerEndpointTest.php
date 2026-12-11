<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stripe;

use App\Entity\User;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Integration tests for SubscriptionController endpoints that do NOT make
 * outbound calls to Stripe. Outbound-call tests live in
 * SubscriptionControllerStripeOutboundTest; webhook-driven tests in
 * StripeWebhookControllerTest.
 *
 * Covered here:
 *   - GET  /api/v1/subscription/plans          — public plan catalogue
 *   - GET  /api/v1/subscription/status         — drives SubscriptionView.vue
 *   - POST /api/v1/subscription/checkout       — 400 path for invalid planId
 *
 * The status endpoint is the single contract the frontend reads when
 * rendering subscription state, so we pin both the "no subscription" and
 * "active subscription with paymentFailed flag" shapes — that flag exists
 * in the API response today even though the UI ignores it (tracked as a
 * separate GitHub issue).
 */
class SubscriptionControllerEndpointTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private const PRICE_EDU = 'price_test_edu';
    private const PRICE_CORE = 'price_test_core';
    private const PRICE_PRO = 'price_1TestSuitePro';
    private const PRICE_TEAM = 'price_1TestSuiteTeam';
    private const PRICE_BUSINESS = 'price_1TestSuiteBusiness';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $user;
    private string $accessToken;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = $this->client->getContainer()->get('doctrine')->getManager();

        $this->user = new User();
        $this->user->setMail('subscription-endpoint-'.bin2hex(random_bytes(6)).'@test.synaplan.com');
        $this->user->setPw(password_hash('Test1234!', PASSWORD_BCRYPT));
        $this->user->setUserLevel('NEW');
        $this->user->setProviderId('local');
        $this->user->setCreated(date('YmdHis'));

        $this->em->persist($this->user);
        $this->em->flush();

        $this->accessToken = $this->authenticateClient($this->client, $this->user);
    }

    protected function tearDown(): void
    {
        if (isset($this->user) && $this->em->isOpen()) {
            $managed = $this->em->find(User::class, $this->user->getId());
            if ($managed) {
                $this->em->remove($managed);
                $this->em->flush();
            }
        }

        self::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testGetPlansReturnsEveryPlanThatIsSoldWithItsStripePriceId(): void
    {
        $this->client->request('GET', '/api/v1/subscription/plans');

        $this->assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->assertTrue($body['stripeConfigured'], 'Test env has real-shape Stripe price IDs configured');

        $byId = [];
        foreach ($body['plans'] as $plan) {
            $byId[$plan['id']] = $plan;
        }
        $this->assertSame(['EDU', 'CORE', 'PRO', 'TEAM', 'BUSINESS'], array_keys($byId), 'The seats first, lowest level first; Legacy Pro is never listed');

        $this->assertSame(self::PRICE_EDU, $byId['EDU']['stripePriceId']);
        $this->assertSame(self::PRICE_CORE, $byId['CORE']['stripePriceId']);
        $this->assertSame(self::PRICE_PRO, $byId['PRO']['stripePriceId']);
        $this->assertSame(self::PRICE_TEAM, $byId['TEAM']['stripePriceId']);
        $this->assertSame(self::PRICE_BUSINESS, $byId['BUSINESS']['stripePriceId']);

        // The names and prices of the seeded plan rows.
        $this->assertSame(['EDU', 'CORE', 'PRO', 'Team', 'Business'], array_column($body['plans'], 'name'));
        $this->assertSame([10.0, 30.0, 50.0, 49.95, 99.95], array_map('floatval', array_column($body['plans'], 'price')));

        // What each plan includes a month is the budget of its seeded row, sent as a number: a card shows no amount of its own.
        $this->assertSame([3.0, 10.0, 20.0], array_map(static fn (string $seat): float => (float) $byId[$seat]['includedBudget'], ['EDU', 'CORE', 'PRO']));
        foreach ($byId as $plan) {
            $this->assertArrayHasKey('includedBudget', $plan);
            $this->assertIsNumeric($plan['includedBudget']);
        }

        // No card says "Everything in Pro": Pro is Legacy Pro now and is not sold, and PRO is a seat.
        $this->assertNotContains('Everything in Pro', $byId['TEAM']['features']);
        $this->assertContains('API Access', $byId['TEAM']['features']);

        // API keys come with every paid level (PremiumFeatureGate), so each seat says so.
        foreach (['EDU', 'CORE', 'PRO'] as $seat) {
            $this->assertContains('API Access', $byId[$seat]['features']);
        }

        // The frontend renders these arrays verbatim; missing keys would break the cards.
        foreach ($byId as $plan) {
            $this->assertArrayHasKey('features', $plan);
            $this->assertNotEmpty($plan['features']);
            foreach ($plan['features'] as $line) {
                $this->assertDoesNotMatchRegularExpression('/[€$]|\bEUR\b/', $line, 'A feature line never states an amount');
            }
            $this->assertSame('EUR', $plan['currency']);
            $this->assertSame('month', $plan['interval']);
            // MOBILE-APP SEAM: in-app fallback = ASC/Play catalogue price
            // (IAP_STORE_PRICE_*), never below the web price, on a x.99 point.
            $this->assertArrayHasKey('appPrice', $plan);
            $this->assertGreaterThan($plan['price'], $plan['appPrice']);
            $this->assertEqualsWithDelta(0.99, fmod($plan['appPrice'], 1.0), 0.001, 'appPrice must sit on a x.99 store price point');
        }

        // The seats have no store product, so their in-app fallback is the
        // markup snap. The €24.99 point belongs to the store product "Pro",
        // which is Legacy Pro and is not listed.
        $this->assertSame(12.99, $byId['EDU']['appPrice']);
        $this->assertSame(38.99, $byId['CORE']['appPrice']);
        $this->assertSame(64.99, $byId['PRO']['appPrice']);
        $this->assertSame(64.99, $byId['TEAM']['appPrice']);
        $this->assertSame(129.99, $byId['BUSINESS']['appPrice']);
    }

    public function testGetSubscriptionStatusReturns401WhenUnauthenticated(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/subscription/status');

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testGetSubscriptionStatusForUserWithoutSubscription(): void
    {
        $this->client->request(
            'GET',
            '/api/v1/subscription/status',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$this->accessToken],
        );

        $this->assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->assertFalse($body['hasSubscription']);
        $this->assertSame('NEW', $body['plan']);
        // None of the subscription fields must leak when there's no subscription.
        $this->assertArrayNotHasKey('status', $body);
        $this->assertArrayNotHasKey('nextBilling', $body);
        $this->assertArrayNotHasKey('cancelAt', $body);
        $this->assertArrayNotHasKey('paymentFailed', $body);
    }

    public function testGetSubscriptionStatusReflectsPaymentFailedFlag(): void
    {
        $subscriptionId = 'sub_status_'.bin2hex(random_bytes(4));
        $nextBilling = time() + 30 * 86400;

        $details = $this->user->getPaymentDetails();
        $details['subscription'] = [
            'stripe_subscription_id' => $subscriptionId,
            'status' => 'past_due',
            'subscription_start' => time() - 86400,
            'subscription_end' => $nextBilling,
            'plan' => 'PRO',
            'payment_failed' => true,
            'payment_failed_at' => time() - 3600,
        ];
        $this->user->setPaymentDetails($details);
        $this->user->setUserLevel('PRO');
        $this->em->flush();

        $this->client->request(
            'GET',
            '/api/v1/subscription/status',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$this->accessToken],
        );

        $this->assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        // This is the contract the frontend (today incompletely) consumes:
        // — plan reflects the user level, NOT the cached subscription.plan
        // — paymentFailed surfaces the dunning state for the (planned) UI banner
        // — nextBilling is the period_end timestamp the SubscriptionView formats
        $this->assertTrue($body['hasSubscription']);
        $this->assertSame('PRO', $body['plan']);
        $this->assertSame('past_due', $body['status']);
        $this->assertSame($nextBilling, $body['nextBilling']);
        $this->assertTrue($body['paymentFailed']);
        $this->assertSame($subscriptionId, $body['stripeSubscriptionId']);
        $this->assertNull($body['cancelAt']);
    }

    public function testGetSubscriptionStatusExposesSourceAndManageUrlForStripe(): void
    {
        // Legacy-shape Stripe subscription (no explicit `source`): the unified
        // status must backfill source='stripe' and expose manageUrl=null (Stripe
        // is managed via the on-demand portal, not a static URL).
        $details = $this->user->getPaymentDetails();
        $details['subscription'] = [
            'stripe_subscription_id' => 'sub_src_'.bin2hex(random_bytes(4)),
            'status' => 'active',
            'subscription_end' => time() + 30 * 86400,
            'plan' => 'PRO',
            'cancel_at_period_end' => true,
        ];
        $this->user->setPaymentDetails($details);
        $this->user->setUserLevel('PRO');
        $this->em->flush();

        $this->client->request(
            'GET',
            '/api/v1/subscription/status',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$this->accessToken],
        );

        $this->assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        // MOBILE-APP SEAM (Epic 5.1) contract the app + web both read.
        $this->assertTrue($body['active']);
        $this->assertSame('PRO', $body['tier']);
        $this->assertSame('stripe', $body['source']);
        $this->assertNull($body['manageUrl']);
        $this->assertTrue($body['cancelAtPeriodEnd']);
    }

    public function testCheckoutBlocksWhenSubscriptionOwnedByAppStore(): void
    {
        // User already owns an ACTIVE subscription via native IAP (Apple). A web
        // Stripe checkout must be refused (block-cross) with a manage hint, and it
        // must short-circuit before any Stripe customer is created.
        $details = $this->user->getPaymentDetails();
        $details['subscription'] = [
            'source' => 'apple',
            'status' => 'active',
            'subscription_end' => time() + 30 * 86400,
            'plan' => 'PRO',
        ];
        $this->user->setPaymentDetails($details);
        $this->user->setUserLevel('PRO');
        $this->em->flush();

        $this->client->request(
            'POST',
            '/api/v1/subscription/checkout',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->accessToken,
            ],
            json_encode(['planId' => 'PRO'], JSON_THROW_ON_ERROR),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('SUBSCRIPTION_OWNED_BY_OTHER_CHANNEL', $body['code']);
        $this->assertSame('apple', $body['source']);
        $this->assertSame('https://apps.apple.com/account/subscriptions', $body['manageUrl']);

        // No Stripe customer must be created on the block-cross path.
        $this->em->refresh($this->user);
        $this->assertNull($this->user->getStripeCustomerId());
    }

    public function testGetBudgetReturns401WhenUnauthenticated(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/subscription/budget');

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testGetBudgetReturnsDocumentedShape(): void
    {
        $this->client->request(
            'GET',
            '/api/v1/subscription/budget',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$this->accessToken],
        );

        $this->assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);

        // This is the exact contract the frontend Zod schema
        // (GetSubscriptionBudgetResponseSchema) validates — keep it in lockstep
        // with the OpenAPI annotation on SubscriptionController::budget().
        foreach ([
            'allowed', 'used_cost', 'raw_cost', 'markup_percent', 'base_budget',
            'topups', 'budget', 'remaining', 'percent', 'period_start',
            'period_end', 'included_budget', 'credit_balance', 'reload',
            'gate_enabled', 'topup_step_eur', 'billing_enabled',
        ] as $key) {
            $this->assertArrayHasKey($key, $body, "budget response must expose '$key'");
        }

        $this->assertIsBool($body['allowed']);
        $this->assertIsBool($body['gate_enabled']);
        $this->assertIsBool($body['billing_enabled']);
        $this->assertIsInt($body['topup_step_eur']);
        $this->assertIsInt($body['period_start']);
        $this->assertIsInt($body['period_end']);
        // Money fields are serialised as strings (number_format) so the frontend
        // never has to worry about float rounding.
        $this->assertIsString($body['budget']);
        $this->assertIsString($body['remaining']);
        $this->assertIsString($body['included_budget']);
        $this->assertIsString($body['credit_balance']);
        // The reload is an object on a plan with a budget and null on one without.
        if (null !== $body['reload']) {
            $this->assertSame(['amount_eur', 'auto', 'state'], array_keys($body['reload']));
        }
    }

    public function testCheckoutIsBlockedForNativeClient(): void
    {
        // Anti-steering backstop: a native client (server-parsed UA) must never
        // reach Stripe web checkout, even with an otherwise valid plan. The guard
        // runs before plan validation, so a valid planId still returns 403.
        $this->client->request(
            'POST',
            '/api/v1/subscription/checkout',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->accessToken,
                'HTTP_USER_AGENT' => 'Synaplan Mobile V1.2.3 (iOS)',
            ],
            json_encode(['planId' => 'PRO'], JSON_THROW_ON_ERROR),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('NATIVE_CHANNEL_REQUIRES_IAP', $body['code']);

        // The block must short-circuit before any Stripe customer is created.
        $this->em->refresh($this->user);
        $this->assertNull($this->user->getStripeCustomerId());
    }

    public function testPortalIsBlockedForNativeClient(): void
    {
        // The billing portal is a Stripe web surface too — native clients manage
        // their subscription in the app store, so the portal must be refused.
        $this->client->request(
            'POST',
            '/api/v1/subscription/portal',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->accessToken,
                'HTTP_USER_AGENT' => 'Synaplan Mobile V1.2.3 (Android)',
            ],
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('NATIVE_CHANNEL_REQUIRES_IAP', $body['code']);
    }

    public function testCheckoutReturns400ForInvalidPlanId(): void
    {
        $this->client->request(
            'POST',
            '/api/v1/subscription/checkout',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->accessToken,
            ],
            json_encode(['planId' => 'ENTERPRISE'], JSON_THROW_ON_ERROR),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('Invalid plan', $body['error']);

        // The user must NOT have been linked to a Stripe customer when the
        // request is rejected up-front — the 400 path must short-circuit
        // before Customer::create runs.
        $this->em->refresh($this->user);
        $this->assertNull($this->user->getStripeCustomerId());
    }
}
