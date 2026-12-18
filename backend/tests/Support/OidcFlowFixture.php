<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Controller\KeycloakAuthController;
use App\Controller\PartnerOidcController;
use App\Service\Auth\ImpersonationService;
use App\Service\Auth\OAuthLoginResponder;
use App\Service\Auth\OidcAuthorizeParams;
use App\Service\Auth\OidcAuthorizeRedirect;
use App\Service\Auth\OidcBrowserSession;
use App\Service\Auth\OidcLoginState;
use App\Service\Auth\OidcScopeResolver;
use App\Service\Auth\OidcSignIn;
use App\Service\Auth\OidcSignInAccounts;
use App\Service\Auth\OidcTokenService;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\Auth\TokenService;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the OIDC sign-in flow for a test: one discovery for every part,
 * so a list of mock responses is read in the order the flow asks.
 */
final readonly class OidcFlowFixture
{
    public OidcDiscovery $discovery;

    public function __construct(
        public HttpClientInterface $http,
        public OidcProviders $providers,
        public OidcLoginState $state,
        public string $appUrl = 'https://api.example.com',
        public string $frontendUrl = 'https://app.example.com',
    ) {
        $this->discovery = new OidcDiscovery($http, new NullLogger(), $providers);
    }

    public function authorize(?OidcAuthorizeParams $mainParams = null): OidcAuthorizeRedirect
    {
        return new OidcAuthorizeRedirect(
            $this->discovery,
            $this->state,
            new OidcScopeResolver(),
            $mainParams ?? new OidcAuthorizeParams(OidcAccessPolicyFixture::open()),
            new NullLogger(),
            $this->appUrl,
        );
    }

    public function session(OidcTokenService $oidcTokens, TokenService $appTokens, ImpersonationService $impersonation): OidcBrowserSession
    {
        return new OidcBrowserSession($oidcTokens, $appTokens, $impersonation, $this->frontendUrl);
    }

    public function signIn(OidcTokenService $oidcTokens, OidcSignInAccounts $accounts, OAuthLoginResponder $responder, OidcBrowserSession $session): OidcSignIn
    {
        return new OidcSignIn(
            $this->http,
            $this->discovery,
            $this->state,
            new OidcScopeResolver(),
            $oidcTokens,
            $accounts,
            $responder,
            $session,
            new NullLogger(),
            $this->appUrl,
        );
    }

    public function keycloakController(OidcSignIn $signIn, OAuthLoginResponder $responder, ?OidcAuthorizeParams $mainParams = null): KeycloakAuthController
    {
        return new KeycloakAuthController($this->providers, $this->authorize($mainParams), $signIn, $this->state, $responder, new NullLogger(), $this->frontendUrl);
    }

    public function partnerController(OidcSignIn $signIn, OAuthLoginResponder $responder, ?OidcAuthorizeParams $mainParams = null): PartnerOidcController
    {
        return new PartnerOidcController($this->providers, $this->authorize($mainParams), $signIn, $this->state, $responder, new NullLogger());
    }
}
