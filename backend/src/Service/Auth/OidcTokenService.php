<?php

namespace App\Service\Auth;

use App\Entity\User;
use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use App\Service\PlatformLink\PlatformBearerAttribution;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OIDC Token Service for Keycloak Integration.
 *
 * Handles the proper OIDC flow:
 * 1. Keycloak issues Access + Refresh tokens
 * 2. On token expiry: Refresh token sent to Keycloak → new Access token
 * 3. If Keycloak rejects refresh (user logged out) → session ends
 *
 * Every method takes the provider key the `oidc_provider` cookie names
 * (`keycloak` for the install's own provider) and works with that
 * provider's client, discovery document and audience only. An unknown key
 * resolves to nothing, like a token that fails validation.
 */
final class OidcTokenService
{
    // Cookie names for OIDC tokens
    public const OIDC_ACCESS_COOKIE = 'oidc_access_token';
    public const OIDC_REFRESH_COOKIE = 'oidc_refresh_token';
    public const OIDC_ID_TOKEN_COOKIE = 'oidc_id_token';
    public const OIDC_PROVIDER_COOKIE = 'oidc_provider';

    public function __construct(
        private HttpClientInterface $httpClient,
        private OidcSessionAccounts $accounts,
        private LoggerInterface $logger,
        private JwtValidator $jwtValidator,
        private AuthCookieFactory $authCookieFactory,
        private OidcAccessPolicy $accessPolicy,
        private OidcProviders $providers,
        private OidcDiscovery $discovery,
    ) {
    }

    private ?PlatformBearerAttribution $clouds = null;

    /**
     * Wired from the container. A constructor argument would grow a
     * constructor that is already over the size limit.
     */
    public function setClouds(PlatformBearerAttribution $clouds): void
    {
        $this->clouds = $clouds;
    }

    /**
     * The provider a key names. Null, with a log line, when the key is
     * unknown, has no settings or names a partner that is turned off.
     *
     * The audience a provider's tokens must carry is its client's: for the
     * main provider OIDC_BEARER_AUDIENCE, else OIDC_CLIENT_ID, else none
     * ({@see OidcProvider::main()}). The bearer path fails closed without
     * one; the cookie path tolerates it, as it always did.
     */
    private function provider(string $key): ?OidcProvider
    {
        $provider = $this->providers->get($key);
        if (null === $provider) {
            $this->logger->warning('OIDC provider unknown, not configured or turned off', ['provider' => $key]);
        }

        return $provider;
    }

    /**
     * The tokens a refresh returned, with its id_token when the provider
     * sent one, so the RP-Initiated Logout hint stays current instead of the
     * stale login-time token (#472). A null id_token leaves that cookie.
     *
     * @param array<string, mixed> $tokens the answer of {@see refreshAtProvider()} or {@see refreshOidcTokens()}
     */
    public function storeRefreshedTokens(Response $response, array $tokens, string $provider): void
    {
        $this->storeOidcTokens($response, $tokens['access_token'], $tokens['refresh_token'], $tokens['expires_in'], $provider, $tokens['id_token'] ?? null);
    }

    /**
     * Store OIDC tokens from provider (Keycloak).
     *
     * A refresh may come without an ID token and keeps the one the session
     * has. A new sign-in ($newSession) never keeps one: an ID token left by
     * the provider before would go to this provider's logout as its
     * `id_token_hint`.
     */
    public function storeOidcTokens(
        Response $response,
        string $accessToken,
        ?string $refreshToken,
        int $expiresIn,
        string $provider = 'keycloak',
        ?string $idToken = null,
        bool $newSession = false,
    ): Response {
        // Access token cookie (shorter lifetime based on token expiry)
        $accessExpiry = time() + min($expiresIn, 3600); // Max 1 hour
        $response->headers->setCookie($this->createCookie(
            self::OIDC_ACCESS_COOKIE,
            $accessToken,
            $accessExpiry
        ));

        // Refresh token cookie (longer lifetime) — only set when provider returned one
        if ($refreshToken) {
            $response->headers->setCookie($this->createCookie(
                self::OIDC_REFRESH_COOKIE,
                $refreshToken,
                time() + 86400 * 30 // 30 days
            ));
        } else {
            // Clear any stale refresh cookie from a previous session (e.g. scopes changed at deploy time)
            $response->headers->setCookie($this->createCookie(self::OIDC_REFRESH_COOKIE, '', 1));
        }

        // ID token cookie (needed for RP-Initiated Logout id_token_hint)
        if ($idToken) {
            $response->headers->setCookie($this->createCookie(
                self::OIDC_ID_TOKEN_COOKIE,
                $idToken,
                time() + 86400 * 30
            ));
        } elseif ($newSession) {
            $response->headers->setCookie($this->createCookie(self::OIDC_ID_TOKEN_COOKIE, '', 1));
        }

        // Provider cookie (to know which OIDC provider to refresh against)
        $response->headers->setCookie($this->createCookie(
            self::OIDC_PROVIDER_COOKIE,
            $provider,
            time() + 86400 * 30
        ));

        return $response;
    }

    /**
     * Refresh OIDC tokens using the refresh token.
     * Returns new tokens or null if refresh failed (user logged out from Keycloak).
     */
    public function refreshOidcTokens(string $refreshToken, string $provider = 'keycloak'): ?array
    {
        try {
            return $this->refreshAtProvider($refreshToken, $provider);
        } catch (OidcProviderUnavailableException) {
            return null;
        }
    }

    /**
     * The refresh, telling a refusal from an outage. Null means the session
     * is over: the provider refused the refresh token, answered without an
     * access token, is not configured or turned off, or the discovery refuses
     * it (its document names another issuer or an address it may not use, or
     * its token address now reaches a private host).
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int, token_type: string, id_token: string|null}|null
     *
     * @throws OidcProviderUnavailableException when the provider gave no
     *                                          answer: no discovery document,
     *                                          a failed request, a 5xx, 408
     *                                          or 429, or a token host with
     *                                          no DNS answer. The refresh
     *                                          token was not refused and
     *                                          still stands.
     */
    public function refreshAtProvider(string $refreshToken, string $provider): ?array
    {
        $oidc = $this->provider($provider);
        if (null === $oidc) {
            return null;
        }

        try {
            $discovery = $this->discovery->document($oidc);

            $response = $this->httpClient->request('POST', $discovery['token_endpoint'], [
                ...$this->discovery->requestOptions($oidc, $discovery['token_endpoint']),
                'body' => [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $refreshToken,
                    'client_id' => $oidc->client->id,
                    'client_secret' => $oidc->client->secret(),
                ],
            ]);

            $status = $response->getStatusCode();
            if (200 !== $status) {
                $this->logger->warning('OIDC token refresh failed', [
                    'status' => $status,
                    'provider' => $provider,
                ]);
                if (self::isNoAnswer($status)) {
                    throw new OidcProviderUnavailableException(sprintf('The provider answered the refresh with status %d.', $status));
                }

                return null;
            }

            $tokens = OidcRefreshAnswer::tokens($response->toArray(), $refreshToken);
            if (null === $tokens) {
                // The provider may have spent the old refresh token with this answer.
                $this->logger->error('OIDC token refresh refused: the answer carries no access token', ['provider' => $provider]);

                return null;
            }
            $this->logger->info('OIDC tokens refreshed successfully', ['provider' => $provider, 'expires_in' => $tokens['expires_in']]);

            return $tokens;
        } catch (OidcProviderUnavailableException $unavailable) {
            throw $unavailable;
        } catch (\UnexpectedValueException $refused) {
            // OidcDiscovery refuses the provider; nothing went quiet.
            $this->logger->error('OIDC token refresh refused: the provider\'s discovery refuses it', [
                'error' => $refused->getMessage(),
                'provider' => $provider,
            ]);

            return null;
        } catch (\Exception $e) {
            $this->logger->error('OIDC token refresh error', [
                'error' => $e->getMessage(),
                'provider' => $provider,
            ]);

            throw new OidcProviderUnavailableException('The provider did not answer the refresh.', 0, $e);
        }
    }

    /**
     * A status that says nothing about the refresh token: the provider is
     * down or busy. Every other status but 200 is its refusal.
     */
    private static function isNoAnswer(int $status): bool
    {
        return $status >= 500 || 408 === $status || 429 === $status;
    }

    /**
     * Validate OIDC access token using JWT signature verification.
     *
     * This replaces the old UserInfo endpoint call with proper JWT validation:
     * - Fetches JWKS (JSON Web Key Set) from provider
     * - Verifies JWT signature (RS256/ES256)
     * - Validates claims (exp, iss, aud)
     *
     * Performance improvement: ~50-200ms → <5ms (no HTTP call!)
     * Security improvement: Cryptographic signature verification
     *
     * A provider whose keys cannot be read gives null, as an invalid token
     * does: the request then falls back to the app token.
     *
     * @throws OidcAccessDeniedException when the token is valid but the instance policy refuses it
     */
    public function validateOidcToken(string $accessToken, string $provider = 'keycloak'): ?array
    {
        $oidc = $this->provider($provider);
        if (null === $oidc) {
            return null;
        }

        try {
            return $this->sessionClaims($oidc, $accessToken);
        } catch (OidcProviderUnavailableException) {
            return null;
        }
    }

    /**
     * The claims of a session token, checked against the provider's keys.
     *
     * @return array<string, mixed>|null
     *
     * @throws OidcAccessDeniedException        when the token is valid but the instance policy refuses it
     * @throws OidcProviderUnavailableException when the provider's keys could not be read
     */
    private function sessionClaims(OidcProvider $oidc, string $accessToken): ?array
    {
        $provider = $oidc->key;
        try {
            $discovery = $this->discovery->document($oidc);

            // Validate JWT signature + claims, including audience.
            // Symmetric with validateBearerToken(): both paths use the
            // OIDC_BEARER_AUDIENCE → OIDC_CLIENT_ID fallback. The Keycloak
            // client must have a hardcoded audience mapper so its tokens
            // carry aud=<client_id> (otherwise Keycloak only emits
            // aud=account and validation fails).
            $claims = $this->jwtValidator->validateToken(
                token: $accessToken,
                jwksUri: $discovery['jwks_uri'],
                expectedIssuer: $discovery['issuer'],
                expectedAudience: $oidc->client->audience,
                requestOptions: fn (): array => $this->discovery->requestOptions($oidc, $discovery['jwks_uri']),
                requireExpiry: !$oidc->isMain(),
            );

            if (!$claims) {
                $this->logger->debug('JWT validation failed', ['provider' => $provider]);

                return null;
            }

            // A policy refusal must not look like an expired token: callers
            // fall back to the internal app token on null, which would keep a
            // person signed in after their organization or role was revoked.
            // The policy is the main provider's; partners have none.
            if ($oidc->isMain()) {
                $this->accessPolicy->assertAllowed($claims, 'session');
            }

            // A cloud's token is limited on the bearer path. Presented as the
            // session cookie it would be a full session, so it is refused here.
            $azp = $claims['azp'] ?? null;
            if (is_string($azp) && $azp !== $oidc->client->id && true === $this->clouds?->namesCloud($claims)) {
                $this->logger->warning('A cloud client token was presented as a session cookie', ['azp' => $azp]);

                return null;
            }

            // A partner's manager role is read from the whole token.
            if (!$oidc->isMain()) {
                return $claims;
            }

            // Return claims in same format as before (for compatibility)
            return [
                'sub' => $claims['sub'] ?? null,
                'iss' => $claims['iss'] ?? null,
                'email' => $claims['email'] ?? null,
                'email_verified' => $claims['email_verified'] ?? null,
                'preferred_username' => $claims['preferred_username'] ?? null,
                'given_name' => $claims['given_name'] ?? null,
                'family_name' => $claims['family_name'] ?? null,
                'name' => $claims['name'] ?? null,
            ];
        } catch (OidcAccessDeniedException|OidcProviderUnavailableException $rethrown) {
            throw $rethrown;
        } catch (\Exception $e) {
            $this->logger->error('OIDC token validation error', [
                'error' => $e->getMessage(),
                'provider' => $provider,
            ]);

            return null;
        }
    }

    /**
     * Validate OIDC bearer token with full claims and audience check.
     *
     * Unlike validateOidcToken(), this returns ALL JWT claims (including role claims
     * like realm_access, resource_access, groups) and enforces an audience check.
     * Used by OidcBearerAuthenticator for externally supplied tokens (token exchange).
     *
     * @return array<string, mixed>|null Full JWT claims if valid, null otherwise
     */
    public function validateBearerToken(string $accessToken, string $provider = 'keycloak'): ?array
    {
        // Only the main provider's tokens are accepted as `Bearer` (paired
        // clouds, token exchange). A sign-in partner's token never is.
        if (OidcProvider::MAIN_KEY !== $provider) {
            return null;
        }

        $claims = $this->validateJwtClaims($accessToken, $provider);
        if (null === $claims) {
            return null;
        }

        try {
            $this->accessPolicy->assertAllowed($claims, 'bearer');
        } catch (OidcAccessDeniedException) {
            return null;
        }

        return $claims;
    }

    /**
     * Signature (JWKS), iss, exp and aud — no instance policy.
     *
     * @return array<string, mixed>|null
     */
    private function validateJwtClaims(string $accessToken, string $provider): ?array
    {
        $oidc = $this->provider($provider);
        if (null === $oidc) {
            return null;
        }

        $expectedAudience = $oidc->client->audience;
        if (null === $expectedAudience) {
            $this->logger->error('OIDC bearer auth: no audience configured (set OIDC_CLIENT_ID or OIDC_BEARER_AUDIENCE)');

            return null;
        }

        try {
            $discovery = $this->discovery->document($oidc);

            $claims = $this->jwtValidator->validateToken(
                token: $accessToken,
                jwksUri: $discovery['jwks_uri'],
                expectedIssuer: $discovery['issuer'],
                expectedAudience: $expectedAudience,
                requestOptions: fn (): array => $this->discovery->requestOptions($oidc, $discovery['jwks_uri']),
                requireExpiry: !$oidc->isMain(),
            );

            if (!$claims) {
                $this->logger->debug('Bearer token JWT validation failed', ['provider' => $provider]);

                return null;
            }

            return $claims;
        } catch (\Exception $e) {
            $this->logger->error('Bearer token validation error', [
                'error' => $e->getMessage(),
                'provider' => $provider,
            ]);

            return null;
        }
    }

    /**
     * Resolve the claims a fresh login may trust, picking the mechanism by
     * token type so login and refresh agree on what a valid token is.
     *
     * A JWT access token is validated locally — signature via JWKS plus iss,
     * exp and aud — which is exactly the check the refresh path applies. Doing
     * it here means a misconfigured audience is rejected by the very first
     * login, with the reason in the log, instead of passing login and then
     * killing every session on the first refresh five minutes later (#1520).
     *
     * An opaque access token carries nothing we can inspect, so the IdP has to
     * resolve it: those fall back to the userinfo endpoint — unless the
     * instance restricts access by claims, which an opaque token cannot prove.
     *
     * The instance access policy is applied to the validated JWT claims only,
     * before any userinfo top-up, so userinfo can never grant access.
     *
     * @return array<string, mixed>|null Claims to provision the user from, null when the token is not acceptable
     *
     * @throws OidcAccessDeniedException when the identity is valid but not admitted to this instance
     */
    public function resolveLoginClaims(string $accessToken, string $provider = 'keycloak'): ?array
    {
        $isMain = OidcProvider::MAIN_KEY === $provider;
        if (!self::looksLikeJwt($accessToken)) {
            if (!$isMain) {
                // A partner's session is found again on every refresh by its
                // JWT, checked against the partner's keys. An opaque token
                // would sign in once and lose the session at the first refresh.
                $this->logger->error('OIDC partner sign-in refused: the access token is not a JWT', [
                    'provider' => $provider,
                ]);

                return null;
            }
            $this->accessPolicy->assertOpaqueTokenAllowed('login');

            $this->logger->debug('OIDC login: opaque access token, resolving via userinfo', [
                'provider' => $provider,
            ]);

            return $this->fetchUserInfo($accessToken, $provider);
        }

        $claims = $this->validateJwtClaims($accessToken, $provider);

        if (null === $claims) {
            $this->logger->error('OIDC login rejected: the access token failed local JWT validation', [
                'provider' => $provider,
                'hint' => 'Preceding JWT log entries name the failing check (signature, iss, exp or aud).',
            ]);

            return null;
        }

        if ($isMain) {
            $this->accessPolicy->assertAllowed($claims, 'login');
        }

        // Which profile claims reach the access token depends on the client's
        // protocol mappers, and provisioning needs at least one identifier
        // besides sub. Top those up from userinfo rather than creating a user
        // with a synthetic address. The validated claims stay authoritative.
        if (!isset($claims['email']) && !isset($claims['preferred_username'])) {
            $userInfo = $this->fetchUserInfo($accessToken, $provider) ?? [];
            // A partner's roles and groups come from its access token alone,
            // the one a refresh validates again: userinfo adds the profile,
            // and only when it answers for the token's subject.
            if (!$isMain && [] !== $userInfo && ($userInfo['sub'] ?? null) !== ($claims['sub'] ?? null)) {
                $this->logger->warning('OIDC partner userinfo not used: it does not answer for the subject of the token', ['provider' => $provider]);
            }
            $claims = array_merge($isMain ? $userInfo : ($this->providers->get($provider)?->profileFrom($userInfo, $claims['sub'] ?? null) ?? []), $claims);
        }

        return $claims;
    }

    /**
     * A JWT is three base64url segments; anything else is an opaque token that
     * only the issuer can resolve. Structural check only — the signature and
     * claims are verified by the caller.
     */
    private static function looksLikeJwt(string $token): bool
    {
        $parts = explode('.', $token);

        if (3 !== count($parts)) {
            return false;
        }

        foreach ($parts as $part) {
            if ('' === $part || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ask the IdP who a token belongs to. Required for opaque tokens and used
     * to complete missing profile claims for JWTs.
     *
     * @return array<string, mixed>|null
     */
    private function fetchUserInfo(string $accessToken, string $provider): ?array
    {
        $oidc = $this->provider($provider);
        if (null === $oidc) {
            return null;
        }

        try {
            $discovery = $this->discovery->document($oidc);

            $endpoint = $discovery['userinfo_endpoint'] ?? null;
            if (!is_string($endpoint) || '' === $endpoint) {
                $this->logger->error('OIDC provider advertises no userinfo_endpoint', [
                    'provider' => $provider,
                ]);

                return null;
            }

            $response = $this->httpClient->request('GET', $endpoint, [
                ...$this->discovery->requestOptions($oidc, $endpoint),
                'headers' => ['Authorization' => 'Bearer '.$accessToken],
            ]);

            $claims = $response->toArray();

            return $claims ?: null;
        } catch (\Exception $e) {
            $this->logger->error('OIDC userinfo request failed', [
                'error' => $e->getMessage(),
                'provider' => $provider,
            ]);

            return null;
        }
    }

    /**
     * The account an OIDC session token belongs to, validated against the
     * provider its key names. A partner's token opens only that partner's
     * accounts ({@see OidcSessionAccounts}).
     *
     * @param bool $renewed the token has just come from a refresh, so a partner's manager role is read from it again
     *
     * @throws OidcAccessDeniedException when the token is valid but the instance policy refuses it
     */
    public function getUserFromOidcToken(string $accessToken, string $provider = 'keycloak', bool $renewed = false): ?User
    {
        $userInfo = $this->validateOidcToken($accessToken, $provider);
        $oidc = $this->providers->get($provider);

        if (!$userInfo || null === $oidc) {
            $this->logger->warning('OIDC token validation returned no user info', [
                'provider' => $provider,
            ]);

            return null;
        }

        return $renewed ? $this->accounts->refreshed($oidc, $userInfo) : $this->accounts->find($oidc, $userInfo);
    }

    /**
     * The account of the access token a refresh has just returned. Unlike
     * {@see getUserFromOidcToken()}, a provider whose keys cannot be read
     * says so instead of naming no account: the refresh worked, and the
     * session stands.
     *
     * @throws OidcAccessDeniedException        when the token is valid but the instance policy refuses it
     * @throws OidcProviderUnavailableException when the provider's keys could not be read
     */
    public function getUserFromRefreshedToken(string $accessToken, string $provider): ?User
    {
        $oidc = $this->provider($provider);
        $userInfo = null === $oidc ? null : $this->sessionClaims($oidc, $accessToken);
        if (null === $oidc || null === $userInfo) {
            return null;
        }

        return $this->accounts->refreshed($oidc, $userInfo);
    }

    /**
     * Revoke OIDC tokens at the provider (Keycloak).
     *
     * Sends revocation requests for both access and refresh tokens.
     * This ensures tokens are immediately invalidated at the OIDC provider.
     *
     * @return bool True if revocation succeeded or is not supported, false on error
     */
    public function revokeOidcTokens(string $accessToken, ?string $refreshToken, string $provider = 'keycloak'): bool
    {
        $oidc = $this->provider($provider);
        if (null === $oidc) {
            return false;
        }

        try {
            $discovery = $this->discovery->document($oidc);

            // Check if provider supports token revocation
            if (!isset($discovery['revocation_endpoint'])) {
                $this->logger->debug('OIDC provider does not support token revocation', [
                    'provider' => $provider,
                ]);

                return true; // Not an error, just unsupported
            }

            $revocationEndpoint = $discovery['revocation_endpoint'];
            $revocationSuccess = true;

            // Revoke refresh token (more important - can create new access tokens)
            if ($refreshToken) {
                try {
                    $this->httpClient->request('POST', $revocationEndpoint, [
                        ...$this->discovery->requestOptions($oidc, $revocationEndpoint),
                        'body' => [
                            'token' => $refreshToken,
                            'token_type_hint' => 'refresh_token',
                            'client_id' => $oidc->client->id,
                            'client_secret' => $oidc->client->secret(),
                        ],
                    ]);

                    $this->logger->info('OIDC refresh token revoked', ['provider' => $provider]);
                } catch (\Exception $e) {
                    $this->logger->warning('Failed to revoke OIDC refresh token', [
                        'error' => $e->getMessage(),
                        'provider' => $provider,
                    ]);
                    $revocationSuccess = false;
                }
            }

            // Revoke access token
            try {
                $this->httpClient->request('POST', $revocationEndpoint, [
                    ...$this->discovery->requestOptions($oidc, $revocationEndpoint),
                    'body' => [
                        'token' => $accessToken,
                        'token_type_hint' => 'access_token',
                        'client_id' => $oidc->client->id,
                        'client_secret' => $oidc->client->secret(),
                    ],
                ]);

                $this->logger->info('OIDC access token revoked', ['provider' => $provider]);
            } catch (\Exception $e) {
                $this->logger->warning('Failed to revoke OIDC access token', [
                    'error' => $e->getMessage(),
                    'provider' => $provider,
                ]);
                $revocationSuccess = false;
            }

            return $revocationSuccess;
        } catch (\Exception $e) {
            $this->logger->error('OIDC token revocation failed', [
                'error' => $e->getMessage(),
                'provider' => $provider,
            ]);

            return false;
        }
    }

    /**
     * Get end session (logout) URL for OIDC provider.
     *
     * Returns the URL where the user should be redirected to logout from the OIDC provider.
     * This implements the OIDC RP-Initiated Logout specification.
     *
     * @param string      $postLogoutRedirectUri URL to redirect to after logout
     * @param string      $provider              OIDC provider name
     * @param string|null $idTokenHint           ID token for automatic redirect (skips confirmation page)
     *
     * @return string|null Logout URL or null if not supported
     */
    public function getEndSessionUrl(string $postLogoutRedirectUri, string $provider = 'keycloak', ?string $idTokenHint = null): ?string
    {
        $oidc = $this->provider($provider);
        if (null === $oidc) {
            return null;
        }

        try {
            $discovery = $this->discovery->document($oidc);

            if (!isset($discovery['end_session_endpoint'])) {
                $this->logger->debug('OIDC provider does not support end_session_endpoint', [
                    'provider' => $provider,
                ]);

                return null;
            }

            $params = [
                'post_logout_redirect_uri' => $postLogoutRedirectUri,
                'client_id' => $oidc->client->id,
            ];

            if ($idTokenHint) {
                $params['id_token_hint'] = $idTokenHint;
            }

            return $discovery['end_session_endpoint'].'?'.http_build_query($params);
        } catch (\Exception $e) {
            $this->logger->error('Failed to get end session URL', [
                'error' => $e->getMessage(),
                'provider' => $provider,
            ]);

            return null;
        }
    }

    /**
     * Clear OIDC cookies.
     */
    public function clearOidcCookies(Response $response): Response
    {
        $response->headers->setCookie($this->createCookie(self::OIDC_ACCESS_COOKIE, '', 1));
        $response->headers->setCookie($this->createCookie(self::OIDC_REFRESH_COOKIE, '', 1));
        $response->headers->setCookie($this->createCookie(self::OIDC_ID_TOKEN_COOKIE, '', 1));
        $response->headers->setCookie($this->createCookie(self::OIDC_PROVIDER_COOKIE, '', 1));

        return $response;
    }

    /**
     * Create secure cookie.
     */
    private function createCookie(string $name, string $value, int $expire): Cookie
    {
        return $this->authCookieFactory->create($name, $value, $expire);
    }
}
