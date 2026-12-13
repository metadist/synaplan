<?php

namespace App\Controller;

use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\SubscriptionRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PayFirst\PayFirstException;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripeEntitlement;
use App\Service\Billing\UsageTopup;
use App\Service\Billing\UsageTopupRejected;
use App\Service\Client\ClientContextResolver;
use App\Service\Http\ClientAddress;
use App\Service\Iap\IapPricingService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use OpenApi\Attributes as OA;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Subscription Management Controller
 * Handles subscription plans and Stripe checkout.
 *
 * Security:
 * - Rate limiting on checkout: per user and per client IP (`checkout_ip`
 *   limiter), so a flood of fresh accounts from one address is throttled too
 * - Authentication required for checkout/portal
 * - A paid tier is granted only for a settled payment ({@see StripeEntitlement})
 */
#[Route('/api/v1/subscription')]
#[OA\Tag(name: 'Subscription')]
class SubscriptionController extends AbstractController
{
    private const CHECKOUT_RATE_LIMIT_WINDOW = 60; // 1 minute
    private const CHECKOUT_RATE_LIMIT_MAX = 20; // max 20 checkout attempts per minute per user

    /** The one top-up a person can buy: €100 of usage for this period. */
    public const TOPUP_STEP_EUR = UsageTopup::AMOUNT_EUR;

    /**
     * Reference plan catalogue. Display name and price act as FALLBACKS for
     * installations whose BSUBSCRIPTIONS rows don't exist yet (the seeder
     * inserts them on `app:seed`); once a row exists, the operator-configured
     * DB values win. Feature bullets stay code-owned.
     *
     * The usage multipliers mirror the cost budgets configured on the
     * reference deployment (Free EUR 1 / Pro EUR 15 / Team EUR 40 /
     * Business EUR 80 per month). Never advertise absolute message, image,
     * video, or storage quantities here — plans are budget-based, so any
     * fixed count would be a false claim. Keep these bullets in sync with
     * the localized paywall copy (`SubscriptionPaywallModal.vue` +
     * `subscription.features.*` in the frontend i18n files).
     *
     * @var array<string, array{name: string, price: float, features: list<string>}>
     */
    private const PLAN_CATALOGUE = [
        'PRO' => [
            'name' => 'Pro',
            'price' => 19.95,
            'features' => [
                '15× more usage than the free plan',
                'Advanced AI Models',
                'Priority Support',
                'API Access',
            ],
        ],
        'TEAM' => [
            'name' => 'Team',
            'price' => 49.95,
            'features' => [
                'Everything in Pro',
                '40× more usage than the free plan',
                'Team Collaboration',
                'Custom Prompts',
            ],
        ],
        'BUSINESS' => [
            'name' => 'Business',
            'price' => 99.95,
            'features' => [
                'Everything in Team',
                '80× more usage than the free plan',
                'White-label Widgets',
                'Dedicated Support',
                'SLA Guarantee',
            ],
        ],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private UserRepository $userRepository,
        private SubscriptionRepository $subscriptionRepository,
        private LoggerInterface $logger,
        private CacheItemPoolInterface $cache,
        private string $stripeSecretKey,
        private StripeEntitlement $entitlement,
        private RateLimiterFactoryInterface $checkoutIpLimiter,
        private string $frontendUrl,
        private string $stripePaymentMethods,
        private BillingService $billingService,
        private IapPricingService $iapPricingService,
        private RateLimitService $rateLimitService,
        private ClientContextResolver $clientContextResolver,
        private PremiumFeatureGate $premiumFeatureGate,
        private bool $stripeAutomaticTaxEnabled = false,
    ) {
    }

    /**
     * Anti-steering backstop (Apple App Review 3.1.1 / Google Play Payments):
     * digital subscriptions inside the native apps MUST use In-App Purchase and
     * the app must not steer users to an external (Stripe) web checkout. The
     * frontend already routes native purchases to IAP and hides Stripe UI; this
     * is the SERVER-SIDE guarantee so a tampered or out-of-date native client
     * still cannot open a Stripe checkout, portal, or top-up.
     *
     * Safe default: only native clients (identified by the server-parsed
     * `Synaplan Mobile Vx.x` User-Agent) are blocked — web and self-host
     * behaviour is completely unchanged.
     */
    private function blockNativeStripeChannel(Request $request): ?JsonResponse
    {
        if (!$this->clientContextResolver->fromRequest($request)->isMobileApp) {
            return null;
        }

        $this->logger->warning('Blocked Stripe web-payment attempt from native client (anti-steering)');

        return $this->json([
            'error' => 'In-app purchases are handled through the app store on this device.',
            'code' => 'NATIVE_CHANNEL_REQUIRES_IAP',
        ], Response::HTTP_FORBIDDEN);
    }

