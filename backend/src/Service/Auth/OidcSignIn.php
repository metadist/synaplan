<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Model\AccountLanguage;
use App\Security\AccountAccess;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The callback of an OIDC sign-in, the same for the main provider and for
 * every partner: spend the state the provider's login issued, exchange the
 * code with the provider's client and the PKCE verifier, validate the
 * access token against that provider, find or make the account by the
 * provider's rules, then start the browser session or hand off to the app.
 *
 * A refusal by the rules answers with one generic sentence and the code
 * `oidc_not_authorized`, so it never says which rule failed or that an
 * email exists.
 */
final readonly class OidcSignIn
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private OidcDiscovery $discovery,
        private OidcLoginState $loginState,
        private OidcScopeResolver $scopeResolver,
        private OidcTokenService $oidcTokens,
        private OidcSignInAccounts $accounts,
        private OAuthLoginResponder $responder,
        private OidcBrowserSession $browserSession,
        private LoggerInterface $logger,
        private string $appUrl,
    ) {
    }

    public function callback(Request $request, OidcProvider $provider): Response
    {
        $oauthError = $request->query->get('error');
        if (is_string($oauthError) && '' !== $oauthError) {
            return $this->rejected($request, $provider, $oauthError);
        }

        // The attempt lives in the shared cache; the state is only its id.
        $state = $request->query->get('state');
        $attempt = is_string($state) && '' !== $state ? $this->loginState->consume($request, $state, $provider->key) : null;
        if (null === $attempt) {
            $this->logger->error('OIDC state validation failed', [
                'provider' => $provider->key,
                'state_present' => is_string($state) && '' !== $state,
            ]);

            return $this->responder->error($provider->key, 'Invalid state parameter', false, ['error_code' => LoginState::RESTART_CODE]);
        }

        $native = $attempt['native'];
        $code = $request->query->get('code');
        if (!is_string($code) || '' === $code) {
            return $this->failed($provider, $native, 'Authorization code not received');
        }

        try {
            if ($this->answeredByAnotherIssuer($request, $provider)) {
                $this->logger->warning('OIDC callback refused: the authorization response names another issuer', ['provider' => $provider->key]);

                return $this->failed($provider, $native);
            }

            $tokens = $this->exchange($provider, $code, $attempt['pkce_verifier'], $attempt['scopes']);

            // The same validation the refresh path applies, so an audience
            // misconfiguration is refused here and not five minutes into the
            // session (#1520).
            $claims = $this->oidcTokens->resolveLoginClaims($tokens['access_token'], $provider->key);
            if (null === $claims) {
                return $this->failed($provider, $native);
            }

            $user = $this->accounts->signIn($provider, $claims, $tokens['refresh_token'], AccountLanguage::normalize($attempt['language']));

            // The native app cannot use cross-origin OIDC cookies: it gets its
            // own tokens through the deep-link handoff. A closed account also
            // leaves through the responder before any cookie is set.
            if ($native || null !== AccountAccess::signIn($user)) {
                return $this->responder->success($user, $request, $provider->key, $native);
            }

            $response = $this->browserSession->start($request, $user, $provider, $tokens);
            $this->logger->info('OIDC sign-in successful', ['provider' => $provider->key, 'user_id' => $user->getId()]);

            return $response;
        } catch (OidcAccessDeniedException) {
            // The rule that refused already logged its reason; the browser
            // learns nothing about it, and no account was created.
            return $this->responder->error(
                $provider->key,
                OidcAccessDeniedException::USER_MESSAGE,
                $native,
                ['error_code' => OidcAccessDeniedException::ERROR_CODE],
            );
        } catch (\Exception $e) {
            $this->logger->error('OIDC callback failed', ['provider' => $provider->key, 'exception' => $e]);

            return $this->failed($provider, $native);
        }
    }

    /**
     * RFC 9207: a partner's callback takes a code only from the partner's own
     * issuer. An `iss` that names another issuer is refused, and so is an
     * answer without `iss` when the partner's document promises one, so a
     * code that another provider issued never reaches this partner's token
     * endpoint (a mix-up attack). The main provider's callback stays as it
     * was: behind a proxy its issuer can read differently in the browser.
     *
     * @throws \Throwable when the partner's document cannot be read
     */
    private function answeredByAnotherIssuer(Request $request, OidcProvider $provider): bool
    {
        if ($provider->isMain()) {
            return false;
        }

        $issuer = $request->query->get('iss');
        if (is_string($issuer) && '' !== $issuer) {
            return $issuer !== $provider->client->issuer;
        }

        return true === ($this->discovery->document($provider)['authorization_response_iss_parameter_supported'] ?? false);
    }

    /**
     * The authorization code for the provider's tokens, with its client and
     * the PKCE verifier (RFC 7636).
     *
     * @return array{access_token: string, refresh_token: string|null, id_token: string|null, expires_in: int}
     *
     * @throws \Throwable when the provider answers without an access token
     */
    private function exchange(OidcProvider $provider, string $code, string $verifier, string $scopes): array
    {
        $endpoint = $this->discovery->document($provider)['token_endpoint'] ?? null;
        if (!is_string($endpoint) || '' === $endpoint) {
            throw new \UnexpectedValueException('The discovery document names no token endpoint.');
        }

        $data = $this->httpClient->request('POST', $endpoint, [
            ...$this->discovery->requestOptions($provider, $endpoint),
            'body' => [
                'code' => $code,
                'client_id' => $provider->client->id,
                'client_secret' => $provider->client->secret(),
                'redirect_uri' => $this->appUrl.$provider->callbackPath(),
                'grant_type' => 'authorization_code',
                'code_verifier' => $verifier,
            ],
        ])->toArray();

        $accessToken = $data['access_token'] ?? null;
        if (!is_string($accessToken) || '' === $accessToken) {
            throw new \UnexpectedValueException('The provider answered without an access token.');
        }

        $refreshToken = is_string($data['refresh_token'] ?? null) && '' !== $data['refresh_token'] ? $data['refresh_token'] : null;
        if (null === $refreshToken) {
            $offline = $this->scopeResolver->requestsRefreshToken($scopes);
            $this->logger->log(
                $offline ? 'warning' : 'info',
                $offline
                    ? 'No refresh token received despite requesting a refresh scope'
                    : 'No refresh token received (refresh scope not requested, app token provides fallback)',
                ['provider' => $provider->key, 'scopes_requested' => $scopes],
            );
        }

        $idToken = $data['id_token'] ?? null;
        $expiresIn = $data['expires_in'] ?? null;

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'id_token' => is_string($idToken) && '' !== $idToken ? $idToken : null,
            'expires_in' => is_numeric($expiresIn) ? (int) $expiresIn : 300,
        ];
    }

    /** The provider refused the authorization (`?error=` on the callback). */
    private function rejected(Request $request, OidcProvider $provider, string $oauthError): Response
    {
        $description = $request->query->get('error_description');
        $description = is_string($description) ? $description : null;
        $state = $request->query->get('state');
        $attempt = is_string($state) && '' !== $state ? $this->loginState->consume($request, $state, $provider->key) : null;

        $failure = $this->scopeResolver->describeAuthorizationError($oauthError, $description);
        $this->logger->warning('OIDC authorization rejected by the provider', [
            'provider' => $provider->key,
            'error' => $oauthError,
            'error_description' => $description,
            'scopes' => $provider->client->scopes,
            'error_code' => $failure['code'],
        ]);

        $extra = ['error_code' => $failure['code']];
        if (null !== $failure['scope']) {
            $extra['scope'] = $failure['scope'];
        }

        return $this->responder->error($provider->key, $failure['message'], $attempt['native'] ?? false, $extra);
    }

    /**
     * The answer to a sign-in that did not work, without its reason. A
     * partner's names the code the callback page translates
     * ({@see OidcScopeResolver::CODE_FAILED}), so the person reads a
     * sentence instead of the English message. The main provider's answer
     * stays as it was.
     */
    private function failed(OidcProvider $provider, bool $native, ?string $message = null): Response
    {
        if ($provider->isMain()) {
            return $this->responder->error($provider->key, $message ?? 'Failed to authenticate with Keycloak', $native);
        }

        return $this->responder->error(
            $provider->key,
            $message ?? 'Failed to authenticate with the sign-in partner',
            $native,
            ['error_code' => OidcScopeResolver::CODE_FAILED],
        );
    }
}
