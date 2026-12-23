<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Auth\OAuthLoginResponder;
use App\Service\Auth\OidcAuthorizeRedirect;
use App\Service\Auth\OidcLoginState;
use App\Service\Auth\OidcSignIn;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Keycloak OIDC Authentication Controller.
 *
 * Implements proper OIDC flow with PKCE (RFC 7636):
 * 1. User authenticates via Keycloak
 * 2. PKCE: code_challenge sent, code_verifier verified
 * 3. Keycloak issues Access + Refresh tokens
 * 4. Tokens stored in HttpOnly cookies
 * 5. On token expiry: Refresh via Keycloak
 * 6. If Keycloak rejects refresh: Session ends (user logged out from Keycloak)
 *
 * PKCE (Proof Key for Code Exchange) protects against authorization code interception attacks.
 * The state sent to the provider is a short id. {@see OidcLoginState} keeps the
 * verifier, so the provider's redirect stays inside a 4 kB header buffer.
 *
 * These routes sign in through the install's own provider (the `OIDC_*`
 * variables, key `keycloak`), read from {@see OidcProviders::main()}. The
 * flow itself is shared with the sign-in partners
 * ({@see OidcAuthorizeRedirect}, {@see OidcSignIn}).
 */
#[Route('/api/v1/auth/keycloak')]
class KeycloakAuthController extends AbstractController
{
    public function __construct(
        private OidcProviders $providers,
        private OidcAuthorizeRedirect $authorize,
        private OidcSignIn $signIn,
        private OidcLoginState $loginState,
        private OAuthLoginResponder $oauthLoginResponder,
        private LoggerInterface $logger,
        private string $frontendUrl,
    ) {
    }

    #[Route('/login', name: 'keycloak_auth_login', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/auth/keycloak/login',
        summary: 'Initiate Keycloak OAuth login with PKCE',
        description: 'Initiates OAuth 2.0 Authorization Code Flow with PKCE (RFC 7636) for enhanced security',
        tags: ['Authentication']
    )]
    public function login(Request $request): Response
    {
        try {
            $main = $this->providers->main() ?? throw new \RuntimeException('The OIDC provider is not configured (OIDC_DISCOVERY_URL is empty).');

            return $this->redirect($this->authorize->url($request, $main));
        } catch (\Exception $e) {
            $this->logger->error('Keycloak login initiation failed', ['exception' => $e]);

            return $this->redirect($this->frontendUrl.'/auth/callback?'.http_build_query([
                'error' => 'Failed to initiate Keycloak login',
                'provider' => 'keycloak',
            ]));
        }
    }

    #[Route('/callback', name: 'keycloak_auth_callback', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/auth/keycloak/callback',
        summary: 'Handle Keycloak OAuth callback',
        tags: ['Authentication']
    )]
    public function callback(Request $request): Response
    {
        $main = $this->providers->main();
        if (null === $main) {
            // Removed while the person was at the provider: the attempt is
            // spent, and the app that started it gets the answer.
            $state = $request->query->get('state');
            $attempt = is_string($state) && '' !== $state ? $this->loginState->consume($request, $state, OidcProvider::MAIN_KEY) : null;
            $this->logger->error('Keycloak callback without a configured provider (OIDC_DISCOVERY_URL is empty)');

            return $this->oauthLoginResponder->error(OidcProvider::MAIN_KEY, 'Failed to authenticate with Keycloak', $attempt['native'] ?? false);
        }

        return $this->signIn->callback($request, $main);
    }
}
