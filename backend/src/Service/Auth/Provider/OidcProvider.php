<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

/**
 * One OpenID Connect provider this install signs people in with.
 *
 * The main provider is the install's own, configured by the `OIDC_*`
 * variables. Its key stays `keycloak`: the routes, the `oidc_provider`
 * cookie, the providers list and every released app use that value.
 *
 * A partner is one more issuer with its own client. Its key is
 * `partner/<slug>`, and the slug never changes: it is part of the routes,
 * the cookie and the name of the variable that holds its secret.
 */
final readonly class OidcProvider
{
    public const MAIN_KEY = 'keycloak';
    public const PARTNER_PREFIX = 'partner/';

    /** The main provider's settings come from the `OIDC_*` variables. */
    public const SOURCE_MAIN = 'main';
    /** A partner from `OIDC_PARTNER_ISSUERS`. */
    public const SOURCE_ENV = 'env';

    private function __construct(
        public string $key,
        public ?string $slug,
        public string $name,
        public OidcClient $client,
        public bool $enabled,
        public bool $listed,
        public bool $provisioning,
        public string $groupsClaim,
        public string $source,
    ) {
    }

    /**
     * The install's own provider, from exactly the values the `OIDC_*`
     * variables gave it before partners existed.
     *
     * The audience is `OIDC_BEARER_AUDIENCE`, else `OIDC_CLIENT_ID`, else
     * none. The issuer is the one its discovery document names.
     */
    public static function main(
        string $discoveryUrl,
        string $clientId,
        #[\SensitiveParameter]
        string $clientSecret,
        string $bearerAudience,
        string $scopes,
        string $name,
    ): self {
        $audience = '' !== $bearerAudience ? $bearerAudience : ('' !== $clientId ? $clientId : null);

        return new self(
            key: self::MAIN_KEY,
            slug: null,
            name: $name,
            client: new OidcClient($discoveryUrl, null, $clientId, $clientSecret, $audience, $scopes),
            enabled: true,
            listed: true,
            provisioning: true,
            groupsClaim: '',
            source: self::SOURCE_MAIN,
        );
    }

    /**
     * A sign-in partner. Its issuer is fixed: the discovery document has to
     * name the same one, and every token has to carry it. Without an
     * audience of its own, a token has to name the client.
     */
    public static function partner(
        string $slug,
        string $name,
        string $issuer,
        string $clientId,
        #[\SensitiveParameter]
        string $clientSecret,
        string $audience = '',
        string $scopes = 'openid email profile offline_access',
        bool $enabled = true,
        bool $listed = false,
        bool $provisioning = true,
        string $groupsClaim = '',
        string $source = self::SOURCE_ENV,
    ): self {
        return new self(
            key: self::PARTNER_PREFIX.$slug,
            slug: $slug,
            name: $name,
            client: new OidcClient($issuer, $issuer, $clientId, $clientSecret, '' !== $audience ? $audience : $clientId, $scopes),
            enabled: $enabled,
            listed: $listed,
            provisioning: $provisioning,
            groupsClaim: $groupsClaim,
            source: $source,
        );
    }

    public function isMain(): bool
    {
        return self::MAIN_KEY === $this->key;
    }

    /**
     * Options for every request to this provider. A partner's redirects are
     * not followed: its discovery document names the addresses this install
     * calls, and a redirect would lead past that check. The main provider's
     * requests stay as they were.
     *
     * @return array<string, int>
     */
    public function requestOptions(): array
    {
        return $this->isMain() ? [] : ['max_redirects' => 0];
    }

    /**
     * The path of the callback the provider sends the browser back to; the
     * redirect URI registered at the provider is `APP_URL` plus this path.
     */
    public function callbackPath(): string
    {
        return $this->isMain() ? '/api/v1/auth/keycloak/callback' : '/api/v1/auth/partner/'.$this->slug.'/callback';
    }
}
