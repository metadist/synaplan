<?php

declare(strict_types=1);

namespace App\Service\Auth;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Ends the session a sign-out request belongs to, on the server.
 *
 * A browser presents its refresh token as a cookie. The native app keeps no
 * cookies and sends the token in the JSON body ({@see BodyRefreshToken}); a
 * sign-out that only deleted it from the phone left the session open here
 * until it expired. Every refresh token the request presents is revoked.
 * Whoever knows a refresh token holds its session, so presenting it is all
 * it takes, as with the cookie. The caller learns nothing about the token:
 * unknown, expired and already revoked ones end the same way.
 *
 * The cookies themselves are cleared by the caller, on its response.
 */
final readonly class SessionSignOut
{
    /**
     * Where the identity provider sends the browser after its own sign-out.
     * Not `/login`: with OIDC_AUTO_REDIRECT that page signs the person in again.
     */
    private const POST_LOGOUT_PATH = '/logged-out';

    private const DEFAULT_FRONTEND_URL = 'http://localhost:5173';

    public function __construct(
        private TokenService $tokenService,
        private ImpersonationService $impersonationService,
        private OidcTokenService $oidcTokenService,
        private LoggerInterface $logger,
        #[Autowire('%env(default::FRONTEND_URL)%')]
        private ?string $frontendUrl = null,
    ) {
    }

    /**
     * @return string|null the identity provider's sign-out page when the session came from one
     */
    public function end(Request $request): ?string
    {
        foreach ($this->presentedRefreshTokens($request) as $refreshToken) {
            $this->tokenService->revokeRefreshToken($refreshToken);
        }

        // During impersonation the regular refresh cookie is cleared and the
        // admin's real refresh token sits in the stash. Revoke it too, so a
        // sign-out mid-impersonation ends the admin session in the database
        // and not only the cleared cookie.
        $this->impersonationService->revokeStashedAdminRefreshToken($request);

        $logoutUrl = $this->endOidcSession($request);
        $this->logger->info('User logged out');

        return $logoutUrl;
    }

    /**
     * @return list<string>
     */
    private function presentedRefreshTokens(Request $request): array
    {
        $presented = array_filter(
            [self::cookie($request, TokenService::REFRESH_COOKIE), BodyRefreshToken::of($request)],
            static fn (?string $token): bool => null !== $token,
        );

        return array_values(array_unique($presented));
    }

    /**
     * Revoke the tokens at the identity provider (Keycloak, Google, ...) and
     * name its sign-out page, which the browser has to visit to end the
     * session there.
     */
    private function endOidcSession(Request $request): ?string
    {
        $accessToken = self::cookie($request, OidcTokenService::OIDC_ACCESS_COOKIE);
        $provider = self::cookie($request, OidcTokenService::OIDC_PROVIDER_COOKIE);
        if (null === $accessToken || null === $provider) {
            return null;
        }

        $this->logger->info('OIDC user logout initiated', ['provider' => $provider]);

        $revoked = $this->oidcTokenService->revokeOidcTokens(
            $accessToken,
            self::cookie($request, OidcTokenService::OIDC_REFRESH_COOKIE),
            $provider,
        );
        if ($revoked) {
            $this->logger->info('OIDC tokens revoked successfully', ['provider' => $provider]);
        }

        $logoutUrl = $this->oidcTokenService->getEndSessionUrl(
            rtrim($this->frontendUrl ?? self::DEFAULT_FRONTEND_URL, '/').self::POST_LOGOUT_PATH,
            $provider,
            self::cookie($request, OidcTokenService::OIDC_ID_TOKEN_COOKIE),
        );
        if (null === $logoutUrl || '' === $logoutUrl) {
            return null;
        }

        // The URL carries the id token as a hint: it stays out of the log.
        $this->logger->debug('OIDC logout URL generated', ['provider' => $provider]);

        return $logoutUrl;
    }

    private static function cookie(Request $request, string $name): ?string
    {
        $value = $request->cookies->get($name);

        return is_string($value) && '' !== $value ? $value : null;
    }
}
