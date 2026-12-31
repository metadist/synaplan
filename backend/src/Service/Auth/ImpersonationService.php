<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccountAccess;
use App\Security\CookieTokenAuthenticator;
use App\Security\LocalTestAccountGate;
use App\Service\Auth\Provider\PartnerAccountGate;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\IamConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Admin impersonation: lets an admin operate the application as another user.
 *
 * Token-claim strategy (no extra refresh tokens persisted)
 * --------------------------------------------------------
 * When an admin starts impersonating, we mint a single fresh access token for
 * the target user and embed the admin's id into it as an `impersonator_id`
 * HMAC-signed claim. The admin's own refresh token is moved aside into a
 * dedicated `admin_refresh_token` HttpOnly cookie (the "stash") and the
 * regular `refresh_token` cookie is cleared.
 *
 * Why this design:
 *   - We never persist an extra refresh token for the impersonated user, so
 *     the BTOKENS table stays clean.
 *   - If the impersonation access token leaks, the attacker has at most a
 *     5-minute session as the target user with no way to refresh, because
 *     the admin's stashed refresh token lives in an HttpOnly cookie they
 *     don't control.
 *   - `/auth/refresh` becomes the impersonation-aware seam: with the stash
 *     present, it re-uses the admin's refresh token to mint a fresh
 *     impersonation access token instead of a regular admin token. See
 *     {@see issueRefreshedImpersonationAccessToken()}.
 *   - The impersonation banner reads `impersonator_id` straight from the
 *     active access token — there is no second source of truth.
 *
 * The mobile app has no cookies
 * -----------------------------
 * It signs in with a Bearer access token and keeps its refresh token in the
 * phone's secure storage. There the stash is that storage: the admin's refresh
 * token stays where it is, and only the access token is swapped.
 *   - Start and exit take the admin's refresh token from the JSON body and
 *     return one new access token. No cookie is written, and no refresh token
 *     for the target exists anywhere.
 *   - `/auth/refresh` gets the refresh token and the access token it replaces.
 *     The signed `impersonator_id` in the latter says who is being viewed.
 *   - Other requests carry the access token alone. It was only minted against
 *     the admin's live refresh token and lasts five minutes, so its claim
 *     names the admin, who must still be an active administrator.
 *
 * Constraints (enforced server-side; the UI only mirrors them):
 *   - Only ROLE_ADMIN users may impersonate.
 *   - You cannot impersonate yourself (the resulting session would be a
 *     no-op and only confuse the audit trail).
 *   - You cannot nest impersonations — exit first.
 *   - A suspended or banned account cannot be impersonated. An account that
 *     is waiting for payment can, so the admin can open checkout for it.
 *   - OIDC/Keycloak sessions are not supported, since we have no app-token
 *     refresh to stash. The caller gets a clean error and the impersonation
 *     is refused without mutating cookies.
 *
 * Note: Impersonating another admin IS allowed. Admins legitimately need to
 * walk into a peer's account (handover, debugging an admin-only flow, etc.).
 * Every start/stop is logged at warning level with both ids so the audit
 * trail stays attributable to the original admin.
 */
