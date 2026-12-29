<?php

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Auth\OidcAccessDeniedException;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\TokenService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Cookie-based Token Authenticator.
 *
 * Validates access tokens from HttpOnly cookies.
 * Supports both app tokens and OIDC tokens (Keycloak).
 * Falls back to Authorization header for API compatibility.
 *
 * Credential-exchange routes under `/api/v1/auth/` (login, refresh, OAuth
 * callbacks, …) are never claimed. Those endpoints prove identity with a
 * password, a DB-backed refresh token, or an IdP code. A stale 5-minute
 * access cookie — expired during a deploy, or signed with a previous
 * `APP_SECRET` — must not 401 them, or every user is locked out across a
 * container restart even though `BTOKENS` still holds a valid 30-day
 * refresh row.
 */
class CookieTokenAuthenticator extends AbstractAuthenticator
{
    /**
     * Set on a request signed in with Synaplan's own session: the access
     * cookie, or the same token as a Bearer header from the native app. The
     * value says which (`cookie` or `bearer`). API keys, query tokens and
     * tokens of other services never carry it.
     */
    public const SESSION_ATTRIBUTE = '_synaplan_session';

    /**
     * `/api/v1/auth/*` routes that authenticate via the access cookie.
     * Every other path under that prefix is a credential exchange.
     *
     * @var list<string>
     */
    /**
     * Public endpoints for people without an account. A stale access or OIDC
     * cookie (APP_SECRET rotated, account deleted) must not turn them into a
     * 401 before they start.
     */
    private const ANONYMOUS_PATHS = [
        '/api/v1/checkout/start',
        '/api/v1/checkout/claim',
        '/api/v1/auth/email-link',
        '/api/v1/auth/email-link/consume',
        '/api/v1/auth/code-signup',
        '/api/v1/auth/code-signup/consume',
    ];

    private const ACCESS_COOKIE_AUTH_PATHS = [
        '/api/v1/auth/me',
        '/api/v1/auth/logout',
        '/api/v1/auth/revoke-all',
        '/api/v1/auth/token',
    ];

    /**
     * Public routes the SPA needs before anyone can sign in. A cookie that no
     * longer validates (user deleted, `APP_SECRET` rotated by a reinstall) is
     * treated as "not signed in" here instead of a 401, otherwise the browser
     * never learns that the setup wizard is open and ends on a login that
     * answers 503 SETUP_REQUIRED.
     *
     * @var list<string>
     */
    private const ANONYMOUS_ON_FAILURE_PATHS = [
        '/api/v1/config/runtime',
        '/api/v1/setup/state',
        '/api/v1/setup/admin',
    ];

    public function __construct(
        private TokenService $tokenService,
        private OidcTokenService $oidcTokenService,
        private UserRepository $userRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        if ($this->isCredentialExchangePath($request) || \in_array($request->getPathInfo(), self::ANONYMOUS_PATHS, true)) {
            return false;
        }

        // Defer to ApiKeyAuthenticator when non-empty API key signals are present
        $apiKeyHeader = $request->headers->get('X-API-Key');
        if (is_string($apiKeyHeader) && '' !== trim($apiKeyHeader)) {
            return false;
        }

        $apiKeyQuery = $request->query->get('api_key');
        if (is_string($apiKeyQuery) && '' !== trim($apiKeyQuery)) {
            return false;
        }

        $authHeader = (string) $request->headers->get('Authorization', '');
        if (str_starts_with($authHeader, 'Bearer sk_')) {
            return false;
        }

        // Defer to OidcBearerAuthenticator for JWT Bearer tokens when no cookies are present.
        // JWTs have 3 dot-separated parts; app tokens use HMAC format (2 parts).
        // An empty cookie counts as absent, so it cannot pull a Bearer token
        // into the cookie session path.
        if (str_starts_with($authHeader, 'Bearer ')
            && null === self::cookie($request, TokenService::ACCESS_COOKIE)
            && null === self::cookie($request, OidcTokenService::OIDC_ACCESS_COOKIE)
        ) {
            $token = substr($authHeader, 7);
            if (3 === count(explode('.', $token))) {
                return false;
            }
        }

        return $request->cookies->has(TokenService::ACCESS_COOKIE)
            || $request->cookies->has(OidcTokenService::OIDC_ACCESS_COOKIE)
            || $request->headers->has('Authorization');
    }

