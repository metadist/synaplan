<?php

namespace App\Controller;

use App\DTO\RegisterRequest;
use App\Entity\User;
use App\Model\VerificationResendStatus;
use App\Repository\UserRepository;
use App\Repository\VerificationTokenRepository;
use App\Security\AccountAccess;
use App\Security\TimingDummyHash;
use App\Service\Auth\ImpersonationService;
use App\Service\Auth\NativeAuthHandoffService;
use App\Service\Auth\OidcAccessDeniedException;
use App\Service\Auth\OidcProviderUnavailableException;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\RegistrationConfig;
use App\Service\Auth\SignupBlockedException;
use App\Service\Auth\SignupProtection;
use App\Service\Auth\TokenService;
use App\Service\Auth\VerificationResendService;
use App\Service\Client\ClientContextResolver;
use App\Service\Email\InternalEmailService;
use App\Service\Email\MailerConfig;
use App\Service\Http\ClientAddress;
use App\Service\Iam\UserLifecycleService;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/api/v1/auth', name: 'api_auth_')]
#[OA\Tag(name: 'Authentication')]
class AuthController extends AbstractController
{
    public function __construct(
        private UserRepository $userRepository,
        private VerificationTokenRepository $tokenRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private TokenService $tokenService,
        private OidcTokenService $oidcTokenService,
        private InternalEmailService $internalEmailService,
        private SignupProtection $signupProtection,
        private ValidatorInterface $validator,
        private LoggerInterface $logger,
        private ImpersonationService $impersonationService,
        private ClientContextResolver $clientContextResolver,
        private NativeAuthHandoffService $handoffService,
        private UserLifecycleService $userLifecycleService,
        private RegistrationConfig $registrationConfig,
        private MailerConfig $mailerConfig,
        private VerificationResendService $verificationResend,
    ) {
    }

    /**
     * Build the Bearer-token payload returned to the native app in the login /
     * refresh JSON body.
     *
     * Web clients keep authenticating via the HttpOnly cookies that are still
     * set alongside this — only the native shell (cross-origin WebView, where
     * cookies are unreliable) consumes these tokens, storing them in secure
     * native storage to send as `Authorization: Bearer` (Epic 3). Detection is
     * via the server-confirmed User-Agent (ClientContextResolver); a spoofed UA
     * only ever receives tokens for the account it already authenticated as, so
     * there is no privilege gain.
     *
     * @return array{accessToken: string, refreshToken: string, tokenType: string, expiresIn: int}
     */
    private function nativeTokenPayload(string $accessToken, string $refreshToken): array
    {
        return [
            'accessToken' => $accessToken,
            'refreshToken' => $refreshToken,
            'tokenType' => 'Bearer',
            'expiresIn' => TokenService::ACCESS_TOKEN_TTL,
        ];
    }

    /**
     * First name from Personal Information (`BUSERDETAILS` JSON), or null until
     * the user sets one.
     *
     * The frontend replaces its in-memory user object wholesale with whatever
     * `user` payload the most recent auth response carried (login, refresh,
     * native exchange, …), so every endpoint that returns a `user` object MUST
     * include this field — omitting it here would silently erase an
     * already-displayed name on the next token refresh.
     */
    private function extractFirstName(User $user): ?string
    {
        $details = $user->getUserDetails();
        $firstName = trim((string) ($details['firstName'] ?? $details['first_name'] ?? ''));

        return '' !== $firstName ? $firstName : null;
    }

    /**
     * Login and every refresh branch (app, OIDC, impersonation recovery)
     * share this body so a leftover cookie cannot keep a blocked account
     * signed in after CookieTokenAuthenticator stopped claiming those routes.
     */
    private function accountSuspendedResponse(User $user, string $action): JsonResponse
    {
        $this->logger->warning($action.' blocked for suspended account', [
            'user_id' => $user->getId(),
        ]);

        return $this->json([
            'error' => 'Account suspended',
            'code' => AccountAccess::SUSPENDED,
            'message' => AccountAccess::SUSPENDED_MESSAGE,
        ], Response::HTTP_FORBIDDEN);
    }

