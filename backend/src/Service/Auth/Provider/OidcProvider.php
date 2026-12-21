<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

use App\Service\Auth\OidcClaimResolver;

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

    /** Who a person is. The userinfo endpoint may add these to a partner's access token. */
    private const array PROFILE_CLAIMS = [
        'email' => true, 'email_verified' => true, 'preferred_username' => true,
        'name' => true, 'given_name' => true, 'family_name' => true, 'locale' => true,
    ];

    /** `keycloak` for the main provider, `partner/<slug>` for a partner. */
    public string $key;

    private function __construct(
        public ?string $slug,
        public string $name,
        public OidcClient $client,
        public bool $enabled,
        public bool $listed,
        public bool $provisioning,
        public string $groupsClaim,
        public string $source,
        public OidcManagerRole $manager = new OidcManagerRole(),
        public OidcPartnerPlan $plan = new OidcPartnerPlan(),
    ) {
        $this->key = null === $slug ? self::MAIN_KEY : self::PARTNER_PREFIX.$slug;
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
     *
     * `managerRole` names a role at the partner whose holders may see the
     * partner's own customers, and `managerClaim` says where the token
     * carries its roles ({@see OidcManagerRole}). `plan` says whether the
     * partner pays for its people ({@see OidcPartnerPlan}).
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
        string $managerRole = '',
        string $managerClaim = '',
        OidcPartnerPlan $plan = new OidcPartnerPlan(),
    ): self {
        return new self(
            slug: $slug,
            name: $name,
            client: new OidcClient($issuer, $issuer, $clientId, $clientSecret, '' !== $audience ? $audience : $clientId, $scopes),
            enabled: $enabled,
            listed: $listed,
            provisioning: $provisioning,
            groupsClaim: $groupsClaim,
            source: $source,
            manager: new OidcManagerRole($managerRole, $managerClaim),
            plan: $plan,
        );
    }

    public function isMain(): bool
    {
        return self::MAIN_KEY === $this->key;
    }

    /**
     * What the userinfo endpoint may add to this partner's access token:
     * who the person is, never what the person may do. Roles and groups
     * are read from the access token alone, the token a refresh validates
     * again. A profile claim that `managerClaim` or `groupsClaim` reads is
     * therefore left to the token too: from userinfo it would give at the
     * sign-in what the first refresh takes back.
     *
     * An answer about another subject than the token's adds nothing, and
     * neither does one that names no subject (OpenID Connect Core 1.0,
     * section 5.3.2): the profile is the one of the person who signed in.
     *
     * @param array<string, mixed> $userInfo
     * @param mixed                $subject  the `sub` of the validated access token
     *
     * @return array<string, mixed>
     */
    public function profileFrom(array $userInfo, mixed $subject): array
    {
        if (!is_string($subject) || '' === $subject || ($userInfo['sub'] ?? null) !== $subject) {
            return [];
        }
        $profile = array_intersect_key($userInfo, self::PROFILE_CLAIMS);
        $resolver = new OidcClaimResolver();
        $specs = $this->groupsClaim.','.($this->manager->isNamed() ? $this->manager->claimSpec() : '');
        foreach ($resolver->paths($specs, $resolver->literal($this->client->id)) as $segments) {
            unset($profile[$segments[0]]);
        }
        // The level a partner pays for, and the person's page at the partner,
        // are the token's to say too: userinfo may not raise a level.
        unset($profile[$this->plan->levelClaim], $profile[$this->plan->accountUrlClaim]);

        return $profile;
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
