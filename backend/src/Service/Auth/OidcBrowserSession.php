<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\User;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Http\ClientAddress;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The browser session after an OIDC sign-in: the provider's tokens in the
 * HttpOnly OIDC cookies with the provider's key in `oidc_provider`, the
 * app's own tokens beside them, and the frontend's callback page.
 */
final readonly class OidcBrowserSession
{
    public function __construct(
        private OidcTokenService $oidcTokens,
        private TokenService $appTokens,
        private ImpersonationService $impersonation,
        private string $frontendUrl,
    ) {
    }

    /**
     * @param array{access_token: string, refresh_token: string|null, id_token: string|null, expires_in: int} $tokens
     */
    public function start(Request $request, User $user, OidcProvider $provider, array $tokens): RedirectResponse
    {
        $response = new RedirectResponse($this->frontendUrl.'/auth/callback?'.http_build_query([
            'success' => 'true',
            'provider' => $provider->key,
        ]));

        $this->oidcTokens->storeOidcTokens(
            $response,
            $tokens['access_token'],
            $tokens['refresh_token'],
            $tokens['expires_in'],
            $provider->key,
            $tokens['id_token'],
            newSession: true,
        );

        // The app's own tokens for internal use. An impersonation stash that
        // survived a session before this one on the browser is wiped.
        $this->appTokens->addAuthCookies(
            $response,
            $this->appTokens->generateAccessToken($user),
            $this->appTokens->generateRefreshToken($user, ClientAddress::resolve($request)),
        );
        $this->impersonation->attachClearStashCookies($response);

        return $response;
    }
}