    #[Route('/native/exchange', name: 'native_exchange', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/auth/native/exchange',
        summary: 'Exchange a native OAuth handoff token for Bearer tokens',
        description: 'Mobile clients call this after the system-browser OAuth flow returns a short-lived, single-purpose handoff token via the app deep link. Returns access/refresh tokens in the body (no cookies).',
        tags: ['Authentication']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['handoff'],
            properties: [
                new OA\Property(property: 'handoff', type: 'string', description: 'Signed handoff token from the OAuth deep link'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Bearer tokens issued')]
    #[OA\Response(response: 400, description: 'Missing handoff token')]
    #[OA\Response(response: 401, description: 'Invalid or expired handoff token')]
    public function nativeExchange(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        $handoff = is_array($body) && isset($body['handoff']) && is_string($body['handoff'])
            ? $body['handoff']
            : null;

        if (null === $handoff || '' === $handoff) {
            return new JsonResponse(['success' => false, 'error' => 'Missing handoff token'], Response::HTTP_BAD_REQUEST);
        }

        $userId = $this->handoffService->validate($handoff);
        if (null === $userId) {
            return new JsonResponse(['success' => false, 'error' => 'Invalid or expired handoff token'], Response::HTTP_UNAUTHORIZED);
        }

        $user = $this->userRepository->find($userId);
        if (!$user instanceof User || !$this->tokenService->maySignIn($user)) {
            return new JsonResponse(['success' => false, 'error' => 'Invalid or expired handoff token'], Response::HTTP_UNAUTHORIZED);
        }

        $accessToken = $this->tokenService->generateAccessToken($user);
        $refreshToken = $this->tokenService->generateRefreshToken($user, ClientAddress::resolve($request));

        $this->logger->info('Native OAuth handoff exchanged', ['user_id' => $user->getId()]);

        return new JsonResponse([
            'success' => true,
            'user' => [
                'id' => $user->getId(),
                'email' => $user->getMail(),
                'level' => $user->getUserLevel(),
                'emailVerified' => $user->isEmailVerified(),
                'isAdmin' => $user->isAdmin(),
                'memoriesEnabled' => $user->isMemoriesEnabled(),
                'accountStatus' => $user->getAccountStatus(),
                'firstName' => $this->extractFirstName($user),
            ],
            'tokens' => $this->nativeTokenPayload($accessToken, $refreshToken),
        ]);
    }

    #[Route('/register', name: 'register', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/auth/register',
        summary: 'Register a new user',
        description: 'Create a new user account and send verification email',
        tags: ['Authentication']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email', 'password'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'user@example.com'),
                new OA\Property(property: 'password', type: 'string', format: 'password', example: 'SecurePass123!'),
                new OA\Property(property: 'language', type: 'string', nullable: true, description: 'UI language used during signup (de, en, es, fr, tr). Stored before the verification email is sent.', example: 'de'),
                new OA\Property(property: 'challengeToken', type: 'string', nullable: true, description: 'Human-check token (Cloudflare Turnstile, or reCAPTCHA v3 as `recaptchaToken`). Required when the instance has a provider configured.'),
                new OA\Property(property: 'plan', type: 'string', nullable: true, description: 'Paid plan when registration mode is admission: a level this install sells, such as EDU, CORE or PRO.', example: 'CORE'),
                new OA\Property(property: 'code', type: 'string', nullable: true, description: 'Invitation code when registration mode is admission.'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Registration accepted. The same body is returned when the email already exists.',
        content: new OA\JsonContent(
            required: ['success', 'message', 'mailDelivered'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'mailDelivered', type: 'boolean', description: 'False when this install cannot send mail. Does not reveal whether the address was new.'),
            ]
        )
    )]
    #[OA\Response(response: 409, description: 'Email already registered')]
    #[OA\Response(response: 400, description: 'Validation error')]
    #[OA\Response(response: 403, description: 'Self-sign-up is off (SIGNUP_CLOSED), or this install only accepts new accounts through its public edge (SIGNUP_EDGE_REQUIRED). An existing account is not revealed.')]
    #[OA\Response(response: 429, description: 'Too many sign-ups from this connection (SIGNUP_RATE_LIMITED); Retry-After is set')]
    #[OA\Response(response: 503, description: 'Sign-up is paused by the operator and the request has no valid invitation code (SIGNUP_PAUSED)')]
    public function register(
        #[MapRequestPayload] RegisterRequest $dto,
        Request $request,
    ): JsonResponse {
        // #462: SSO-/OIDC-only instances refuse local sign-up server-side.
        if (!$this->registrationConfig->isEnabled()) {
            return $this->signupBlocked(SignupBlockedException::closed());
        }

        // Public edge gate first, then the human check (Turnstile or reCAPTCHA)
        // and the signup limits / pause switch. All answer with stable UI codes.
        try {
            $this->signupProtection->assertEdgeAllowed();
            if (!$this->signupProtection->verifyHuman(SignupProtection::tokenFromPayload($request->toArray()), 'register', ClientAddress::resolve($request))) {
                return $this->json(['error' => 'Verification failed. Please try again.', 'code' => 'SIGNUP_CHALLENGE_FAILED'], Response::HTTP_BAD_REQUEST);
            }
            $this->signupProtection->assertSignupAllowed(ClientAddress::resolve($request), $dto->code);
            $user = $this->userLifecycleService->createSignup(
                $dto->email, $dto->password, null !== $dto->language ? ['language' => $dto->language] : [],
                $dto->plan, $dto->code, ClientAddress::resolve($request),
            );
        } catch (SignupBlockedException $e) {
            return $this->signupBlocked($e);
        }
        if (!$user instanceof User) {
            return $this->json($this->registrationAccepted(), Response::HTTP_OK);
        }

        // Generate verification token
        $token = $this->tokenRepository->createToken($user, 'email_verification', 86400); // 24h

        $delivered = false;
        try {
            $delivered = $this->internalEmailService->sendVerificationEmail(
                $user->getMail(),
                $token->getToken(),
                $user->getLocale()
            );
        } catch (\Exception $e) {
            $this->logger->error('Failed to send verification email', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);
        }

        $this->logger->info('User registered', ['user_id' => $user->getId(), 'mail_delivered' => $delivered]);

        return $this->json($this->registrationAccepted(), Response::HTTP_OK);
    }

    private function signupBlocked(SignupBlockedException $e): JsonResponse
    {
        $headers = $e->getRetryAfterSeconds() > 0 ? ['Retry-After' => (string) $e->getRetryAfterSeconds()] : [];

        return $this->json(['error' => $e->getMessage(), 'code' => $e->getReasonCode()], $e->getHttpStatus(), $headers);
    }

    /**
     * Same shape for a new account, an existing address and a failed send:
     * `mailDelivered` only says whether this install can send mail at all.
     *
     * @return array{success: true, message: string, mailDelivered: bool}
     */
    private function registrationAccepted(): array
    {
        $mailDelivered = $this->mailerConfig->isConfigured();

        return [
            'success' => true, 'mailDelivered' => $mailDelivered,
            'message' => $mailDelivered
                ? 'If this email is not already registered, you will receive a verification email shortly.'
                : 'No verification email was sent. An administrator has to confirm the account before sign-in.',
        ];
    }