    public function authenticate(Request $request): Passport
    {
        $token = $this->extractToken($request);

        if (!$token) {
            throw new CustomUserMessageAuthenticationException('No access token provided');
        }

        // Check if OIDC token (try OIDC validation first if OIDC cookies present).
        // Only the cookie's own token takes this path: a token from the
        // Authorization header is never an OIDC session token, so a sign-in
        // partner's token cannot authenticate as a Bearer token through it.
        $oidcCookie = self::cookie($request, OidcTokenService::OIDC_ACCESS_COOKIE);
        if (null !== $oidcCookie) {
            $oidcProvider = $request->cookies->get(OidcTokenService::OIDC_PROVIDER_COOKIE, 'keycloak');

            // Try OIDC token validation. A policy refusal is not an expired
            // token: falling back to the app cookie would keep the session.
            try {
                $user = $this->oidcTokenService->getUserFromOidcToken($oidcCookie, $oidcProvider);
            } catch (OidcAccessDeniedException) {
                throw new CustomUserMessageAuthenticationException('Authentication failed');
            }

            if ($user) {
                $this->logger->debug('OIDC token authenticated successfully', [
                    'user_id' => $user->getId(),
                    'provider' => $oidcProvider,
                ]);
                $request->attributes->set(self::SESSION_ATTRIBUTE, 'cookie');

                return new SelfValidatingPassport(
                    new UserBadge((string) $user->getId(), fn (): User => $user)
                );
            }

            // OIDC validation failed - fall back to app token if available
            $this->logger->debug('OIDC token validation failed, falling back to app token');
            $appToken = $request->cookies->get(TokenService::ACCESS_COOKIE);
            if ($appToken) {
                $token = $appToken;
            } else {
                throw new CustomUserMessageAuthenticationException('OIDC token expired');
            }
        }

        // Fall back to app token validation
        $payload = $this->tokenService->validateAccessToken($token);

        if (!$payload) {
            throw new CustomUserMessageAuthenticationException('Invalid or expired access token');
        }

        $userId = $payload['user_id'] ?? null;

        if (!$userId) {
            throw new CustomUserMessageAuthenticationException('Invalid token payload');
        }

        $this->tokenService->noteAccessToken($request, $payload);
        $request->attributes->set(self::SESSION_ATTRIBUTE, $request->cookies->has(TokenService::ACCESS_COOKIE) ? 'cookie' : 'bearer');

        return new SelfValidatingPassport(
            new UserBadge((string) $userId, function (string $userIdentifier) {
                $user = $this->userRepository->find((int) $userIdentifier);

                if (!$user) {
                    throw new CustomUserMessageAuthenticationException('User not found');
                }

                return $user;
            })
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Let the request continue
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        if (\in_array($request->getPathInfo(), self::ANONYMOUS_ON_FAILURE_PATHS, true)) {
            return null;
        }

        // Return 401 with info about the error
        return new JsonResponse([
            'error' => 'Authentication failed',
            'message' => $exception->getMessage(),
            'code' => 'AUTH_FAILED',
        ], Response::HTTP_UNAUTHORIZED);
    }

    /**
     * A cookie's value, or null when it is missing or empty.
     */
    private static function cookie(Request $request, string $name): ?string
    {
        $value = $request->cookies->get($name);

        return is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * Extract token from cookie or header.
     *
     * Priority: OIDC token > App token > Authorization header
     */
    private function extractToken(Request $request): ?string
    {
        // First try OIDC token (if present)
        $oidcToken = $request->cookies->get(OidcTokenService::OIDC_ACCESS_COOKIE);
        if ($oidcToken) {
            return $oidcToken;
        }

        // Then try app token
        $appToken = $request->cookies->get(TokenService::ACCESS_COOKIE);
        if ($appToken) {
            return $appToken;
        }

        // Fall back to Authorization header (for API clients)
        $authHeader = $request->headers->get('Authorization');
        if ($authHeader && str_starts_with($authHeader, 'Bearer ')) {
            return substr($authHeader, 7);
        }

        return null;
    }

    /**
     * Login, refresh and the other public `/api/v1/auth/*` exchanges must run
     * even when the browser still sends an expired or unsigned access cookie.
     */
    private function isCredentialExchangePath(Request $request): bool
    {
        $path = $request->getPathInfo();
        if (!str_starts_with($path, '/api/v1/auth/')) {
            return false;
        }

        return !\in_array($path, self::ACCESS_COOKIE_AUTH_PATHS, true);
    }
}
