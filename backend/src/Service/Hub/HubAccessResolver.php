<?php

declare(strict_types=1);

namespace App\Service\Hub;

use App\Entity\ApiKey;
use App\Security\ApiKeyScope;
use App\Security\CookieTokenAuthenticator;
use App\Security\OAuthBearerAuthenticator;
use App\Security\OidcBearerAuthenticator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads what a request may do through the hub from how it signed in.
 *
 * An API key and a Synaplan access token reach the hub only with an explicit
 * `hub:read` or `hub:write` scope (or `*`): legacy full-access keys do not
 * inherit it. A token the identity provider issued for Synaplan and
 * Synaplan's own session are the person themselves. Any other way in, such
 * as a query token meant for an event stream, reaches nothing.
 */
final readonly class HubAccessResolver
{
    public function resolve(Request $request, string $via): HubAccess
    {
        $apiKey = $request->attributes->get('api_key');
        if ($apiKey instanceof ApiKey) {
            return self::fromScopes($apiKey->getScopes(), $via, 'api_key:'.(int) $apiKey->getId());
        }

        // A cloud's token for a person carries the scopes the person allowed.
        $oauthScopes = $request->attributes->get(OAuthBearerAuthenticator::SCOPES_ATTRIBUTE);
        if (is_array($oauthScopes)) {
            $client = $request->attributes->get(OAuthBearerAuthenticator::CLIENT_ATTRIBUTE);

            return self::fromScopes($oauthScopes, $via, 'oauth:'.(is_string($client) && '' !== $client ? $client : 'unknown'));
        }

        $claims = $request->attributes->get(OidcBearerAuthenticator::CLAIMS_ATTRIBUTE);
        if (is_array($claims)) {
            $party = $claims['azp'] ?? null;

            return new HubAccess(true, true, $via, 'oidc:'.(is_string($party) && '' !== $party ? $party : 'unknown'));
        }

        return $this->isBrowserSession($request)
            ? new HubAccess(true, true, $via, 'session')
            : new HubAccess(false, false, $via, 'unknown');
    }

    /**
     * Signed in to Synaplan itself: the session cookie of the web app, or the
     * same session token the native app sends as a Bearer header. Choosing
     * what the hub shares needs it.
     */
    public function isBrowserSession(Request $request): bool
    {
        return is_string($request->attributes->get(CookieTokenAuthenticator::SESSION_ATTRIBUTE))
            && !$request->attributes->get('api_key') instanceof ApiKey;
    }

    /**
     * @param array<int|string, mixed> $scopes
     */
    private static function fromScopes(array $scopes, string $via, string $client): HubAccess
    {
        $grant = ApiKeyScope::hubGrant($scopes);

        return new HubAccess(null !== $grant, 'write' === $grant, $via, $client, null !== $grant && ApiKeyScope::isHubOnly($scopes));
    }
}