    /**
     * Get available subscription plans.
     */
    #[Route('/plans', name: 'subscription_plans', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/subscription/plans',
        summary: 'Get available subscription plans',
        tags: ['Subscription']
    )]
    #[OA\Response(
        response: 200,
        description: 'List of subscription plans',
        content: new OA\JsonContent(
            required: ['plans', 'stripeConfigured', 'iapConfigured'],
            properties: [
                new OA\Property(
                    property: 'plans',
                    type: 'array',
                    items: new OA\Items(
                        required: ['id', 'name', 'price', 'appPrice', 'currency', 'interval', 'features'],
                        properties: [
                            new OA\Property(property: 'id', type: 'string', example: 'PRO'),
                            new OA\Property(property: 'name', type: 'string', example: 'Pro'),
                            new OA\Property(property: 'stripePriceId', type: 'string', nullable: true),
                            new OA\Property(
                                property: 'iapProductId',
                                type: 'string',
                                nullable: true,
                                description: 'Native in-app purchase product ID the app buys for this tier (Epic 5.5).',
                            ),
                            new OA\Property(
                                property: 'price',
                                type: 'number',
                                example: 19.95,
                                description: 'Operator-configured display price from BSUBSCRIPTIONS '
                                    .'(reference default when the plan row does not exist yet).',
                            ),
                            new OA\Property(
                                property: 'appPrice',
                                type: 'number',
                                example: 24.99,
                                description: 'Price when bought in the mobile app: the configured store '
                                    .'catalogue price (IAP_STORE_PRICE_*), or web price plus '
                                    .'IAP_PRICE_MARKUP_PERCENT snapped to the nearest x.99 point when no '
                                    .'fixed store price is set. The native app shows this as its '
                                    .'fallback; the store\'s own localized price wins once loaded. '
                                    .'The web NEVER shows this.',
                            ),
                            new OA\Property(property: 'currency', type: 'string', example: 'EUR'),
                            new OA\Property(property: 'interval', type: 'string', example: 'month'),
                            new OA\Property(
                                property: 'features',
                                type: 'array',
                                items: new OA\Items(type: 'string')
                            ),
                        ]
                    )
                ),
                new OA\Property(property: 'stripeConfigured', type: 'boolean'),
                new OA\Property(
                    property: 'iapConfigured',
                    type: 'boolean',
                    description: 'Whether native in-app purchase products are configured on this server.',
                ),
            ]
        )
    )]
    public function getPlans(): JsonResponse
    {
        $stripePriceIds = $this->entitlement->prices();

        $plans = [];
        foreach (self::PLAN_CATALOGUE as $tier => $defaults) {
            // Operator-configured display price/name from BSUBSCRIPTIONS wins;
            // the code catalogue is only the fallback for installs whose plan
            // rows don't exist yet (seeded on `app:seed`). A row deactivated by
            // the operator hides the plan from the public catalogue entirely.
            $subscription = $this->subscriptionRepository->findByLevelAnyState($tier);
            if (null !== $subscription && !$subscription->isActive()) {
                continue;
            }

            $price = null !== $subscription ? (float) $subscription->getPriceMonthly() : $defaults['price'];

            $plans[] = [
                'id' => $tier,
                'name' => null !== $subscription ? $subscription->getName() : $defaults['name'],
                'stripePriceId' => $this->billingService->isEnabled() ? $stripePriceIds[$tier] : null,
                // MOBILE-APP SEAM (Epic 5.5): the store product the app buys for this tier.
                'iapProductId' => $this->iapPricingService->productIdForTier($tier),
                'price' => $price,
                // MOBILE-APP SEAM: in-app price = ASC/Play catalogue price
                // (or markup snap as fallback). Shown ONLY by the native app
                // (store price wins once its catalogue is loaded); the web
                // always shows `price`.
                'appPrice' => $this->iapPricingService->appPriceForTier($tier, $price),
                'currency' => null !== $subscription ? $subscription->getCurrency() : 'EUR',
                'interval' => 'month',
                'features' => $defaults['features'],
            ];
        }

        return $this->json([
            'plans' => $plans,
            'stripeConfigured' => $this->billingService->isEnabled(),
            // MOBILE-APP SEAM (Epic 5.5): lets the app decide whether native IAP
            // is actually set up for this server before offering a purchase.
            'iapConfigured' => $this->iapPricingService->isConfigured(),
        ]);
    }

    /**
     * Create Stripe checkout session.
     */
    #[Route('/checkout', name: 'subscription_checkout', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/checkout',
        summary: 'Create Stripe checkout session',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['planId'],
            properties: [
                new OA\Property(property: 'planId', type: 'string', enum: AccountLevel::SELLABLE),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Checkout session created',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'sessionId', type: 'string'),
                new OA\Property(property: 'url', type: 'string'),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid plan')]
    #[OA\Response(response: 409, description: 'Subscription already owned by another channel (native IAP)')]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    #[OA\Response(response: 503, description: 'Stripe not configured')]
    public function createCheckoutSession(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        if (null !== ($blocked = $this->blockNativeStripeChannel($request))) {
            return $blocked;
        }

        // Rate limiting check
        if (!$this->checkCheckoutRateLimit($user, $request)) {
            $this->logger->warning('Checkout rate limit exceeded', [
                'user_id' => $user->getId(),
            ]);

            return $this->json([
                'error' => 'Too many checkout attempts. Please wait a minute and try again.',
                'code' => 'RATE_LIMIT_EXCEEDED',
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }

        // Check if Stripe is configured
        if (!$this->billingService->isEnabled()) {
            $this->logger->warning('Stripe checkout attempted but Stripe is not configured');

            return $this->json([
                'error' => 'Subscription service is currently unavailable. Please contact support.',
                'code' => 'STRIPE_NOT_CONFIGURED',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        // MOBILE-APP SEAM (Epic 5.2): block-cross. A subscription may be owned by
        // exactly one channel. If the user already has an ACTIVE subscription bought
        // through native IAP (Apple/Google), refuse to start a Stripe web checkout and
        // point them at the store where they bought it. Server-enforced so neither the
        // web nor the app can create a second, conflicting subscription.
        $existingSource = $user->getSubscriptionSource();
        if ($user->hasActiveSubscription()
            && null !== $existingSource
            && BillingService::SOURCE_STRIPE !== $existingSource) {
            return $this->json([
                'error' => 'You already have an active subscription managed by the app store. Please manage it there.',
                'code' => 'SUBSCRIPTION_OWNED_BY_OTHER_CHANNEL',
                'source' => $existingSource,
                'manageUrl' => $this->billingService->getManageUrl($existingSource),
            ], Response::HTTP_CONFLICT);
        }

        $data = json_decode($request->getContent(), true);
        $planId = $data['planId'] ?? null;

        $priceId = is_string($planId) ? ($this->entitlement->prices()[$planId] ?? null) : null;

        if (!$priceId) {
            return $this->json(['error' => 'Invalid plan'], Response::HTTP_BAD_REQUEST);
        }

        try {
            \App\Service\Billing\StripeApi::activate($this->stripeSecretKey);

            // Create or get Stripe customer
            $customerId = $this->getOrCreateStripeCustomer($user);

            // Checkout session config. What each flag does from our side; actual tax
            // compliance depends on Stripe Dashboard setup (Stripe Tax activation,
            // tax codes on products, tax registrations) and local legal review —
            // this code alone does not guarantee a compliant invoice.
            //
            //   - billing_address_collection: 'required'
            //       Stripe Checkout collects full name + billing address incl.
            //       ISO country code.
            //
            //   - customer_update.{name, address}: 'auto'
            //       Syncs the collected name + address back onto the Stripe
            //       Customer. Note: this OVERWRITES the existing values on the
            //       Customer object for every checkout, so shared / team-billing
            //       scenarios (multiple users, one Stripe Customer) need to be
            //       tested before relying on the stored address being stable.
            //
            //   - tax_id_collection.enabled: true
            //       Lets B2B customers enter their VAT ID / EIN / ABN. Stripe
            //       performs VIES lookups for EU VAT IDs.
            //
            //   - automatic_tax.enabled: env-toggled
            //       Delegates VAT/GST calculation to Stripe Tax. Off by default
            //       so deployments without Stripe Tax activated keep working.
            //
            // Note: Can't use both 'customer' and 'customer_email' - Stripe only allows one
            $paymentMethods = array_filter(array_map('trim', explode(',', $this->stripePaymentMethods)));
            $session = \Stripe\Checkout\Session::create([
                'customer' => $customerId,
                'allowed_payment_method_types' => $paymentMethods,
                'line_items' => [[
                    'price' => $priceId,
                    'quantity' => 1,
                ]],
                'mode' => 'subscription',
                'billing_address_collection' => 'required',
                'customer_update' => [
                    'name' => 'auto',
                    'address' => 'auto',
                ],
                'tax_id_collection' => [
                    'enabled' => true,
                ],
                'automatic_tax' => [
                    'enabled' => $this->stripeAutomaticTaxEnabled,
                ],
                'allow_promotion_codes' => true,
                'success_url' => $this->frontendUrl.'/subscription/success?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $this->frontendUrl.'/subscription/cancel',
                'client_reference_id' => (string) $user->getId(),
                'metadata' => [
                    'user_id' => (string) $user->getId(),
                    'plan' => $planId,
                ],
                'subscription_data' => [
                    'metadata' => [
                        'user_id' => (string) $user->getId(),
                        'plan' => $planId,
                    ],
                ],
            ]);

            $this->logger->info('Stripe checkout session created', [
                'user_id' => $user->getId(),
                'session_id' => $session->id,
                'plan' => $planId,
            ]);

            return $this->json([
                'sessionId' => $session->id,
                'url' => $session->url,
            ]);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $this->logger->error('Stripe API error during checkout', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
                'stripe_code' => $e->getStripeCode(),
                'stripe_param' => $e->getError()?->param ?? null,
            ]);

            // In dev mode, show the actual error for debugging
            $errorMessage = 'dev' === $_ENV['APP_ENV'] ? $e->getMessage() : 'Payment service error. Please try again later.';

            return $this->json([
                'error' => $errorMessage,
                'stripe_code' => $e->getStripeCode(),
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (\Exception $e) {
            $this->logger->error('Failed to create checkout session', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => 'Failed to create checkout session'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Current cost-budget status for the signed-in user (markup-aware), so the
     * UI can show remaining budget and decide whether to offer a top-up.
     */
    #[Route('/budget', name: 'subscription_budget', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/subscription/budget',
        summary: 'Get the signed-in user\'s current cost-budget status (incl. markup + top-ups)',
        security: [['Bearer' => []]],
        tags: ['Subscription'],
    )]
    #[OA\Response(
        response: 200,
        description: 'Budget status',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'allowed', type: 'boolean'),
                new OA\Property(property: 'used_cost', type: 'string', example: '0.00'),
                new OA\Property(property: 'raw_cost', type: 'string', example: '0.00'),
                new OA\Property(property: 'markup_percent', type: 'number', format: 'float', example: 10.0),
                new OA\Property(property: 'base_budget', type: 'string', example: '10.00'),
                new OA\Property(property: 'topups', type: 'string', example: '0.00'),
                new OA\Property(property: 'budget', type: 'string', example: '10.00'),
                new OA\Property(property: 'remaining', type: 'string', example: '10.00'),
                new OA\Property(property: 'percent', type: 'number', format: 'float', example: 0.0),
                new OA\Property(property: 'period_start', type: 'integer', format: 'int64'),
                new OA\Property(property: 'period_end', type: 'integer', format: 'int64'),
                new OA\Property(property: 'gate_enabled', type: 'boolean'),
                new OA\Property(property: 'topup_step_eur', type: 'integer', example: 100),
                new OA\Property(property: 'billing_enabled', type: 'boolean'),
            ],
        ),
    )]
    #[OA\Response(response: 401, description: 'Authentication required')]
    public function budget(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        $status = $this->rateLimitService->checkCostBudget($user);

        return $this->json([
            ...$status,
            'gate_enabled' => $this->premiumFeatureGate->isCostBudgetEnforced(),
            'topup_step_eur' => self::TOPUP_STEP_EUR,
            'billing_enabled' => $this->billingService->isEnabled(),
        ]);
    }

    #[Route('/topup', name: 'subscription_topup', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/topup',
        summary: 'Create a Stripe Checkout for one EUR 100 usage top-up',
        security: [['Bearer' => []]],
        tags: ['Subscription'],
    )]
    #[OA\RequestBody(
        required: false,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'steps', type: 'integer', example: 1, description: 'Only 1 is accepted. Any other count is refused.'),
            ],
        ),
    )]
    #[OA\Response(
        response: 200,
        description: 'Checkout session created',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'sessionId', type: 'string'),
                new OA\Property(property: 'url', type: 'string'),
                new OA\Property(property: 'steps', type: 'integer', example: 1),
                new OA\Property(property: 'total_eur', type: 'integer', example: 100),
            ],
        ),
    )]
    #[OA\Response(response: 400, description: 'A step count other than 1')]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    #[OA\Response(response: 503, description: 'Stripe not configured')]
    public function createTopupSession(
        Request $request,
        #[CurrentUser] ?User $user,
        UsageTopup $topups,
    ): JsonResponse {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }
        if (null !== ($denied = $this->denyTopup($request, $user))) {
            return $denied;
        }

        $data = json_decode($request->getContent(), true);
        $steps = is_array($data) && array_key_exists('steps', $data) ? (int) $data['steps'] : null;

        try {
            $topups->assertSingleStep($steps);
            \App\Service\Billing\StripeApi::activate($this->stripeSecretKey);

            return $this->json($topups->start($user, $this->getOrCreateStripeCustomer($user)));
        } catch (UsageTopupRejected $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->httpStatus);
        } catch (PayFirstException $e) {
            $this->logger->error('Stripe API error during top-up checkout', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => 'Payment service error. Please try again later.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    #[Route('/topup/confirm', name: 'subscription_topup_confirm', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/topup/confirm',
        summary: 'Confirm a usage top-up checkout and report whether the credit is recorded',
        security: [['Bearer' => []]],
        tags: ['Subscription'],
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', example: 'cs_test_a1b2c3'),
            ],
        ),
    )]
    #[OA\Response(
        response: 200,
        description: 'credited once the payment is recorded, pending until Stripe reports it paid',
        content: new OA\JsonContent(
            required: ['status', 'amount_eur'],
            properties: [
                new OA\Property(property: 'status', type: 'string', enum: ['credited', 'pending'], example: 'credited'),
                new OA\Property(property: 'amount_eur', type: 'integer', example: 100),
            ],
        ),
    )]
    #[OA\Response(response: 404, description: 'No such top-up for this account')]
    #[OA\Response(response: 503, description: 'Stripe not configured')]
    public function confirmTopup(
        Request $request,
        #[CurrentUser] ?User $user,
        UsageTopup $topups,
    ): JsonResponse {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }
        if (null !== ($denied = $this->denyTopup($request, $user))) {
            return $denied;
        }

        $data = json_decode($request->getContent(), true);
        $sessionId = is_array($data) ? (string) ($data['session_id'] ?? '') : '';

        try {
            return $this->json($topups->confirmForUser($user, $sessionId));
        } catch (UsageTopupRejected $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => $e->errorCode], $e->httpStatus);
        } catch (PayFirstException) {
            return $this->json(['error' => 'Payment service error. Please try again later.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    private function denyTopup(Request $request, User $user): ?JsonResponse
    {
        if (null !== ($blocked = $this->blockNativeStripeChannel($request))) {
            return $blocked;
        }
        if (!$this->checkCheckoutRateLimit($user, $request)) {
            return $this->json([
                'error' => 'Too many checkout attempts. Please wait a minute and try again.',
                'code' => 'RATE_LIMIT_EXCEEDED',
            ], Response::HTTP_TOO_MANY_REQUESTS);
        }
        if (!$this->billingService->isEnabled()) {
            return $this->json([
                'error' => 'Payment service is currently unavailable. Please contact support.',
                'code' => 'STRIPE_NOT_CONFIGURED',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return null;
    }

    /**
     * Get current subscription status.
     */
    #[Route('/status', name: 'subscription_status', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/subscription/status',
        summary: 'Get current subscription status',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\Response(
        response: 200,
        description: 'Subscription status',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'hasSubscription', type: 'boolean'),
                new OA\Property(
                    property: 'active',
                    type: 'boolean',
                    description: 'Unified entitlement truth: true when any channel has a currently-valid subscription.',
                ),
                new OA\Property(property: 'plan', type: 'string'),
                new OA\Property(property: 'tier', type: 'string', description: 'Alias of `plan` (the entitled tier).'),
                new OA\Property(
                    property: 'source',
                    type: 'string',
                    enum: ['stripe', 'apple', 'google'],
                    nullable: true,
                    description: 'The channel that owns the subscription. Web buys via Stripe; the app via Apple/Google IAP. Legacy Stripe subs report `stripe`.',
                ),
                new OA\Property(
                    property: 'manageUrl',
                    type: 'string',
                    nullable: true,
                    description: 'Where to manage the subscription for IAP channels (Apple/Google system settings). Null for Stripe — use POST /subscription/portal instead.',
                ),
                new OA\Property(
                    property: 'cancelAtPeriodEnd',
                    type: 'boolean',
                    description: 'True when the subscription is set to cancel at the end of the current period.',
                ),
                new OA\Property(property: 'status', type: 'string'),
                // `nextBilling` and `cancelAt` come from Stripe webhook
                // payloads which carry Unix timestamps as integers (seconds
                // since epoch). The previous OpenAPI annotation typed them
                // as `string` and a regen of the frontend Zod schema would
                // have generated a runtime parse mismatch — Copilot review
                // on PR #931 caught the drift before it shipped.
                new OA\Property(
                    property: 'nextBilling',
                    type: 'integer',
                    format: 'int64',
                    nullable: true,
                    description: 'Unix timestamp (seconds since epoch) of the next billing date, or null if not applicable.',
                ),
                new OA\Property(
                    property: 'cancelAt',
                    type: 'integer',
                    format: 'int64',
                    nullable: true,
                    description: 'Unix timestamp (seconds since epoch) when the cancellation takes effect, or null if not scheduled.',
                ),
                new OA\Property(property: 'stripeSubscriptionId', type: 'string', nullable: true),
                new OA\Property(
                    property: 'paymentFailed',
                    type: 'boolean',
                    description: 'True when Stripe declined the last invoice. The user keeps access during Stripe\'s smart-retry window but the SubscriptionView surfaces a dedicated warning so they can update their card before access is revoked (issue #856).',
                ),
            ]
        )
    )]
    public function getSubscriptionStatus(
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        $paymentDetails = $user->getPaymentDetails();
        $subscription = $paymentDetails['subscription'] ?? null;

        if (!$subscription) {
            return $this->json([
                'hasSubscription' => false,
                'active' => false,
                'plan' => $user->getUserLevel(),
                'tier' => $user->getUserLevel(),
                'source' => null,
                'manageUrl' => null,
            ]);
        }

        // MOBILE-APP SEAM (Epic 5.1): unified ACTIVE truth with an explicit owning
        // channel (`source`) and a per-channel `manageUrl`. Legacy Stripe subs report
        // `source: 'stripe'` via backfill-on-read; existing keys are kept unchanged so
        // the web client and its generated schema stay backward compatible.
        $source = $user->getSubscriptionSource();

        return $this->json([
            'hasSubscription' => true,
            'active' => $user->hasActiveSubscription(),
            'plan' => $user->getUserLevel(),
            'tier' => $user->getUserLevel(),
            'source' => $source,
            'manageUrl' => $this->billingService->getManageUrl($source),
            'status' => $subscription['status'] ?? 'unknown',
            'nextBilling' => $subscription['subscription_end'] ?? null,
            'cancelAt' => $subscription['cancel_at'] ?? null,
            'cancelAtPeriodEnd' => $subscription['cancel_at_period_end'] ?? false,
            'stripeSubscriptionId' => $subscription['stripe_subscription_id'] ?? null,
            'paymentFailed' => $subscription['payment_failed'] ?? false,
        ]);
    }

    /**
     * Sync subscription status from Stripe.
     * Useful when webhooks fail or for manual resync.
     */
    #[Route('/sync', name: 'subscription_sync', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/sync',
        summary: 'Sync subscription status from Stripe',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\Response(
        response: 200,
        description: 'Subscription synced',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'level', type: 'string'),
                new OA\Property(property: 'status', type: 'string'),
            ]
        )
    )]
    public function syncFromStripe(
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->billingService->isEnabled()) {
            return $this->json([
                'error' => 'Subscription service is currently unavailable.',
                'code' => 'STRIPE_NOT_CONFIGURED',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $customerId = $user->getStripeCustomerId();
        if (!$customerId) {
            return $this->json([
                'success' => true,
                'level' => $user->getUserLevel(),
                'status' => 'no_customer',
                'message' => 'No Stripe customer found',
            ]);
        }

        try {
            \App\Service\Billing\StripeApi::activate($this->stripeSecretKey);

            // Get all active subscriptions for this customer
            $subscriptions = \Stripe\Subscription::all([
                'customer' => $customerId,
                'status' => 'active',
                'limit' => 10,
            ]);

            if (empty($subscriptions->data)) {
                // Take back the Stripe grant while the record still says active.
                $this->entitlement->revokeStripe($user);
                $paymentDetails = $user->getPaymentDetails();
                if (isset($paymentDetails['subscription'])) {
                    $paymentDetails['subscription']['status'] = 'canceled';
                }
                $user->setPaymentDetails($paymentDetails);
                $this->em->flush();

                return $this->json([
                    'success' => true,
                    'level' => $user->getUserLevel(),
                    'status' => 'no_active_subscription',
                    'message' => 'No active subscription found in Stripe',
                ]);
            }

            // Only a settled payment counts. `active` alone is not enough: a
            // SEPA mandate is active while its first debit is still processing
            // (and may bounce), and this endpoint is callable by the account
            // holder — it must not hand out a tier the webhook withheld.
            $settled = $this->entitlement->highestSettled($subscriptions->data);
            if (null === $settled) {
                $pending = $subscriptions->data[0];
                $this->entitlement->apply($user, $pending, null);
                $this->em->flush();

                return $this->json([
                    'success' => true,
                    'level' => $user->getUserLevel(),
                    'status' => 'payment_pending',
                    'subscriptionId' => $pending->id,
                    'message' => 'The subscription exists but its payment has not settled yet',
                ]);
            }

            [$activeSubscription, $activeInvoice] = $settled;
            $this->entitlement->apply($user, $activeSubscription, $activeInvoice);
            $highestLevel = $user->getPaymentDetails()['subscription']['plan'] ?? 'NEW';
            $paymentDetails = $user->getPaymentDetails();
            $paymentDetails['subscription']['cancel_at_period_end'] = $activeSubscription->cancel_at_period_end ?? false;
            if (null !== ($activeSubscription->cancel_at ?? null)) {
                $paymentDetails['subscription']['cancel_at'] = $activeSubscription->cancel_at;
            }
            $user->setPaymentDetails($paymentDetails);

            $this->em->flush();

            $this->logger->info('Subscription synced from Stripe', [
                'user_id' => $user->getId(),
                'level' => $highestLevel,
                'subscription_id' => $activeSubscription->id,
            ]);

            return $this->json([
                'success' => true,
                'level' => $highestLevel,
                'status' => $activeSubscription->status ?? null,
                'subscriptionId' => $activeSubscription->id,
                'message' => 'Subscription synced successfully',
            ]);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $this->logger->error('Stripe API error during sync', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->json([
                'error' => 'Failed to sync from Stripe: '.$e->getMessage(),
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * Create Stripe Customer Portal session.
     */
    #[Route('/portal', name: 'subscription_portal', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/portal',
        summary: 'Create Stripe Customer Portal session',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\Response(
        response: 200,
        description: 'Portal session created',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'url', type: 'string'),
            ]
        )
    )]
    public function createPortalSession(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        if (null !== ($blocked = $this->blockNativeStripeChannel($request))) {
            return $blocked;
        }

        if (!$this->billingService->isEnabled()) {
            return $this->json([
                'error' => 'Subscription service is currently unavailable.',
                'code' => 'STRIPE_NOT_CONFIGURED',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            \App\Service\Billing\StripeApi::activate($this->stripeSecretKey);

            // Get customer ID from paymentDetails JSON
            $customerId = $user->getStripeCustomerId();

            if (!$customerId) {
                return $this->json(['error' => 'No active subscription found'], Response::HTTP_NOT_FOUND);
            }

            // Create portal session
            $session = \Stripe\BillingPortal\Session::create([
                'customer' => $customerId,
                'return_url' => $this->frontendUrl.'/subscription',
            ]);

            $this->logger->info('Stripe portal session created', [
                'user_id' => $user->getId(),
                'session_id' => $session->id,
            ]);

            return $this->json([
                'url' => $session->url,
            ]);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $this->logger->error('Stripe API error during portal creation', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->json([
                'error' => 'Payment service error. Please try again later.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        } catch (\Exception $e) {
            $this->logger->error('Failed to create portal session', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => 'Failed to create portal session'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Cancel subscription.
     */
    #[Route('/cancel', name: 'subscription_cancel', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/subscription/cancel',
        summary: 'Cancel current subscription',
        security: [['Bearer' => []]],
        tags: ['Subscription']
    )]
    #[OA\Response(response: 200, description: 'Subscription cancelled')]
    #[OA\Response(response: 404, description: 'No active subscription')]
    public function cancelSubscription(
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->billingService->isEnabled()) {
            return $this->json([
                'error' => 'Subscription service is currently unavailable.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $paymentDetails = $user->getPaymentDetails();
        $subscriptionId = $paymentDetails['subscription']['stripe_subscription_id'] ?? null;

        if (!$subscriptionId) {
            return $this->json(['error' => 'No active subscription found'], Response::HTTP_NOT_FOUND);
        }

        try {
            \App\Service\Billing\StripeApi::activate($this->stripeSecretKey);

            // Cancel at period end (user keeps access until end of billing period)
            $subscription = \Stripe\Subscription::update($subscriptionId, [
                'cancel_at_period_end' => true,
            ]);

            $paymentDetails['subscription']['cancel_at'] = $subscription->cancel_at;
            $paymentDetails['subscription']['status'] = 'canceling';
            $user->setPaymentDetails($paymentDetails);
            $this->em->flush();

            $this->logger->info('Subscription cancellation scheduled', [
                'user_id' => $user->getId(),
                'subscription_id' => $subscriptionId,
                'cancel_at' => $subscription->cancel_at,
            ]);

            return $this->json([
                'success' => true,
                'message' => 'Your subscription will be cancelled at the end of the current billing period.',
                'cancelAt' => $subscription->cancel_at,
            ]);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $this->logger->error('Stripe API error during cancellation', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->json([
                'error' => 'Failed to cancel subscription. Please try again or contact support.',
            ], Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * Rate limiting for checkout endpoint: per user (below) and per client IP
     * (`checkout_ip` limiter), because one address opening checkouts for many
     * fresh accounts is exactly the 2026-10-24 shape.
     */
    private function checkCheckoutRateLimit(User $user, Request $request): bool
    {
        $ip = ClientAddress::resolve($request) ?? 'unknown';
        if (!$this->checkoutIpLimiter->create($ip)->consume()->isAccepted()) {
            $this->logger->warning('Checkout per-IP limit reached', ['ip' => $ip, 'user_id' => $user->getId()]);

            return false;
        }

        $cacheKey = 'checkout_rate_'.$user->getId();

        $item = $this->cache->getItem($cacheKey);

        if (!$item->isHit()) {
            $item->set(1);
            $item->expiresAfter(self::CHECKOUT_RATE_LIMIT_WINDOW);
            $this->cache->save($item);

            return true;
        }

        $count = $item->get();
        if ($count >= self::CHECKOUT_RATE_LIMIT_MAX) {
            return false;
        }

        $item->set($count + 1);
        $this->cache->save($item);

        return true;
    }

    /**
     * Get or create Stripe customer for user.
     */
    private function getOrCreateStripeCustomer(User $user): string
    {
        \App\Service\Billing\StripeApi::activate($this->stripeSecretKey);

        // Check if customer ID exists in paymentDetails JSON
        $customerId = $user->getStripeCustomerId();

        if ($customerId) {
            // Verify customer still exists in Stripe (may have been deleted or wrong account)
            try {
                \Stripe\Customer::retrieve($customerId);

                return $customerId;
            } catch (\Stripe\Exception\InvalidRequestException $e) {
                // Customer doesn't exist anymore - clear it and create new one
                $this->logger->warning('Stripe customer not found, creating new one', [
                    'user_id' => $user->getId(),
                    'old_customer_id' => $customerId,
                    'error' => $e->getMessage(),
                ]);
                $customerId = null;
            }
        }

        // Create new Stripe customer, pre-filled with whatever tax-relevant
        // data the profile already has. Checkout's billing_address_collection
        // + customer_update will normalise and overwrite these during the
        // first paid checkout, so anything we send here is a best-effort seed.
        $customer = \Stripe\Customer::create($this->buildStripeCustomerPayload($user));

        // Save customer ID to paymentDetails JSON
        $user->setStripeCustomerId($customer->id);
        $this->em->flush();

        $this->logger->info('Stripe customer created', [
            'user_id' => $user->getId(),
            'stripe_customer_id' => $customer->id,
        ]);

        return $customer->id;
    }

    /**
     * Build a Stripe Customer create-payload from the user profile.
     *
     * Populates `email`, `name`, and (only when the profile's country looks
     * like a 2-letter ISO 3166-1 alpha-2 code) an `address`. The regex is
     * intentionally loose — it catches structurally-plausible codes and lets
     * Stripe be the authoritative validator. Obviously-wrong free-text
     * country names ("Germany", "DEU") are skipped so they don't 400 the
     * Customer.create call. Anything we send here is a best-effort seed;
     * Checkout's required billing_address_collection overwrites it with the
     * normalised, user-confirmed address on the first paid checkout.
     *
     * @return array{
     *   email: string,
     *   name?: string,
     *   address?: array<string, string>,
     *   metadata: array{user_id: string},
     * }
     */
    private function buildStripeCustomerPayload(User $user): array
    {
        $payload = [
            'email' => $user->getMail(),
            'metadata' => [
                'user_id' => (string) $user->getId(),
            ],
        ];

        $details = $user->getUserDetails();

        $firstName = trim((string) ($details['firstName'] ?? $details['first_name'] ?? ''));
        $lastName = trim((string) ($details['lastName'] ?? $details['last_name'] ?? ''));
        $companyName = trim((string) ($details['companyName'] ?? ''));

        $personalName = trim($firstName.' '.$lastName);
        if ('' !== $personalName) {
            $payload['name'] = $personalName;
        } elseif ('' !== $companyName) {
            $payload['name'] = $companyName;
        }

        $country = trim((string) ($details['country'] ?? ''));
        if (1 === preg_match('/^[A-Za-z]{2}$/', $country)) {
            $address = ['country' => strtoupper($country)];
            $street = trim((string) ($details['street'] ?? ''));
            $zip = trim((string) ($details['zipCode'] ?? ''));
            $city = trim((string) ($details['city'] ?? ''));
            if ('' !== $street) {
                $address['line1'] = $street;
            }
            if ('' !== $zip) {
                $address['postal_code'] = $zip;
            }
            if ('' !== $city) {
                $address['city'] = $city;
            }
            $payload['address'] = $address;
        }

        return $payload;
    }
}
