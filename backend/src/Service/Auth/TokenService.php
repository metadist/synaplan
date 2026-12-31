<?php

namespace App\Service\Auth;

use App\Entity\Token;
use App\Entity\User;
use App\Repository\TokenRepository;
use App\Repository\UserRepository;
use App\Security\AccountAccess;
use App\Security\AccountSignInRefused;
use App\Security\LocalTestAccountGate;
use App\Service\Auth\Provider\PartnerAccountGate;
use App\Service\Security\PurposeKey;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token Service for Access/Refresh Token Authentication.
 *
 * Access Token: Short-lived (5 min), stored in HttpOnly cookie, HMAC-signed
 * with {@see $appSecret}. A backend restart does not invalidate it.
 *
 * Refresh Token: Long-lived (30 days of inactivity), stored in an HttpOnly
 * cookie and in {@see Token} / BTOKENS. Each successful refresh slides the
 * expiry forward, so a user who opens the app at least once a month stays
 * signed in. Restarting PHP, Redis, or the container does not revoke it.
 */
final readonly class TokenService
{
    // Token lifetimes
    public const ACCESS_TOKEN_TTL = 300;          // 5 minutes
    public const REFRESH_TOKEN_TTL = 2_592_000;   // 30 days

    // Cookie names
    public const ACCESS_COOKIE = 'access_token';
    public const REFRESH_COOKIE = 'refresh_token';

    /**
     * Request attribute holding the `impersonator_id` of the access token that
     * authenticated this request. Set only after the signature and expiry
     * check. Absent on a normal session. Not a privilege by itself — the
     * stash cookie still has to name the same, still-active administrator.
     */
    public const IMPERSONATOR_ATTRIBUTE = 'access_token_impersonator_id';

    /**
     * Claim of an access token that {@see exchangeAccessToken()} issued, and
     * the request attribute that says the request arrived with such a token.
     */
    public const CLAIM_EXCHANGED = 'xch';
    public const EXCHANGED_ATTRIBUTE = 'access_token_exchanged';

    // Token types for DB
    public const TYPE_ACCESS = 'access';
    public const TYPE_REFRESH = 'refresh';

    public function __construct(
        private TokenRepository $tokenRepository,
        private UserRepository $userRepository,
        private LoggerInterface $logger,
        private AuthCookieFactory $authCookieFactory,
        private AccountActivityRecorder $activity,
        private PartnerAccountGate $partners,
        private LocalTestAccountGate $localTestAccounts,
        #[Autowire('%env(APP_SECRET)%')]
        private string $appSecret,
    ) {
    }

    /**
     * Generate an access token (short-lived, signed).
     *
     * `$impersonatorId` embeds the admin behind an impersonation session.
     * `$mailboxGeneration` null uses the account's current generation (a new
     * sign-in). A derived token passes the generation it already had, so it
     * cannot step past a mailbox proof.
     *
     * A token with neither is a sign-in of any kind or a refresh (app or
     * OIDC), so it counts as the account's activity. An impersonation token
     * is the administrator's doing, and a derived token adds nothing to the
     * call that asked for it.
     */
    public function generateAccessToken(User $user, ?int $impersonatorId = null, ?int $mailboxGeneration = null, bool $exchanged = false): string
    {
        $this->refuseClosedSignIn($user);
        if (null === $impersonatorId && null === $mailboxGeneration) {
            $this->activity->recordSignIn($user);
        }

        $payload = [
            'user_id' => $user->getId(),
            'email' => $user->getMail(),
            'roles' => $user->getRoles(),
            'level' => $user->getUserLevel(),
            'exp' => time() + self::ACCESS_TOKEN_TTL,
            'iat' => time(),
            'type' => self::TYPE_ACCESS,
            'mbg' => $mailboxGeneration ?? $user->getMailboxGeneration(),
        ];

        if (null !== $impersonatorId) {
            $payload['impersonator_id'] = $impersonatorId;
        }
        if ($exchanged) {
            $payload[self::CLAIM_EXCHANGED] = true;
        }

        return $this->encodeToken($payload);
    }

    /**
     * An access token for a client that can send neither the session cookie
     * nor a header: an EventSource, a download link. It is marked, and a
     * request that arrives with a marked token gets no further one, so a
     * session lasts only as long as its refresh token renews it.
     *
     * @return string|null null when the request's own token came from here
     */
    public function exchangeAccessToken(Request $request, User $user, ?int $impersonatorId = null): ?string
    {
        if (true === $request->attributes->get(self::EXCHANGED_ATTRIBUTE)) {
            return null;
        }

        return $this->generateAccessToken($user, $impersonatorId, $this->carriedMailboxGeneration($request), true);
    }

    /**
     * The mailbox generation already on this request's access token.
     * Null when the request did not arrive with one, so a new sign-in
     * takes the account's current generation instead.
     */
    public function carriedMailboxGeneration(Request $request): ?int
    {
        if (!$request->attributes->has('access_token_mbg')) {
            return null;
        }
        $carried = $request->attributes->get('access_token_mbg');

        return is_int($carried) || (is_string($carried) && ctype_digit($carried)) ? (int) $carried : 0;
    }

    /**
     * Remember which account this access token belongs to and which mailbox
     * generation it was minted with. Cookie and query-string authentication
     * both go through here, so neither path can skip the key-minting cutoff.
     *
     * @param array<string, mixed> $payload
     */
    public function noteAccessToken(Request $request, array $payload): void
    {
        $userId = $payload['user_id'] ?? null;
        if (is_int($userId) || (is_string($userId) && ctype_digit($userId))) {
            $request->attributes->set('access_token_user_id', (int) $userId);
        }
        $generation = $payload['mbg'] ?? 0;
        $request->attributes->set(
            'access_token_mbg',
            is_int($generation) || (is_string($generation) && ctype_digit($generation)) ? (int) $generation : 0,
        );

        $request->attributes->set(self::EXCHANGED_ATTRIBUTE, true === ($payload[self::CLAIM_EXCHANGED] ?? false));

        $impersonatorId = $payload['impersonator_id'] ?? null;
        if (is_int($impersonatorId) || (is_string($impersonatorId) && ctype_digit($impersonatorId))) {
            $request->attributes->set(self::IMPERSONATOR_ATTRIBUTE, (int) $impersonatorId);
        } else {
            $request->attributes->remove(self::IMPERSONATOR_ATTRIBUTE);
        }
    }

    /**
     * An access token as the native app receives it in a JSON body.
     *
     * @return array{accessToken: string, tokenType: string, expiresIn: int}
     */
    public static function bearerPayload(string $accessToken): array
    {
        return ['accessToken' => $accessToken, 'tokenType' => 'Bearer', 'expiresIn' => self::ACCESS_TOKEN_TTL];
    }

    /**
     * Generate Refresh Token (long-lived, stored in DB).
     */
    public function generateRefreshToken(User $user, ?string $ipAddress = null): string
    {
        $this->refuseClosedSignIn($user);

        // Revoke any existing refresh tokens for this user (single session)
        // Or keep multiple for multi-device support - for now, keep multiple

        $token = $this->tokenRepository->createToken(
            $user,
            self::TYPE_REFRESH,
            self::REFRESH_TOKEN_TTL
        );

        if ($ipAddress) {
            $token->setIpAddress($ipAddress);
            $this->tokenRepository->save($token);
        }

        $this->logger->info('Refresh token generated', [
            'user_id' => $user->getId(),
            'token_id' => $token->getId(),
        ]);

        return $token->getToken();
    }

    /**
     * Validate Access Token and return user data.
     */
    public function validateAccessToken(string $token): ?array
    {
        $payload = $this->decodeToken($token);

        if (!$payload) {
            return null;
        }

        // Check expiration
        if (!isset($payload['exp']) || $payload['exp'] < time()) {
            return null;
        }

        // Check type
        if (!isset($payload['type']) || self::TYPE_ACCESS !== $payload['type']) {
            return null;
        }

        if (isset($payload['impersonator_id']) && !$this->mayStillImpersonate($payload['impersonator_id'])) {
            return null;
        }

        return $payload;
    }

    /**
     * An impersonation token opens somebody else's account on the word of an
     * administrator. It is worth nothing from the moment that person is no
     * administrator any more, not only once it expires.
     */
    private function mayStillImpersonate(mixed $adminId): bool
    {
        $admin = is_int($adminId) ? $this->userRepository->find($adminId) : null;

        return $admin instanceof User && $admin->isAdmin() && $admin->isActive() && $this->partners->admits($admin);
    }

    /**
     * Decode and HMAC-verify an access token WITHOUT checking expiry.
     *
     * Returns the payload if the signature is intact and the token is of
     * type `access`; null otherwise.
     *
     * RESTRICTED USE: only the impersonation lifecycle is allowed to call
     * this. It is needed to (a) read the `impersonator_id` claim for the UI
     * banner after the access token has aged past its 5-minute TTL and (b)
     * recover the impersonation target during `/auth/refresh` precisely
     * because the access token is expired at that point. Authorising any
     * mutation off this method's return value is a bug — always combine it
     * with a fresh check against the DB-backed refresh token (which is the
     * actual authority for whether the session is still alive).
     */
    public function decodeAccessTokenIgnoringExpiry(string $token): ?array
    {
        $payload = $this->decodeToken($token);

        if (!$payload) {
            return null;
        }

        if (!isset($payload['type']) || self::TYPE_ACCESS !== $payload['type']) {
            return null;
        }

        return $payload;
    }

    /**
     * Validate Refresh Token and return Token entity.
     */
    public function validateRefreshToken(string $tokenString): ?Token
    {
        $token = $this->tokenRepository->findValidToken($tokenString, self::TYPE_REFRESH);

        if (!$token) {
            $this->logger->warning('Invalid refresh token attempt');

            return null;
        }

        return $token;
    }

    /**
     * Refresh tokens: Validate refresh token, generate new access token.
     */
    public function refreshTokens(string $refreshTokenString): ?array
    {
        $refreshToken = $this->validateRefreshToken($refreshTokenString);

        if (!$refreshToken) {
            return null;
        }

        $user = $refreshToken->getUser();
        if (!$user) {
            return null;
        }

        // /auth/refresh is PUBLIC_ACCESS so the firewall user_checker never
        // runs here. Refuse before minting an access cookie or sliding the
        // 30-day BTOKENS expiry, or a suspended account stays signed in. A
        // pending-payment account keeps its session so it can pay.
        if (!$user->canSignIn()) {
            $this->logger->warning('Refresh blocked for suspended account', [
                'user_id' => $user->getId(),
            ]);

            return null;
        }

        // A local test account has no session outside a development
        // install, and its refresh token is spent like the one below.
        if (!$this->localTestAccounts->admits($user)) {
            $this->tokenRepository->markAsUsed($refreshToken);
            $this->logger->warning('Refresh blocked: a local test account outside a development install', [
                'user_id' => $user->getId(),
            ]);

            return null;
        }

        // The same holds for an account whose sign-in partner is gone or
        // turned off: every other request refuses it already. The session is
        // over, so its refresh token is spent too and does not come back when
        // the partner is turned on again.
        if (!$this->partners->admits($user)) {
            $this->tokenRepository->markAsUsed($refreshToken);
            $this->logger->warning('Refresh blocked: the sign-in partner of the account is not available', [
                'user_id' => $user->getId(),
            ]);

            return null;
        }

        // Generate new access token
        $accessToken = $this->generateAccessToken($user);

        // Keep the same refresh-token string (no rotation) but slide its
        // absolute expiry so activity keeps the session alive for weeks.
        $this->extendRefreshToken($refreshToken);

        $this->logger->info('Tokens refreshed', ['user_id' => $user->getId()]);

        return [
            'access_token' => $accessToken,
            'user' => $user,
            'refresh_token' => $refreshToken->getToken(),
        ];
    }

    /**
     * Slide the refresh token's DB expiry forward by {@see REFRESH_TOKEN_TTL}.
     */
    public function extendRefreshToken(Token $token): void
    {
        $token->setExpires(time() + self::REFRESH_TOKEN_TTL);
        $this->tokenRepository->save($token);
    }

    /**
     * Revoke refresh token (logout).
     */
    public function revokeRefreshToken(string $tokenString): bool
    {
        $token = $this->tokenRepository->findValidToken($tokenString, self::TYPE_REFRESH);

        if ($token) {
            $this->tokenRepository->markAsUsed($token);
            $this->logger->info('Refresh token revoked', [
                'user_id' => $token->getUserId(),
                'token_id' => $token->getId(),
            ]);

            return true;
        }

        return false;
    }

    /**
     * Revoke all refresh tokens for a user (force logout everywhere).
     */
    public function revokeAllUserTokens(User $user): int
    {
        $tokens = $this->tokenRepository->createQueryBuilder('t')
            ->where('t.userId = :userId')
            ->andWhere('t.type = :type')
            ->andWhere('t.used = false')
            ->setParameter('userId', $user->getId())
            ->setParameter('type', self::TYPE_REFRESH)
            ->getQuery()
            ->getResult();

        $count = 0;
        foreach ($tokens as $token) {
            $this->tokenRepository->markAsUsed($token);
            ++$count;
        }

        $this->logger->info('All user tokens revoked', [
            'user_id' => $user->getId(),
            'count' => $count,
        ]);

        return $count;
    }

    /**
     * Create HttpOnly cookie for Access Token.
     */
    public function createAccessCookie(string $token): Cookie
    {
        return $this->authCookieFactory->create(
            self::ACCESS_COOKIE,
            $token,
            time() + self::ACCESS_TOKEN_TTL
        );
    }

    /**
     * Create HttpOnly cookie for Refresh Token.
     */
    public function createRefreshCookie(string $token): Cookie
    {
        return $this->authCookieFactory->create(
            self::REFRESH_COOKIE,
            $token,
            time() + self::REFRESH_TOKEN_TTL
        );
    }

    /**
     * Create cookie to clear Access Token.
     */
    public function createClearAccessCookie(): Cookie
    {
        return $this->authCookieFactory->create(self::ACCESS_COOKIE, '', 1);
    }

    /**
     * Create cookie to clear Refresh Token.
     */
    public function createClearRefreshCookie(): Cookie
    {
        return $this->authCookieFactory->create(self::REFRESH_COOKIE, '', 1);
    }

    /**
     * Add auth cookies to response.
     */
    public function addAuthCookies(Response $response, string $accessToken, string $refreshToken): Response
    {
        $response->headers->setCookie($this->createAccessCookie($accessToken));
        $response->headers->setCookie($this->createRefreshCookie($refreshToken));

        return $response;
    }

    /**
     * Clear auth cookies from response.
     */
    public function clearAuthCookies(Response $response): Response
    {
        $response->headers->setCookie($this->createClearAccessCookie());
        $response->headers->setCookie($this->createClearRefreshCookie());

        return $response;
    }

    /**
     * Get user from access token payload.
     */
    public function getUserFromPayload(array $payload): ?User
    {
        if (!isset($payload['user_id'])) {
            return null;
        }

        return $this->userRepository->find($payload['user_id']);
    }

    /**
     * Encode token payload (simple HMAC-based, not JWT).
     */
    private function encodeToken(array $payload): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = $this->sign($json);

        return base64_encode($json).'.'.$signature;
    }

    /**
     * Decode and verify token.
     */
    private function decodeToken(string $token): ?array
    {
        $parts = explode('.', $token);
        if (2 !== count($parts)) {
            return null;
        }

        [$encodedPayload, $signature] = $parts;
        $json = base64_decode($encodedPayload, true);

        if (!$json) {
            return null;
        }

        // Verify signature
        if (!hash_equals($this->sign($json), $signature)) {
            $this->logger->warning('Invalid token signature');

            return null;
        }

        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }
    }

    /**
     * Sign data with the injected app secret.
     *
     * Must not read $_ENV: FrankenPHP workers do not always populate it the
     * same way getenv() / the container does, and a missing value would
     * silently sign with a fallback and reject every existing access cookie.
     */
    private function sign(string $data): string
    {
        return hash_hmac('sha256', $data, PurposeKey::derive($this->appSecret, PurposeKey::ACCESS_TOKEN));
    }

    /**
     * Suspended and banned accounts must not receive a session, including
     * from a door that forgot its own check. Pending payment may still sign
     * in, so it can reach checkout.
     */
    /**
     * Whether a token may be minted for the account: it is open, the
     * sign-in partner that manages it, if any, is available, and it is not
     * a local test account outside a development install.
     */
    public function maySignIn(User $user): bool
    {
        return null === AccountAccess::signIn($user)
            && $this->partners->admits($user)
            && $this->localTestAccounts->admits($user);
    }

    private function refuseClosedSignIn(User $user): void
    {
        if ($this->maySignIn($user)) {
            return;
        }

        $this->logger->warning('Refusing a token for an account that cannot sign in', [
            'user_id' => $user->getId(),
            'status' => $user->getAccountStatus(),
        ]);

        throw new AccountSignInRefused();
    }
}
