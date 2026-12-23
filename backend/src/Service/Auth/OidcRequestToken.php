<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Service\Auth\Provider\OidcProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The identity provider access token of the person whose browser request is
 * running, for services that call something on that person's behalf with
 * their own sign-in (the paired cloud's MCP server).
 *
 * The token is the one the browser sent in the `oidc_access_token` cookie.
 * When that one is missing or no longer valid and the browser also sent its
 * refresh cookie, the token is renewed once per request at the identity
 * provider. Nothing is stored: outside a browser request of an OIDC session
 * (queue worker, scheduled run, API key, another sign-in method) there is no
 * token and the answer is null.
 *
 * A token is only handed out for the person it was issued to: it is checked
 * (signature, issuer, expiry, audience) and resolved to its account first.
 * The token is never logged. Only the main provider's token (`keycloak`) is
 * handed out: a sign-in partner's token never reaches the paired cloud.
 */
final readonly class OidcRequestToken
{
    /** Request attribute: array{userId: int, token: string, exp: int}, the token already checked in this request. */
    private const CHECKED = '_oidc_request_token';

    /** Request attribute: true once this request asked the identity provider for a renewal. */
    private const RENEWAL_TRIED = '_oidc_request_token_renewal_tried';

    /**
     * Request attribute: the renewed token set, for {@see \App\EventSubscriber\OidcRenewedTokenCookies}.
     * array{access_token: string, refresh_token: string, expires_in: int, id_token: ?string, provider: string}.
     */
    public const RENEWED = '_oidc_request_token_renewed';

    /** A token this close to its expiry is not handed out any more. */
    private const EXPIRY_MARGIN_SECONDS = 10;

    public function __construct(
        private RequestStack $requests,
        private OidcTokenService $oidc,
    ) {
    }

    /**
     * @param bool $renew true asks the identity provider for a new token even
     *                    when the current one still looks valid (the called
     *                    service refused it)
     */
    public function accessTokenFor(int $userId, bool $renew = false): ?string
    {
        $request = $this->requests->getMainRequest();
        if (null === $request || $userId < 1 || OidcProvider::MAIN_KEY !== $this->provider($request)) {
            return null;
        }

        if (!$renew) {
            $checked = $this->checked($request, $userId);
            if (null !== $checked) {
                return $checked;
            }
            $cookie = $request->cookies->get(OidcTokenService::OIDC_ACCESS_COOKIE);
            if (is_string($cookie) && '' !== $cookie && $this->accept($request, $cookie, $userId)) {
                return $cookie;
            }
        }

        return $this->renewed($request, $userId);
    }

    private function checked(Request $request, int $userId): ?string
    {
        $checked = $request->attributes->get(self::CHECKED);
        if (!is_array($checked) || ($checked['userId'] ?? null) !== $userId) {
            return null;
        }
        $token = $checked['token'] ?? null;
        $exp = $checked['exp'] ?? 0;

        return is_string($token) && is_int($exp) && $exp > time() + self::EXPIRY_MARGIN_SECONDS ? $token : null;
    }

    /**
     * One renewal per request: a second refusal means signing in again, not
     * another round trip.
     */
    private function renewed(Request $request, int $userId): ?string
    {
        $refreshToken = $request->cookies->get(OidcTokenService::OIDC_REFRESH_COOKIE);
        if (!is_string($refreshToken) || '' === $refreshToken || true === $request->attributes->get(self::RENEWAL_TRIED)) {
            return null;
        }
        $request->attributes->set(self::RENEWAL_TRIED, true);

        $provider = $this->provider($request);
        $tokens = $this->oidc->refreshOidcTokens($refreshToken, $provider);
        $accessToken = $tokens['access_token'] ?? null;
        if (!is_string($accessToken) || '' === $accessToken || !$this->accept($request, $accessToken, $userId, true)) {
            return null;
        }

        $request->attributes->set(self::RENEWED, [
            'access_token' => $accessToken,
            'refresh_token' => is_string($tokens['refresh_token'] ?? null) ? $tokens['refresh_token'] : $refreshToken,
            'expires_in' => (int) ($tokens['expires_in'] ?? 300),
            'id_token' => is_string($tokens['id_token'] ?? null) ? $tokens['id_token'] : null,
            'provider' => $provider,
        ]);

        return $accessToken;
    }

    /**
     * True when the token is valid and belongs to this account. The answer is
     * kept for the rest of the request, until the token expires.
     */
    private function accept(Request $request, string $token, int $userId, bool $renewed = false): bool
    {
        $exp = self::expiry($token);
        if ($exp <= time() + self::EXPIRY_MARGIN_SECONDS) {
            return false;
        }

        try {
            $owner = $this->oidc->getUserFromOidcToken($token, $this->provider($request), $renewed);
        } catch (OidcAccessDeniedException) {
            return false;
        }
        if (null === $owner || $owner->getId() !== $userId) {
            return false;
        }

        $request->attributes->set(self::CHECKED, ['userId' => $userId, 'token' => $token, 'exp' => $exp]);

        return true;
    }

    private function provider(Request $request): string
    {
        $provider = $request->cookies->get(OidcTokenService::OIDC_PROVIDER_COOKIE);

        return is_string($provider) && '' !== $provider ? $provider : 'keycloak';
    }

    /**
     * The `exp` claim, read without verifying anything: it only decides
     * whether the verification is worth doing. 0 when the token is not a JWT.
     */
    private static function expiry(string $token): int
    {
        $parts = explode('.', $token);
        if (3 !== count($parts)) {
            return 0;
        }
        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if (false === $payload) {
            return 0;
        }
        $claims = json_decode($payload, true);

        return is_array($claims) && is_numeric($claims['exp'] ?? null) ? (int) $claims['exp'] : 0;
    }
}