final readonly class ImpersonationService
{
    /** Stash cookie holding the admin's original refresh token while impersonating. */
    public const ADMIN_REFRESH_STASH_COOKIE = 'admin_refresh_token';

    /**
     * Stash cookie inherits the refresh-token TTL so a long impersonation does
     * not silently log the admin out when they hit "Exit". The token itself is
     * DB-backed and may be revoked at any time independently.
     */
    private const STASH_TTL_SECONDS = TokenService::REFRESH_TOKEN_TTL;

    public function __construct(
        private TokenService $tokenService,
        private UserRepository $userRepository,
        private LoggerInterface $logger,
        private AuthCookieFactory $authCookieFactory,
        private AuditLogWriter $auditLogWriter,
        private IamConfig $iamConfig,
        private PartnerAccountGate $partners,
        private LocalTestAccountGate $localTestAccounts,
    ) {
    }

    /**
     * Begin impersonating $target as $admin.
     *
     * Mutates the response by attaching:
     *   - `admin_refresh_token`: the admin's existing refresh token, set aside.
     *   - `access_token`: a freshly minted access token for $target with an
     *     `impersonator_id` claim pointing at $admin.
     *   - `refresh_token`: explicitly cleared, so a stolen browser cookie
     *     cannot be used to keep the impersonation alive past the access TTL
     *     without going through `/auth/refresh` (which is impersonation-aware
     *     and validates against the stash).
     *
     * For the mobile app nothing is attached. It gets the access token as the
     * return value and keeps its own refresh token.
     *
     * @return string|null the access token for the app, null for a browser
     *
     * @throws AccessDeniedException when any of the impersonation rules is violated
     */
    public function startImpersonation(
        User $admin,
        User $target,
        Request $request,
        Response $response,
    ): ?string {
        if ($this->iamConfig->isImpersonationDisabled((int) $admin->getId())) {
            throw new AccessDeniedException('iam.impersonationDisabled');
        }
        $this->assertCanImpersonate($admin, $target, $request);

        $currentRefresh = $request->cookies->get(TokenService::REFRESH_COOKIE);
        $appRefresh = $this->appRefreshToken($request);
        if (null !== $appRefresh && $this->resolveAdminFromStashedRefresh($appRefresh)?->getId() !== $admin->getId()) {
            // The session to come back to must be the caller's own.
            throw new AccessDeniedException('Your session could not be confirmed. Please sign in again.');
        }

        // Without a current app-token refresh cookie we have nothing to swap
        // back to on exit. This typically means the admin authenticated via
        // OIDC — refuse cleanly rather than stranding them in an unrecoverable
        // state.
        if (null === $appRefresh && (!is_string($currentRefresh) || '' === $currentRefresh)) {
            throw new AccessDeniedException('Impersonation is not available for OIDC sessions. Please sign in with an application account first.');
        }

        $impersonationAccess = $this->tokenService->generateAccessToken(
            $target,
            impersonatorId: (int) $admin->getId(),
        );

        // Move the admin refresh into the stash slot. The regular refresh
        // cookie is explicitly cleared: the only legitimate path to a fresh
        // impersonation access token is through the impersonation-aware
        // refresh route, which reads from the stash.
        if (null === $appRefresh) {
            $response->headers->setCookie($this->buildStashCookie((string) $currentRefresh));
            $response->headers->setCookie($this->tokenService->createAccessCookie($impersonationAccess));
            $response->headers->setCookie($this->tokenService->createClearRefreshCookie());
        }

        $ip = (string) $request->getClientIp();
        $this->auditLogWriter->record(
            (int) $admin->getId(),
            'impersonation.start',
            'user',
            (string) $target->getId(),
            ['targetUserId' => (int) $target->getId()],
            $ip,
        );
        $this->logger->warning('Admin started impersonation', [
            'admin_id' => $admin->getId(),
            'admin_email' => $admin->getMail(),
            'target_user_id' => $target->getId(),
            'target_email' => $target->getMail(),
            'ip' => $ip,
        ]);

        return null === $appRefresh ? null : $impersonationAccess;
    }

    /**
     * Stop the active impersonation and restore the admin session.
     *
     * Mutates the response by:
     *   - Issuing a fresh access token for the admin (the previous one was
     *     scoped to the impersonated user, so we must mint a new one).
     *   - Restoring the stashed refresh token into the regular slot.
     *   - Clearing the stash cookie.
     *
     * @return User The admin user (used by the controller to refresh the
     *              client-side auth state)
     *
     * @throws AccessDeniedException when no impersonation is active or the stash
     *                               refresh token is invalid / no longer maps
     *                               to an admin
     */
    public function stopImpersonation(Request $request, Response $response): User
    {
        $stashRefresh = $request->cookies->get(self::ADMIN_REFRESH_STASH_COOKIE);

        if (!is_string($stashRefresh) || '' === $stashRefresh) {
            throw new AccessDeniedException('No active impersonation to exit.');
        }

        $admin = $this->resolveAdminFromStashedRefresh($stashRefresh);

        if (!$admin) {
            // Stash was tampered with, expired, revoked, or the original
            // admin lost their role mid-session. Clear everything and force
            // a fresh login rather than leaving the user in an ambiguous
            // state.
            $this->attachClearStashCookies($response);
            $this->tokenService->clearAuthCookies($response);
            throw new AccessDeniedException('Impersonation session expired. Please sign in again.');
        }

        $freshAccess = $this->tokenService->generateAccessToken($admin);

        $response->headers->setCookie($this->tokenService->createAccessCookie($freshAccess));
        $response->headers->setCookie($this->tokenService->createRefreshCookie($stashRefresh));
        $this->attachClearStashCookies($response);

        $this->recordStop($request, $admin, $this->impersonationTargetIdFromRequest($request, $admin));

        return $admin;
    }

    /**
     * Stop an impersonation in the mobile app: a fresh access token for the
     * admin whose refresh token the app presents. The app still holds that
     * refresh token, so nothing else has to be restored.
     *
     * @return array{access_token: string, user: User}|null null when the request is not the app's
     *
     * @throws AccessDeniedException when no impersonation is active, or the admin's session is over
     */
    public function stopAppImpersonation(Request $request): ?array
    {
        $appRefresh = $this->appRefreshToken($request);
        if (null === $appRefresh) {
            return null;
        }

        $claimed = $this->claimedImpersonatorId($request);
        if (null === $claimed) {
            throw new AccessDeniedException('No active impersonation to exit.');
        }

        $admin = $this->resolveAdminFromStashedRefresh($appRefresh);
        if (!$admin || (int) $admin->getId() !== $claimed) {
            throw new AccessDeniedException('Impersonation session expired. Please sign in again.');
        }

        $targetId = $request->attributes->get('access_token_user_id');
        $freshAccess = $this->tokenService->generateAccessToken($admin);
        $this->recordStop($request, $admin, is_int($targetId) ? $targetId : null);

        return ['access_token' => $freshAccess, 'user' => $admin];
    }

    private function recordStop(Request $request, User $admin, ?int $targetId): void
    {
        $ip = (string) $request->getClientIp();
        $this->auditLogWriter->record(
            (int) $admin->getId(),
            'impersonation.stop',
            'user',
            null !== $targetId ? (string) $targetId : '',
            ['targetUserId' => $targetId],
            $ip,
        );
        $this->logger->warning('Admin stopped impersonation', [
            'admin_id' => $admin->getId(),
            'admin_email' => $admin->getMail(),
            'target_user_id' => $targetId,
            'ip' => $ip,
        ]);
    }

    /**
     * True when `/auth/refresh` has to renew an impersonation and not the
     * admin's own session: the browser presents a stash, or the app names an
     * access token this server signed for one.
     */
    public function isImpersonationRefresh(Request $request): bool
    {
        if ($this->isImpersonating($request)) {
            return true;
        }

        $app = $this->appRefreshPair($request);
        if (null === $app) {
            return false;
        }

        return isset($this->tokenService->decodeAccessTokenIgnoringExpiry($app['access'])['impersonator_id']);
    }

    /**
     * Impersonation-aware token refresh.
     *
     * Called by {@see \App\Controller\AuthController::refresh} when a stash
     * cookie is present on the request. Validates the admin's stashed refresh
     * token, looks up the impersonated user from the (possibly expired)
     * access token (a cookie, or a body field from the app), and mints a fresh
     * impersonation access token without touching the refresh token. Turning
     * impersonation off ends a running one here as well.
     *
     * @return array{access_token: string, user: User, impersonator: User}|null the new access token, the
     *                                                                          impersonated user and the admin, or null when the
     *                                                                          refresh cannot be honoured (caller clears cookies)
     */
    public function issueRefreshedImpersonationAccessToken(Request $request): ?array
    {
        $app = $this->appRefreshPair($request);
        $stashRefresh = $app['refresh'] ?? $request->cookies->get(self::ADMIN_REFRESH_STASH_COOKIE);
        if (!is_string($stashRefresh) || '' === $stashRefresh) {
            return null;
        }

        $admin = $this->resolveAdminFromStashedRefresh($stashRefresh);
        if (!$admin || $this->iamConfig->isImpersonationDisabled((int) $admin->getId())) {
            return null;
        }

        // Decode the active access token to recover the impersonation target.
        // We accept an expired token here — that is exactly the scenario in
        // which `/refresh` is called.
        $accessTokenString = $app['access'] ?? $request->cookies->get(TokenService::ACCESS_COOKIE);
        if (!is_string($accessTokenString) || '' === $accessTokenString) {
            return null;
        }

        $payload = $this->tokenService->decodeAccessTokenIgnoringExpiry($accessTokenString);
        if (!$payload || !isset($payload['user_id'], $payload['impersonator_id'])) {
            return null;
        }

        // Defence in depth: the access token's impersonator claim must agree
        // with the stash. A mismatch means tampering — refuse loudly.
        if ((int) $payload['impersonator_id'] !== (int) $admin->getId()) {
            $this->logger->warning('Impersonation refresh refused: claim/stash mismatch', [
                'claim_impersonator_id' => $payload['impersonator_id'],
                'stash_admin_id' => $admin->getId(),
                'ip' => $request->getClientIp(),
            ]);

            return null;
        }

        // maySignIn() also asks the partner gate: a target whose partner went
        // off gets no token, and the caller ends the impersonation.
        $target = $this->userRepository->find($payload['user_id']);
        if (!$target instanceof User || !$this->tokenService->maySignIn($target)) {
            return null;
        }

        $freshAccess = $this->tokenService->generateAccessToken(
            $target,
            impersonatorId: (int) $admin->getId(),
        );

        return ['access_token' => $freshAccess, 'user' => $target, 'impersonator' => $admin];
    }

    /**
     * Recover a clean admin session when a refresh raced the cookie-swap and
     * left a valid admin stash next to a plain admin access token (no
     * `impersonator_id`). Mints a fresh admin access token from the stash so the
     * still-valid admin is not logged out; the stash is kept so
     * `/impersonate/exit` can tear it down. Returns null when this is not the
     * recoverable state (no/invalid stash, or a genuine impersonation token).
     *
     * @return array{access_token: string, user: User}|null
     */
    public function recoverAdminSessionFromStash(Request $request): ?array
    {
        $stashRefresh = $request->cookies->get(self::ADMIN_REFRESH_STASH_COOKIE);
        if (!is_string($stashRefresh) || '' === $stashRefresh) {
            return null;
        }

        $admin = $this->resolveAdminFromStashedRefresh($stashRefresh);
        if (!$admin) {
            return null;
        }

        // Skip a genuine impersonation token — the normal refresh path owns it.
        $accessTokenString = $request->cookies->get(TokenService::ACCESS_COOKIE);
        if (is_string($accessTokenString) && '' !== $accessTokenString) {
            $payload = $this->tokenService->decodeAccessTokenIgnoringExpiry($accessTokenString);
            if ($payload && isset($payload['impersonator_id'])) {
                return null;
            }
        }

        $this->logger->info('Impersonation swap recovered to admin session', [
            'admin_id' => $admin->getId(),
        ]);

        return [
            'access_token' => $this->tokenService->generateAccessToken($admin),
            'user' => $admin,
        ];
    }

    /**
     * Read the impersonator off the active access token claim.
     *
     * Used by `/auth/me` to label the impersonation banner. Returns null when
     * the current request is a regular (non-impersonation) session.
     */
    public function resolveImpersonatorFromActiveSession(Request $request): ?User
    {
        if ($this->isAppSession($request)) {
            return $this->claimedAdminOfAppSession($request);
        }

        $accessTokenString = $request->cookies->get(TokenService::ACCESS_COOKIE);
        if (!is_string($accessTokenString) || '' === $accessTokenString) {
            return null;
        }

        $payload = $this->tokenService->decodeAccessTokenIgnoringExpiry($accessTokenString);
        if (!$payload || !isset($payload['impersonator_id'])) {
            return null;
        }

        // Defence in depth: the stash cookie must also be present. If it is
        // missing (e.g. wiped by logout while the access cookie is somehow
        // still around), the impersonation is no longer recoverable and we
        // pretend it isn't happening — the next request lifecycle will clean
        // up.
        if (!$this->isImpersonating($request)) {
            return null;
        }

        $admin = $this->userRepository->find($payload['impersonator_id']);

        // Re-verify role and account status on every read: the user might
        // have been demoted or suspended since impersonation started.
        if (!$admin instanceof User || !$admin->isAdmin() || !$admin->isActive()) {
            return null;
        }

        return $admin;
    }

    /**
     * Returns true when the request carries an active impersonation stash.
     * Cheap presence check without token decoding.
     */
    public function isImpersonating(Request $request): bool
    {
        $stash = $request->cookies->get(self::ADMIN_REFRESH_STASH_COOKIE);

        return is_string($stash) && '' !== $stash;
    }

    /**
     * Attach a cookie that clears the impersonation stash to the given response.
     *
     * Public so the auth controller can call it from logout / revoke-all /
     * login paths: a leftover stash from an interrupted impersonation must
     * never be pickable by the next user signing in on the same browser.
     */
    public function attachClearStashCookies(Response $response): void
    {
        $response->headers->setCookie($this->buildStashCookie('', expire: 1));
    }

    /**
     * Resolve the admin behind a valid impersonation stash, or null when no
     * valid stash is present. Lets logout / revoke-all act on the real operator
     * (the admin) instead of the impersonated target that `#[CurrentUser]`
     * resolves to during an active impersonation.
     */
    public function resolveStashedAdmin(Request $request): ?User
    {
        $stashRefresh = $request->cookies->get(self::ADMIN_REFRESH_STASH_COOKIE);
        if (!is_string($stashRefresh) || '' === $stashRefresh) {
            return null;
        }

        return $this->resolveAdminFromStashedRefresh($stashRefresh);
    }

    /**
     * The admin behind the current impersonation, whichever way the client
     * holds the session: the stash cookie, or the app's access token.
     */
    public function resolveSessionAdmin(Request $request): ?User
    {
        return $this->isAppSession($request)
            ? $this->claimedAdminOfAppSession($request)
            : $this->resolveStashedAdmin($request);
    }

    /**
     * Whose sessions "log out everywhere" ends: the operator's, never the
     * impersonated account's. Null when the request impersonates and the
     * admin's session cannot be found; the caller must not fall back to the
     * target then.
     */
    public function resolveSessionOwner(Request $request, User $current): ?User
    {
        return $this->resolveSessionAdmin($request)
            ?? (null === $this->claimedImpersonatorId($request) ? $current : null);
    }

    /**
     * Revoke the stashed admin refresh token in the DB, if present. During
     * impersonation the regular refresh cookie is cleared and the admin's real
     * refresh token lives in the stash, so a plain logout would revoke nothing.
     * Returns true when a stash token was actually revoked.
     */
    public function revokeStashedAdminRefreshToken(Request $request): bool
    {
        $stashRefresh = $request->cookies->get(self::ADMIN_REFRESH_STASH_COOKIE);
        if (!is_string($stashRefresh) || '' === $stashRefresh) {
            return false;
        }

        return $this->tokenService->revokeRefreshToken($stashRefresh);
    }

    /**
     * @throws AccessDeniedException
     */
    private function assertCanImpersonate(User $admin, User $target, Request $request): void
    {
        if (!$admin->isAdmin()) {
            throw new AccessDeniedException('Only administrators may impersonate users.');
        }

        if ($admin->getId() === $target->getId()) {
            throw new AccessDeniedException('You cannot impersonate yourself.');
        }

        if ($this->isImpersonating($request) || null !== $this->claimedImpersonatorId($request)) {
            throw new AccessDeniedException('Already impersonating — exit the current session first.');
        }

        $closed = AccountAccess::signIn($target);
        if (null !== $closed) {
            throw new AccessDeniedException(AccountAccess::message($closed));
        }

        // The firewall refuses every request of such an account, the request
        // that ends the impersonation included.
        if (!$this->partners->admits($target)) {
            throw new AccessDeniedException(AccountAccess::PARTNER_UNAVAILABLE_MESSAGE);
        }

        // A local test account has no session outside a development install,
        // an administrator's included.
        if (!$this->localTestAccounts->admits($target)) {
            throw new AccessDeniedException(AccountAccess::SUSPENDED_MESSAGE);
        }
    }

    /**
     * True when the mobile app sent this request: signed in with a Bearer
     * session token and without any session cookie. The marker is set by the
     * authenticator after it checked signature and expiry. API keys and tokens
     * in a URL never get it; a token made for a URL is refused here too.
     */
    private function isAppSession(Request $request): bool
    {
        return 'bearer' === $request->attributes->get(CookieTokenAuthenticator::SESSION_ATTRIBUTE)
            && true !== $request->attributes->get(TokenService::EXCHANGED_ATTRIBUTE)
            && !$this->hasRefreshCookie($request);
    }

    private function hasRefreshCookie(Request $request): bool
    {
        return $this->isImpersonating($request)
            || '' !== (string) $request->cookies->get(TokenService::REFRESH_COOKIE, '');
    }

    /** The refresh token the signed-in app presents, or null for a browser. */
    private function appRefreshToken(Request $request): ?string
    {
        return $this->isAppSession($request) ? BodyRefreshToken::of($request) : null;
    }

    /**
     * Both tokens of an app that renews its session. `/auth/refresh` is not
     * authenticated, so there is no session marker to ask for.
     *
     * @return array{refresh: string, access: string}|null
     */
    private function appRefreshPair(Request $request): ?array
    {
        if ($this->hasRefreshCookie($request)) {
            return null;
        }
        $refresh = BodyRefreshToken::of($request);
        $access = BodyRefreshToken::accessTokenOf($request);

        return null !== $refresh && null !== $access ? ['refresh' => $refresh, 'access' => $access] : null;
    }

    private function claimedImpersonatorId(Request $request): ?int
    {
        $claimed = $request->attributes->get(TokenService::IMPERSONATOR_ATTRIBUTE);

        return is_int($claimed) && $claimed > 0 ? $claimed : null;
    }

    private function claimedAdminOfAppSession(Request $request): ?User
    {
        $claimed = $this->claimedImpersonatorId($request);

        return null === $claimed ? null : $this->activeAdmin($this->userRepository->find($claimed));
    }

    /**
     * Recover the impersonated user id from the (possibly expired) access
     * cookie. Used by stop-audit so the row names the target, not the admin.
     * Returns null when the token is missing, unreadable, or the impersonator
     * claim does not match the admin resolved from the stash.
     */
    private function impersonationTargetIdFromRequest(Request $request, User $admin): ?int
    {
        $accessTokenString = $request->cookies->get(TokenService::ACCESS_COOKIE);
        if (!is_string($accessTokenString) || '' === $accessTokenString) {
            return null;
        }

        $payload = $this->tokenService->decodeAccessTokenIgnoringExpiry($accessTokenString);
        if (!$payload || !isset($payload['user_id'], $payload['impersonator_id'])) {
            return null;
        }

        if ((int) $payload['impersonator_id'] !== (int) $admin->getId()) {
            return null;
        }

        $targetId = (int) $payload['user_id'];

        return $targetId > 0 ? $targetId : null;
    }

    /**
     * Validate the stashed refresh token against the DB and return the admin
     * user it belongs to, or null on any failure (revoked, expired, demoted,
     * or suspended).
     */
    private function resolveAdminFromStashedRefresh(string $stashRefresh): ?User
    {
        return $this->activeAdmin($this->tokenService->validateRefreshToken($stashRefresh)?->getUser());
    }

    private function activeAdmin(?User $admin): ?User
    {
        // An administrator whose sign-in partner went off has no session of
        // their own any more, so none is refreshed, recovered or restored.
        if (!$admin instanceof User || !$admin->isAdmin() || !$admin->isActive() || !$this->partners->admits($admin)) {
            return null;
        }

        return $admin;
    }

    private function buildStashCookie(string $value, ?int $expire = null): Cookie
    {
        return $this->authCookieFactory->create(
            self::ADMIN_REFRESH_STASH_COOKIE,
            $value,
            $expire ?? (time() + self::STASH_TTL_SECONDS)
        );
    }
}
