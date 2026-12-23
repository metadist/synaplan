<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Model\AccountLanguage;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The address that starts a sign-in at an OIDC provider: the authorization
 * code flow with PKCE (RFC 7636, S256), the provider's client and scopes,
 * and a state that only this provider's callback, in this browser, spends
 * ({@see OidcLoginState}).
 */
final readonly class OidcAuthorizeRedirect
{
    public function __construct(
        private OidcDiscovery $discovery,
        private OidcLoginState $loginState,
        private OidcScopeResolver $scopeResolver,
        private OidcAuthorizeParams $mainParams,
        private LoggerInterface $logger,
        private string $appUrl,
    ) {
    }

    /**
     * A browser attempt also puts its cookie on the response to `$request`.
     *
     * @throws \Throwable when the provider's discovery document cannot be read, or the attempt cannot be stored
     */
    public function url(Request $request, OidcProvider $provider): string
    {
        $document = $this->discovery->document($provider);
        $endpoint = $document['authorization_endpoint'] ?? null;
        if (!is_string($endpoint) || '' === $endpoint) {
            throw new \UnexpectedValueException('The discovery document names no authorization endpoint.');
        }

        $supported = $document['scopes_supported'] ?? null;
        $resolved = $this->scopeResolver->resolve($provider->client->scopes, is_array($supported) ? $supported : null);
        if ([] !== $resolved['replaced']) {
            $this->logger->info('OIDC scope adjusted to match the provider', [
                'provider' => $provider->key,
                'configured' => $provider->client->scopes,
                'requested' => $resolved['scopes'],
                'replaced' => $resolved['replaced'],
            ]);
        }

        // The verifier stays in the shared cache: Keycloak echoes the state
        // twice, and a signed blob of it overflows a 4 kB proxy buffer.
        $verifier = self::base64Url(random_bytes(32));
        $redirectUri = $this->appUrl.$provider->callbackPath();
        $params = [
            'client_id' => $provider->client->id,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $resolved['scopes'],
            'state' => $this->loginState->issue(
                $request,
                $verifier,
                $resolved['scopes'],
                $request->query->getBoolean('native'),
                AccountLanguage::normalize($request->query->get('language')),
                $provider->key,
            ),
            'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ];
        $params += $this->extraParams($provider);

        $this->logger->info('OIDC sign-in started with PKCE', [
            'provider' => $provider->key,
            'redirect_uri' => $redirectUri,
            'scopes' => $resolved['scopes'],
        ]);

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query($params);
    }

    /**
     * The main provider's extra parameters (`OIDC_BEARER_AUDIENCE`, the
     * organisation hint), unchanged. A partner asks for an audience only
     * when its entry names one other than its client.
     *
     * @return array<string, string>
     */
    private function extraParams(OidcProvider $provider): array
    {
        if ($provider->isMain()) {
            return $this->mainParams->params();
        }

        $audience = $provider->client->audience;

        return null !== $audience && $audience !== $provider->client->id ? ['audience' => $audience] : [];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