    #[Route('/login', name: 'login', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/auth/login',
        summary: 'User login',
        description: 'Authenticate user and receive auth cookies (HttpOnly)',
        tags: ['Authentication']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email', 'password'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'user@example.com'),
                new OA\Property(property: 'password', type: 'string', format: 'password', example: 'SecurePass123!'),
                new OA\Property(property: 'challengeToken', type: 'string', nullable: true, description: 'Human-check token (Turnstile, or reCAPTCHA v3 as `recaptchaToken`).'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Login successful - cookies set',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'user', type: 'object', properties: [
                    new OA\Property(property: 'id', type: 'integer', example: 123),
                    new OA\Property(property: 'email', type: 'string', example: 'user@example.com'),
                    new OA\Property(property: 'level', type: 'string', example: 'NEW'),
                    new OA\Property(property: 'isAdmin', type: 'boolean', example: false),
                    new OA\Property(property: 'memoriesEnabled', type: 'boolean', example: true),
                    new OA\Property(property: 'firstName', type: 'string', nullable: true, description: 'First name from Personal Information; null until the user sets it.', example: 'John'),
                    new OA\Property(property: 'mustChangePassword', type: 'boolean', description: 'The account still uses a password the deployment generated. Every API route except the password change is blocked until it is replaced.', example: false),
                    new OA\Property(property: 'language', type: 'string', nullable: true, description: 'Account language (de, en, es, fr, tr), or null when the account has none yet.', example: 'en'),
                ]),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Unknown address or wrong password; the answer does not tell which', content: new OA\JsonContent(required: ['error', 'code'], properties: [new OA\Property(property: 'error', type: 'string', example: 'Invalid credentials'), new OA\Property(property: 'code', type: 'string', example: 'INVALID_CREDENTIALS')]))]
    #[OA\Response(response: 429, description: 'Too many wrong passwords from this connection or for this address (LOGIN_RATE_LIMITED); see Retry-After')]
    #[OA\Response(response: 415, description: 'The body must be sent as application/json (AUTH_JSON_REQUIRED)')]
    #[OA\Response(
        response: 403,
        description: 'Email not verified (code EMAIL_NOT_VERIFIED, sent only after the password matched) or the account cannot sign in',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string'),
                new OA\Property(property: 'code', type: 'string', example: 'EMAIL_NOT_VERIFIED'),
                new OA\Property(property: 'message', type: 'string'),
            ]
        )
    )]
    public function login(Request $request): Response
    {
        // JSON only: a cross-site `text/plain` form could otherwise post valid
        // credentials and sign the visitor's browser in to the sender's account.
        if ('json' !== $request->getContentTypeFormat()) {
            return $this->json(['error' => 'Send the request as JSON.', 'code' => 'AUTH_JSON_REQUIRED'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $data = json_decode($request->getContent(), true);
        $email = $data['email'] ?? '';
        $password = $data['password'] ?? '';

        if (!$this->signupProtection->verifyHuman(SignupProtection::tokenFromPayload(is_array($data) ? $data : []), 'login', ClientAddress::resolve($request))) {
            return $this->json(['error' => 'Verification failed. Please try again.', 'code' => 'SIGNUP_CHALLENGE_FAILED'], Response::HTTP_BAD_REQUEST);
        }

        if (empty($email) || empty($password)) {
            return $this->json(['error' => 'Email and password required'], Response::HTTP_BAD_REQUEST);
        }

        $user = $this->userRepository->findOneBy(['mail' => $email]);

        // Same hashing work when the account has no password. Not a credential.
        $dummyHash = TimingDummyHash::LOGIN;

        // No such account, or one without a password yet (e.g. registered via
        // Google/GitHub only): answer after the same hashing work either way.
        if (!$user || null === $user->getPw()) {
            $dummy = new User();
            $dummy->setPw($dummyHash);
            $this->passwordHasher->isPasswordValid($dummy, $password);

            return $this->json(['error' => 'Invalid credentials', 'code' => 'INVALID_CREDENTIALS'], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->passwordHasher->isPasswordValid($user, $password)) {
            return $this->json(['error' => 'Invalid credentials', 'code' => 'INVALID_CREDENTIALS'], Response::HTTP_UNAUTHORIZED);
        }

        // Check email verification
        if (!$user->isEmailVerified()) {
            return $this->json([
                'error' => 'Email not verified', 'code' => 'EMAIL_NOT_VERIFIED',
                'message' => 'Please verify your email before logging in',
            ], Response::HTTP_FORBIDDEN);
        }

        // Suspended/banned accounts cannot sign in (Apple Guideline 1.2). A
        // pending-payment account may: it has to reach the checkout.
        if (!$this->tokenService->maySignIn($user)) {
            return $this->accountSuspendedResponse($user, 'Login');
        }

        // Generate tokens
        $accessToken = $this->tokenService->generateAccessToken($user);
        $refreshToken = $this->tokenService->generateRefreshToken($user, ClientAddress::resolve($request));

        $this->logger->info('User logged in', ['user_id' => $user->getId()]);

        // Create response with cookies
        $responseData = [
            'success' => true,
            'user' => [
                'id' => $user->getId(),
                'email' => $user->getMail(),
                'level' => $user->getUserLevel(),
                'emailVerified' => $user->isEmailVerified(),
                'isAdmin' => $user->isAdmin(),
                'memoriesEnabled' => $user->isMemoriesEnabled(),
                'accountStatus' => $user->getAccountStatus(),
                'firstName' => $this->extractFirstName($user),
                'mustChangePassword' => $user->mustChangePassword(),
                'language' => $user->getPreferredLanguage(),
            ],
        ];

        // Native shell can't rely on cross-origin cookies → also hand it the
        // tokens in the body so it can authenticate via Authorization: Bearer.
        if ($this->clientContextResolver->fromRequest($request)->isMobileApp) {
            $responseData['tokens'] = $this->nativeTokenPayload($accessToken, $refreshToken);
        }

        $response = new JsonResponse($responseData);

        // Add HttpOnly cookies. Defensive: also wipe any orphan impersonation
        // stash that survived from a previous user on this browser, so the
        // freshly logged-in account never inherits a banner pointing at
        // someone else's session.
        $this->tokenService->addAuthCookies($response, $accessToken, $refreshToken);
        $this->impersonationService->attachClearStashCookies($response);

        return $response;
    }

    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/auth/refresh',
        summary: 'Refresh access token',
        description: 'Use refresh token cookie to get a new access token. For OIDC users, refreshes against the identity provider. While impersonating, the impersonation-aware path mints a fresh impersonation access token for the target user without rotating any refresh token.',
        tags: ['Authentication']
    )]
    #[OA\Response(
        response: 200,
        description: 'Token refreshed - new access token cookie set',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Invalid or expired refresh token')]
    #[OA\Response(response: 403, description: 'Account suspended or banned')]
    #[OA\Response(response: 503, description: 'A sign-in partner gave no answer to the refresh (code OIDC_PROVIDER_UNAVAILABLE). The session is unchanged; try again.')]
    public function refresh(Request $request): Response
    {
        // Check if this is an OIDC user (has OIDC refresh token cookie)
        $oidcRefreshToken = $request->cookies->get(OidcTokenService::OIDC_REFRESH_COOKIE);
        $oidcProvider = $request->cookies->get(OidcTokenService::OIDC_PROVIDER_COOKIE);

        if ($oidcRefreshToken && $oidcProvider) {
            // OIDC user - refresh against the identity provider (Keycloak)
            return $this->refreshOidcTokens($request, $oidcRefreshToken, $oidcProvider);
        }

        // OIDC user without refresh token — fall through to internal app token refresh
        if (!$oidcRefreshToken && $oidcProvider) {
            $this->logger->debug('OIDC user has no refresh token, falling back to internal app token refresh', [
                'provider' => $oidcProvider,
            ]);
        }

        // Impersonation refresh path: when an admin is acting as another user
        // we have intentionally cleared the regular refresh cookie at start
        // time, so the only legitimate way to mint a fresh access token is
        // through the stash. The service re-issues an `impersonator_id`-
        // claimed access token for the target user without ever touching the
        // refresh token (the admin's original is left intact in the stash).
        if ($this->impersonationService->isImpersonating($request)) {
            return $this->refreshImpersonatedSession($request);
        }

        // Regular user - use our internal refresh token
        $refreshTokenString = $request->cookies->get(TokenService::REFRESH_COOKIE);

        // Native shell has no refresh cookie → it sends the token in the body.
        // JSON only, so a cross-site form cannot plant its session in a browser.
        if (!$refreshTokenString && 'json' === $request->getContentTypeFormat()) {
            $body = json_decode($request->getContent(), true);
            if (is_array($body) && isset($body['refreshToken']) && is_string($body['refreshToken'])) {
                $refreshTokenString = $body['refreshToken'];
            }
        }

        if (!$refreshTokenString) {
            return $this->json([
                'error' => 'No refresh token',
                'code' => 'NO_REFRESH_TOKEN',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $existingRefresh = $this->tokenService->validateRefreshToken($refreshTokenString);
        $refreshOwner = $existingRefresh?->getUser();
        if ($refreshOwner instanceof User && null !== AccountAccess::signIn($refreshOwner)) {
            return $this->tokenService->clearAuthCookies(
                $this->accountSuspendedResponse($refreshOwner, 'Refresh')
            );
        }

        $result = $this->tokenService->refreshTokens($refreshTokenString);

        if (!$result) {
            // Do not Set-Cookie-clear here. A failed refresh that started
            // before a concurrent login would otherwise wipe the cookies that
            // login just wrote, and the user lands back on /login as a guest.
            return new JsonResponse([
                'error' => 'Invalid or expired refresh token',
                'code' => 'INVALID_REFRESH_TOKEN',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $this->logger->info('Token refreshed', ['user_id' => $result['user']->getId()]);

        $responseData = [
            'success' => true,
            'user' => [
                'id' => $result['user']->getId(),
                'email' => $result['user']->getMail(),
                'level' => $result['user']->getUserLevel(),
                'emailVerified' => $result['user']->isEmailVerified(),
                'isAdmin' => $result['user']->isAdmin(),
                'memoriesEnabled' => $result['user']->isMemoriesEnabled(), 'accountStatus' => $result['user']->getAccountStatus(),
                'firstName' => $this->extractFirstName($result['user']),
            ],
        ];

        // Native shell consumes the rotated access token from the body (the
        // refresh token is unchanged — refreshTokens() does not rotate it).
        if ($this->clientContextResolver->fromRequest($request)->isMobileApp) {
            $responseData['tokens'] = $this->nativeTokenPayload($result['access_token'], $refreshTokenString);
        }

        $response = new JsonResponse($responseData);

        $response->headers->setCookie(
            $this->tokenService->createAccessCookie($result['access_token'])
        );
        // Sliding window: rewrite the refresh cookie so its Max-Age matches
        // the extended BTOKENS row. Without this the browser would still drop
        // the cookie after the original login TTL even though the DB row lives on.
        $response->headers->setCookie(
            $this->tokenService->createRefreshCookie($refreshTokenString)
        );

        return $response;
    }

    /**
     * Refresh the access token for an active impersonation session.
     *
     * Delegates to {@see ImpersonationService::issueRefreshedImpersonationAccessToken},
     * which validates the admin's stashed refresh token (DB-backed, 30d TTL),
     * recovers the impersonation target from the existing access cookie's
     * payload (signature-only verification — expiry is expected), and mints a
     * fresh impersonation access token. On failure we conservatively clear
     * both the auth cookies and the stash so the browser ends up in a clean
     * "logged out" state rather than half-authenticated.
     */
    private function refreshImpersonatedSession(Request $request): Response
    {
        $result = $this->impersonationService->issueRefreshedImpersonationAccessToken($request);

        if (!$result) {
            // A refresh that raced the cookie-swap can leave a valid admin stash
            // next to a plain admin access token. Recover the admin session
            // instead of wiping cookies (which logged the admin out).
            $recovered = $this->impersonationService->recoverAdminSessionFromStash($request);
            if ($recovered) {
                /** @var User $admin */
                $admin = $recovered['user'];

                $this->logger->info('Impersonation refresh recovered admin session', [
                    'admin_id' => $admin->getId(),
                ]);

                $response = new JsonResponse([
                    'success' => true,
                    'user' => [
                        'id' => $admin->getId(),
                        'email' => $admin->getMail(),
                        'level' => $admin->getUserLevel(),
                        'emailVerified' => $admin->isEmailVerified(),
                        'isAdmin' => $admin->isAdmin(),
                        'memoriesEnabled' => $admin->isMemoriesEnabled(), 'accountStatus' => $admin->getAccountStatus(),
                        'firstName' => $this->extractFirstName($admin),
                    ],
                ]);

                $response->headers->setCookie(
                    $this->tokenService->createAccessCookie($recovered['access_token'])
                );

                return $response;
            }

            $response = new JsonResponse([
                'error' => 'Impersonation session expired',
                'code' => 'IMPERSONATION_EXPIRED',
            ], Response::HTTP_UNAUTHORIZED);

            $this->tokenService->clearAuthCookies($response);
            $this->impersonationService->attachClearStashCookies($response);

            return $response;
        }

        /** @var User $target */
        $target = $result['user'];

        $this->logger->info('Impersonation token refreshed', [
            'target_user_id' => $target->getId(),
        ]);

        $response = new JsonResponse([
            'success' => true,
            'user' => [
                'id' => $target->getId(),
                'email' => $target->getMail(),
                'level' => $target->getUserLevel(),
                'emailVerified' => $target->isEmailVerified(),
                'isAdmin' => $target->isAdmin(),
                'memoriesEnabled' => $target->isMemoriesEnabled(), 'accountStatus' => $target->getAccountStatus(),
                'firstName' => $this->extractFirstName($target),
            ],
        ]);

        $response->headers->setCookie(
            $this->tokenService->createAccessCookie($result['access_token'])
        );

        return $response;
    }

    /**
     * End an OIDC session that the identity provider still considers valid
     * but this instance no longer admits. Same answer as a rejected refresh.
     */
    private function oidcSessionEnded(string $reason): JsonResponse
    {
        $this->logger->info($reason);

        $response = new JsonResponse([
            'error' => 'Session expired',
            'code' => 'OIDC_SESSION_EXPIRED',
            'message' => 'Your session has expired. Please log in again.',
        ], Response::HTTP_UNAUTHORIZED);

        $this->tokenService->clearAuthCookies($response);
        $this->oidcTokenService->clearOidcCookies($response);

        return $response;
    }

    /**
     * The provider refused the refresh (the person signed out there), the
     * provider is gone, or a sign-in partner's new token fails its checks
     * (the log names which). The session ends. A sign-in partner's session ends
     * whole: its app refresh token is spent too, so a kept copy does not
     * bring the session back.
     */
    private function oidcRefreshRejected(Request $request, string $provider): JsonResponse
    {
        $this->logger->info('OIDC refresh rejected - user logged out from provider', [
            'provider' => $provider,
        ]);

        $appRefresh = $request->cookies->get(TokenService::REFRESH_COOKIE);
        if (str_starts_with($provider, OidcProvider::PARTNER_PREFIX) && is_string($appRefresh) && '' !== $appRefresh) {
            $this->tokenService->revokeRefreshToken($appRefresh);
        }

        $response = new JsonResponse([
            'error' => 'Session expired',
            'code' => 'OIDC_SESSION_EXPIRED',
            'message' => 'Your session has expired. Please log in again.',
        ], Response::HTTP_UNAUTHORIZED);

        $this->tokenService->clearAuthCookies($response);
        $this->oidcTokenService->clearOidcCookies($response);

        return $response;
    }

    /**
     * A sign-in partner gave no answer to the refresh, or its keys could not
     * be read for the token it returned: an outage, not a refusal. No cookie
     * is cleared and no app token is spent; the clients read a 503 here as
     * "try again". Returned tokens are kept: the old refresh token may be spent.
     *
     * @param array<string, mixed>|null $newTokens
     */
    private function oidcProviderUnavailable(string $provider, ?array $newTokens = null): JsonResponse
    {
        $this->logger->warning('OIDC refresh postponed: the provider gave no answer', ['provider' => $provider]);

        $response = new JsonResponse([
            'error' => 'Sign-in provider unavailable',
            'code' => OidcProviderUnavailableException::ERROR_CODE,
            'message' => 'Your sign-in provider did not answer. Please try again in a moment.',
        ], Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '30']);
        if (null !== $newTokens) {
            $this->oidcTokenService->storeRefreshedTokens($response, $newTokens, $provider);
        }

        return $response;
    }

    /**
     * The account of an OIDC session when it may go on, else the answer that
     * ends the session: no account, or one that may not sign in.
     */
    private function oidcAccountOrRefusal(?User $user): User|JsonResponse
    {
        if (null === $user) {
            $response = new JsonResponse(['error' => 'User not found', 'code' => 'USER_NOT_FOUND'], Response::HTTP_UNAUTHORIZED);
        } elseif (null !== AccountAccess::signIn($user)) {
            $response = $this->accountSuspendedResponse($user, 'OIDC refresh');
        } else {
            return $user;
        }
        $this->tokenService->clearAuthCookies($response);
        $this->oidcTokenService->clearOidcCookies($response);

        return $response;
    }

    /**
     * Refresh OIDC tokens against identity provider (Keycloak).
     * If Keycloak rejects the refresh (user logged out), session is terminated.
     */
    private function refreshOidcTokens(Request $request, string $oidcRefreshToken, string $provider): Response
    {
        $existingOidcAccess = $request->cookies->get(OidcTokenService::OIDC_ACCESS_COOKIE);
        if (is_string($existingOidcAccess) && '' !== $existingOidcAccess) {
            try {
                $knownUser = $this->oidcTokenService->getUserFromOidcToken($existingOidcAccess, $provider);
            } catch (OidcAccessDeniedException) {
                return $this->oidcSessionEnded('OIDC refresh refused by instance policy');
            }
            $known = $knownUser instanceof User ? $this->oidcAccountOrRefusal($knownUser) : null;
            if ($known instanceof JsonResponse) {
                return $known;
            }
        }

        // A partner that gives no answer keeps its sessions. The main
        // provider keeps its answer: installs with one provider rely on it.
        $partner = str_starts_with($provider, OidcProvider::PARTNER_PREFIX);
        try {
            $newTokens = $partner
                ? $this->oidcTokenService->refreshAtProvider($oidcRefreshToken, $provider)
                : $this->oidcTokenService->refreshOidcTokens($oidcRefreshToken, $provider);
        } catch (OidcProviderUnavailableException) {
            return $this->oidcProviderUnavailable($provider);
        }

        if (!$newTokens) {
            return $this->oidcRefreshRejected($request, $provider);
        }

        // A partner token its keys refuse ends the session whole, as a refused refresh does.
        try {
            $user = $partner
                ? $this->oidcTokenService->getUserFromRefreshedToken($newTokens['access_token'], $provider)
                : $this->oidcTokenService->getUserFromOidcToken($newTokens['access_token'], $provider);
        } catch (OidcAccessDeniedException) {
            return $this->oidcSessionEnded('OIDC refresh refused by instance policy');
        } catch (OidcProviderUnavailableException) {
            return $this->oidcProviderUnavailable($provider, $newTokens);
        }

        $user = null === $user && $partner
            ? $this->oidcRefreshRejected($request, $provider)
            : $this->oidcAccountOrRefusal($user);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $this->logger->info('OIDC tokens refreshed', ['user_id' => $user->getId(), 'provider' => $provider]);

        $response = new JsonResponse([
            'success' => true,
            'user' => [
                'id' => $user->getId(),
                'email' => $user->getMail(),
                'level' => $user->getUserLevel(),
                'emailVerified' => $user->isEmailVerified(),
                'isAdmin' => $user->isAdmin(),
                'memoriesEnabled' => $user->isMemoriesEnabled(),
                'accountStatus' => $user->getAccountStatus(),
                'firstName' => $this->extractFirstName($user),
            ],
        ]);

        $this->oidcTokenService->storeRefreshedTokens($response, $newTokens, $provider);

        $appAccessToken = $this->tokenService->generateAccessToken($user);
        $response->headers->setCookie(
            $this->tokenService->createAccessCookie($appAccessToken)
        );

        return $response;
    }

    #[Route('/logout', name: 'logout', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/auth/logout',
        summary: 'Logout user',
        description: 'Revoke tokens and clear auth cookies. For OIDC users, also revokes tokens at the identity provider and returns logout URL.',
        tags: ['Authentication']
    )]
    #[OA\Response(
        response: 200,
        description: 'Logged out successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'message', type: 'string', example: 'Logged out'),
                new OA\Property(property: 'oidc_logout_url', type: 'string', example: 'https://keycloak.com/logout?...', description: 'Optional: OIDC provider logout URL for frontend redirect'),
            ]
        )
    )]
    public function logout(Request $request): Response
    {
        $refreshTokenString = $request->cookies->get(TokenService::REFRESH_COOKIE);
        $oidcAccessToken = $request->cookies->get(OidcTokenService::OIDC_ACCESS_COOKIE);
        $oidcRefreshToken = $request->cookies->get(OidcTokenService::OIDC_REFRESH_COOKIE);
        $oidcIdToken = $request->cookies->get(OidcTokenService::OIDC_ID_TOKEN_COOKIE);
        $oidcProvider = $request->cookies->get(OidcTokenService::OIDC_PROVIDER_COOKIE);

        // Revoke internal refresh token
        if ($refreshTokenString) {
            $this->tokenService->revokeRefreshToken($refreshTokenString);
        }

        // During impersonation the regular refresh cookie is cleared and the
        // admin's real refresh token sits in the stash. Revoke it too so logging
        // out mid-impersonation actually kills the admin session in the DB, not
        // just the cleared cookie.
        $this->impersonationService->revokeStashedAdminRefreshToken($request);

        $responseData = [
            'success' => true,
            'message' => 'Logged out',
        ];

        // Handle OIDC logout (Keycloak, Google, etc.)
        if ($oidcAccessToken && $oidcProvider) {
            $this->logger->info('OIDC user logout initiated', ['provider' => $oidcProvider]);

            // Revoke tokens at OIDC provider
            $revoked = $this->oidcTokenService->revokeOidcTokens(
                $oidcAccessToken,
                $oidcRefreshToken,
                $oidcProvider
            );

            if ($revoked) {
                $this->logger->info('OIDC tokens revoked successfully', ['provider' => $oidcProvider]);
            }

            // Get end session URL for frontend redirect
            // Must point to /logged-out (not /login) to avoid auto-redirect loop with OIDC_AUTO_REDIRECT
            $frontendUrl = rtrim($_ENV['FRONTEND_URL'] ?? 'http://localhost:5173', '/');
            $postLogoutRedirectUri = $frontendUrl.'/logged-out';
            $logoutUrl = $this->oidcTokenService->getEndSessionUrl($postLogoutRedirectUri, $oidcProvider, $oidcIdToken);

            if ($logoutUrl) {
                $responseData['oidc_logout_url'] = $logoutUrl;
                $this->logger->debug('OIDC logout URL generated', ['url' => $logoutUrl]);
            }
        }

        $this->logger->info('User logged out');

        // Clear all auth cookies, including any leftover impersonation stash
        // so the next user signing in on this browser never inherits a half-
        // dropped admin session.
        $response = new JsonResponse($responseData);
        $this->tokenService->clearAuthCookies($response);
        $this->oidcTokenService->clearOidcCookies($response);
        $this->impersonationService->attachClearStashCookies($response);

        return $response;
    }

    #[Route('/verify-email', name: 'verify_email', methods: ['POST'])]
    #[OA\Post(path: '/api/v1/auth/verify-email', summary: 'Confirm an email address with a verification token', tags: ['Authentication'])]
    public function verifyEmail(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $tokenString = $data['token'] ?? '';

        if (empty($tokenString)) {
            return $this->json(['error' => 'Token required'], Response::HTTP_BAD_REQUEST);
        }

        $token = $this->tokenRepository->findValidToken($tokenString, 'email_verification');

        if (!$token) {
            return $this->json(['error' => 'Invalid or expired token'], Response::HTTP_BAD_REQUEST);
        }

        $user = $token->getUser();
        $this->tokenRepository->markAsUsed($token);
        $this->userLifecycleService->markEmailVerified($user);

        // Send welcome email
        try {
            $details = $user->getUserDetails();
            $userName = trim(($details['first_name'] ?? '').' '.($details['last_name'] ?? ''));
            if (empty($userName)) {
                $userName = $user->getMail();
            }

            $this->internalEmailService->sendWelcomeEmail(
                $user->getMail(),
                $userName,
                $user->getLocale()
            );
        } catch (\Exception $e) {
            $this->logger->error('Failed to send welcome email', ['user_id' => $user->getId()]);
        }

        $this->logger->info('Email verified', ['user_id' => $user->getId()]);

        return $this->json([
            'success' => true,
            'message' => 'Email verified successfully',
        ]);
    }

    #[Route('/reset-password', name: 'reset_password', methods: ['POST'])]
    #[OA\Post(path: '/api/v1/auth/reset-password', summary: 'Set a new password with a reset token', tags: ['Authentication'])]
    public function resetPassword(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $tokenString = $data['token'] ?? '';
        $newPassword = $data['password'] ?? '';

        if (empty($tokenString) || empty($newPassword)) {
            return $this->json(['error' => 'Token and password required'], Response::HTTP_BAD_REQUEST);
        }

        if (strlen($newPassword) < 8) {
            return $this->json(['error' => 'Password must be at least 8 characters'], Response::HTTP_BAD_REQUEST);
        }

        $token = $this->tokenRepository->findValidToken($tokenString, 'password_reset');

        if (!$token) {
            return $this->json(['error' => 'Invalid or expired token'], Response::HTTP_BAD_REQUEST);
        }

        $user = $token->getUser();

        if ($user->isManagedExternally()) {
            return $this->json([
                'error' => 'This account is managed by your organization. Password reset is not allowed.',
            ], Response::HTTP_FORBIDDEN);
        }
        if (null !== AccountAccess::signIn($user)) {
            return $this->accountSuspendedResponse($user, 'Password reset');
        }

        $user->setPw($this->passwordHasher->hashPassword($user, $newPassword));
        $this->tokenRepository->markAsUsed($token);
        // The link reached this mailbox. This also drops every refresh token.
        $this->userLifecycleService->markEmailVerified($user);

        $this->logger->info('Password reset', ['user_id' => $user->getId()]);

        return $this->json([
            'success' => true,
            'message' => 'Password reset successfully',
        ]);
    }

    #[Route('/resend-verification', name: 'resend_verification', methods: ['POST'])]
    #[OA\Post(path: '/api/v1/auth/resend-verification', summary: 'Send the email verification message again', tags: ['Authentication'])]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['email'],
            properties: [
                new OA\Property(property: 'email', type: 'string', format: 'email', example: 'user@example.com'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Sent, or not sent because mail is not configured. When mail works, an unknown or already verified address gets the same body as a real send, so the response does not reveal whether the address exists.',
        content: new OA\JsonContent(
            required: ['success', 'message', 'mailDelivered', 'remainingAttempts', 'cooldownMinutes'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean'),
                new OA\Property(property: 'mailDelivered', type: 'boolean', description: 'False when this install cannot send mail. Does not reveal whether the address exists.'),
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'remainingAttempts', type: 'integer', nullable: true),
                new OA\Property(property: 'cooldownMinutes', type: 'integer', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Email missing')]
    #[OA\Response(
        response: 429,
        description: 'Cooldown or the resend allowance is used up',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string'),
                new OA\Property(property: 'message', type: 'string'),
                new OA\Property(property: 'maxAttemptsReached', type: 'boolean'),
                new OA\Property(property: 'waitSeconds', type: 'integer'),
                new OA\Property(property: 'remainingAttempts', type: 'integer'),
                new OA\Property(property: 'nextAvailableAt', type: 'string', format: 'date-time'),
            ]
        )
    )]
    #[OA\Response(response: 500, description: 'The message could not be sent')]
    public function resendVerification(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $email = is_array($data) && is_string($data['email'] ?? null) ? trim($data['email']) : '';
        if ('' === $email) {
            return $this->json(['error' => 'Email required'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->verificationResend->resend($email, ClientAddress::resolve($request));

        return match ($result->status) {
            VerificationResendStatus::Unconfigured => $this->json([
                'success' => false,
                'mailDelivered' => false,
                'message' => 'No verification email was sent. Email is not set up on this server. An administrator has to confirm the account.',
                'remainingAttempts' => null,
                'cooldownMinutes' => null,
            ]),
            VerificationResendStatus::Failed => $this->json([
                'error' => 'Technical error',
                'message' => 'An error occurred while sending the verification email. Please try again later.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR),
            VerificationResendStatus::RateLimited => $this->json(
                $result->maxAttemptsReached()
                    ? [
                        'error' => 'Maximum verification attempts reached',
                        'message' => 'You have reached the maximum number of verification email requests. Please contact support.',
                        'maxAttemptsReached' => true,
                    ]
                    : [
                        'error' => 'Please wait before requesting another verification email',
                        'waitSeconds' => $result->waitSeconds,
                        'remainingAttempts' => $result->remainingAttempts,
                        'nextAvailableAt' => $result->nextAvailableAt,
                    ],
                Response::HTTP_TOO_MANY_REQUESTS,
            ),
            VerificationResendStatus::Accepted, VerificationResendStatus::Sent => $this->json([
                'success' => true,
                'mailDelivered' => true,
                'message' => 'If your email is registered and unverified, you will receive a verification email.',
                'remainingAttempts' => $result->remainingAttempts,
                'cooldownMinutes' => $result->cooldownMinutes,
            ]),
        };
    }

    #[Route('/me', name: 'me', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/auth/me',
        summary: 'Get current authenticated user',
        description: 'Returns the principal attached to the current session. While impersonating, `user` is the impersonated (target) user and `impersonator` is set to the original admin so the UI can render the impersonation banner and unlock admin-level diagnostics.',
        tags: ['Authentication']
    )]
    #[OA\Response(
        response: 200,
        description: 'Current user',
        content: new OA\JsonContent(
            required: ['success', 'user', 'impersonator'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'user',
                    type: 'object',
                    required: ['id', 'email', 'level', 'emailVerified', 'created', 'isAdmin', 'memoriesEnabled', 'mustChangePassword', 'language'],
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', example: 42),
                        new OA\Property(property: 'email', type: 'string', example: 'user@example.com'),
                        new OA\Property(property: 'level', type: 'string', example: 'PRO'),
                        new OA\Property(property: 'emailVerified', type: 'boolean', example: true),
                        new OA\Property(property: 'created', type: 'string', example: '2024-01-15 10:30:00'),
                        new OA\Property(property: 'isAdmin', type: 'boolean', example: false),
                        new OA\Property(property: 'memoriesEnabled', type: 'boolean', example: true),
                        new OA\Property(property: 'firstName', type: 'string', nullable: true, description: 'First name from Personal Information; null until the user sets it.', example: 'John'),
                        new OA\Property(property: 'mustChangePassword', type: 'boolean', description: 'The account still uses a password the deployment generated. Every API route except the password change is blocked until it is replaced.', example: false),
                        new OA\Property(property: 'language', type: 'string', nullable: true, description: 'Account language (de, en, es, fr, tr), or null when the account has none yet.', example: 'en'),
                    ]
                ),
                new OA\Property(
                    property: 'impersonator',
                    type: 'object',
                    nullable: true,
                    description: 'The original admin when impersonating; null otherwise.',
                    required: ['id', 'email', 'level'],
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', example: 1),
                        new OA\Property(property: 'email', type: 'string', example: 'admin@example.com'),
                        new OA\Property(property: 'level', type: 'string', example: 'ADMIN'),
                    ]
                ),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    public function me(#[CurrentUser] ?User $user, Request $request): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $impersonator = $this->impersonationService->resolveImpersonatorFromActiveSession($request);

        return $this->json([
            'success' => true,
            'user' => [
                'id' => $user->getId(),
                'email' => $user->getMail(),
                'level' => $user->getUserLevel(),
                'emailVerified' => $user->isEmailVerified(),
                'created' => $user->getCreated(),
                'isAdmin' => $user->isAdmin(),
                'memoriesEnabled' => $user->isMemoriesEnabled(),
                'accountStatus' => $user->getAccountStatus(),
                'firstName' => $this->extractFirstName($user),
                'mustChangePassword' => $user->mustChangePassword(),
                'language' => $user->getPreferredLanguage(),
            ],
            'impersonator' => $impersonator ? [
                'id' => $impersonator->getId(),
                'email' => $impersonator->getMail(),
                'level' => $impersonator->getUserLevel(),
            ] : null,
        ]);
    }

    #[Route('/token', name: 'get_token', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/auth/token',
        summary: 'Get current access token',
        description: 'Returns a short-lived access token for SSE/EventSource and download links (which cannot send cookies or headers). The returned token cannot be exchanged for another.',
        tags: ['Authentication']
    )]
    #[OA\Response(
        response: 200,
        description: 'Access token returned',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'token', type: 'string', example: 'eyJ...'),
            ]
        )
    )]
    #[OA\Response(response: 403, description: 'The request used a token this route issued; such a token is not exchanged again')]
    public function getToken(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        // Preserve the impersonation marker on tokens minted for SSE use.
        // Without this, an SSE-driven UI refresh would receive a "regular"
        // access token for the target user and the impersonation banner
        // would silently disappear on the next /auth/me poll.
        $impersonatorId = null;
        if ($this->impersonationService->isImpersonating($request)) {
            $admin = $this->impersonationService->resolveImpersonatorFromActiveSession($request);
            $impersonatorId = $admin?->getId();
        }

        $accessToken = $this->tokenService->exchangeAccessToken($request, $user, $impersonatorId);
        if (null === $accessToken) {
            return $this->json(['error' => 'This token cannot be exchanged for another', 'code' => 'TOKEN_NOT_EXCHANGEABLE'], Response::HTTP_FORBIDDEN);
        }

        return $this->json([
            'token' => $accessToken,
        ]);
    }

    #[Route('/revoke-all', name: 'revoke_all', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/auth/revoke-all',
        summary: 'Revoke all sessions',
        description: 'Logout from all devices by revoking all refresh tokens',
        tags: ['Authentication']
    )]
    public function revokeAll(Request $request, #[CurrentUser] ?User $user): Response
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        // During impersonation `#[CurrentUser]` resolves to the impersonated
        // target. "Log out everywhere" must act on the real operator — the admin
        // whose refresh token is stashed — never on the impersonated victim, and
        // it must revoke the admin's stashed token which a target-scoped revoke
        // would leave alive.
        $sessionOwner = $this->impersonationService->resolveStashedAdmin($request) ?? $user;

        $count = $this->tokenService->revokeAllUserTokens($sessionOwner);
        $this->userLifecycleService->endCloudGrants($sessionOwner);

        $this->logger->info('All sessions revoked', [
            'user_id' => $sessionOwner->getId(),
            'sessions_revoked' => $count,
        ]);

        $response = new JsonResponse([
            'success' => true,
            'message' => "Logged out from {$count} session(s)",
            'sessions_revoked' => $count,
        ]);

        $this->tokenService->clearAuthCookies($response);
        // Same rationale as logout(): never leave an orphaned impersonation
        // stash behind when killing every session for this account.
        $this->impersonationService->attachClearStashCookies($response);

        return $response;
    }
}
