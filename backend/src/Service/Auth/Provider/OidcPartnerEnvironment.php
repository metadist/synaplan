<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

use Psr\Log\LoggerInterface;

/**
 * Sign-in partners from `OIDC_PARTNER_ISSUERS`, a JSON list of objects.
 *
 * Each object names one partner: `slug`, `name`, `issuer` and `clientId`
 * are required; `secretEnv`, `scopes`, `audience`, `enabled`, `listed`,
 * `provisioning`, `groupsClaim`, `managerRole`, `managerClaim`, `payer`,
 * `level`, `accountUrl`, `levelClaim` and `accountUrlClaim` are
 * optional. The client secret is read
 * from `OIDC_PARTNER_<SLUG>_CLIENT_SECRET` (the slug in capitals, `-` as
 * `_`) and from no other variable.
 *
 * An entry that breaks a rule is skipped with one log line that names the
 * entry and the reason, never a secret. The main provider and the other
 * entries keep working. The registry reads this source once per process,
 * so each refusal is logged once.
 */
final readonly class OidcPartnerEnvironment implements OidcPartnerSource
{
    public const VARIABLE = 'OIDC_PARTNER_ISSUERS';

    public const SLUG_PATTERN = '[a-z0-9](?:[a-z0-9-]{0,30}[a-z0-9])?';

    public const RESERVED_SLUGS = ['keycloak', 'google', 'github', 'apple', 'native', 'partner'];

    public const DEFAULT_SCOPES = 'openid email profile offline_access';

    private const FIELDS = ['slug', 'name', 'issuer', 'clientId', 'secretEnv', 'scopes', 'audience', 'enabled', 'listed', 'provisioning', 'groupsClaim', 'managerRole', 'managerClaim', 'payer', 'level', 'accountUrl', 'levelClaim', 'accountUrlClaim'];

    private const NAME_MAX = 80;

    private const MANAGER_ROLE_MAX = 64;

    /** @var \Closure(string): string */
    private \Closure $variable;

    /**
     * @param (\Closure(string): string)|null $variable reads an environment variable; tests pass their own
     */
    public function __construct(
        private string $issuers,
        private string $appEnv,
        private LoggerInterface $logger,
        ?\Closure $variable = null,
    ) {
        $this->variable = $variable ?? static function (string $name): string {
            $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

            return is_string($value) ? $value : '';
        };
    }

    /** The variable that holds a partner's client secret. */
    public static function secretVariable(string $slug): string
    {
        return 'OIDC_PARTNER_'.strtoupper(str_replace('-', '_', $slug)).'_CLIENT_SECRET';
    }

    public function partners(): array
    {
        if ('' === trim($this->issuers)) {
            return [];
        }

        try {
            $entries = json_decode($this->issuers, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error('OIDC_PARTNER_ISSUERS is not valid JSON; no partner is read', ['error' => $e->getMessage()]);

            return [];
        }
        if (!is_array($entries) || !array_is_list($entries)) {
            $this->logger->error('OIDC_PARTNER_ISSUERS must be a JSON list of objects; no partner is read');

            return [];
        }

        $partners = [];
        foreach ($entries as $index => $entry) {
            $isObject = is_array($entry) && [] !== $entry && !array_is_list($entry);
            $slug = $isObject && is_string($entry['slug'] ?? null) ? $entry['slug'] : null;
            $reason = $isObject ? $this->refusal($entry, $partners) : 'the entry is not an object';
            if (null !== $reason) {
                $this->logger->error('OIDC partner entry refused', ['index' => $index, 'slug' => $slug, 'reason' => $reason]);
                continue;
            }

            /* @var array<string, mixed> $entry */
            $partners[(string) $slug] = $this->partner($entry);
        }

        return array_values($partners);
    }

    /**
     * Why an entry is refused, or null when it is usable.
     *
     * @param array<mixed>                $entry
     * @param array<string, OidcProvider> $accepted the earlier entries
     */
    private function refusal(array $entry, array $accepted): ?string
    {
        $unknown = array_diff(array_map('strval', array_keys($entry)), self::FIELDS);
        if ([] !== $unknown) {
            return 'unknown field: '.implode(', ', $unknown);
        }

        $slug = $entry['slug'] ?? null;
        if (!is_string($slug) || 1 !== preg_match('/^'.self::SLUG_PATTERN.'$/', $slug)) {
            return 'slug must be 1 to 32 lowercase letters, digits or hyphens, starting and ending with a letter or digit';
        }
        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            return 'slug is reserved';
        }
        if (isset($accepted[$slug])) {
            return 'slug appears more than once';
        }

        $name = $entry['name'] ?? null;
        if (!is_string($name) || '' === trim($name) || mb_strlen($name) > self::NAME_MAX) {
            return 'name is required, at most '.self::NAME_MAX.' characters';
        }
        if (!is_string($entry['issuer'] ?? null) || !$this->isIssuer($entry['issuer'])) {
            return $this->allowsHttp()
                ? 'issuer must be an http or https URL without query or fragment'
                : 'issuer must be an https URL without query or fragment';
        }
        // Tokens carry the issuer itself, never its discovery address, so
        // such an entry could only fail at its first sign-in.
        if (str_ends_with(rtrim($entry['issuer'], '/'), OidcClient::DISCOVERY_PATH)) {
            return 'issuer must be the issuer itself, without '.OidcClient::DISCOVERY_PATH;
        }
        if (!is_string($entry['clientId'] ?? null) || '' === trim($entry['clientId'])) {
            return 'clientId is required';
        }

        return $this->optionalRefusal($entry, $slug);
    }

    /**
     * @param array<mixed> $entry
     */
    private function optionalRefusal(array $entry, string $slug): ?string
    {
        $secretVariable = self::secretVariable($slug);
        if (array_key_exists('secretEnv', $entry) && $secretVariable !== $entry['secretEnv']) {
            return 'secretEnv must be '.$secretVariable.' or left out';
        }
        if ('' === ($this->variable)($secretVariable)) {
            return $secretVariable.' is empty';
        }
        foreach (['scopes', 'audience'] as $field) {
            if (array_key_exists($field, $entry) && (!is_string($entry[$field]) || '' === trim($entry[$field]))) {
                return $field.' must be a non-empty string or left out';
            }
        }
        if (is_string($entry['scopes'] ?? null) && 1 !== preg_match('/^[\x21\x23-\x5B\x5D-\x7E]+( [\x21\x23-\x5B\x5D-\x7E]+)*$/', trim($entry['scopes']))) {
            return 'scopes must be scope names separated by single spaces';
        }
        foreach (['enabled', 'listed', 'provisioning'] as $field) {
            if (array_key_exists($field, $entry) && !is_bool($entry[$field])) {
                return $field.' must be true or false';
            }
        }
        $groupsClaim = $entry['groupsClaim'] ?? '';
        if (!is_string($groupsClaim) || 1 !== preg_match('/^[A-Za-z0-9_.:{}\\\\\/, -]{0,255}$/', $groupsClaim)) {
            return 'groupsClaim must be a claim path such as "groups" or "realm_access.roles"';
        }
        $managerRole = $entry['managerRole'] ?? '';
        if (!is_string($managerRole) || 1 !== preg_match('/^[A-Za-z0-9_.:\/@-]{0,'.self::MANAGER_ROLE_MAX.'}$/', $managerRole)) {
            return 'managerRole must be a role name of at most '.self::MANAGER_ROLE_MAX.' letters, digits and . _ : / @ -, or left out';
        }
        $managerClaim = $entry['managerClaim'] ?? '';
        if (!is_string($managerClaim) || 1 !== preg_match('/^[A-Za-z0-9_.:{}\\\\\/, -]{0,255}$/', $managerClaim)) {
            return 'managerClaim must be a claim path such as "realm_access.roles", or left out';
        }
        if ('' !== trim($managerClaim) && '' === $managerRole) {
            return 'managerClaim needs a managerRole';
        }

        return $this->planRefusal($entry);
    }

    /**
     * The fields of {@see OidcPartnerPlan}: who pays for the partner's people.
     *
     * @param array<mixed> $entry
     */
    private function planRefusal(array $entry): ?string
    {
        $payer = $entry['payer'] ?? OidcPartnerPlan::PAYER_ACCOUNT;
        if (OidcPartnerPlan::PAYER_ACCOUNT !== $payer && OidcPartnerPlan::PAYER_PARTNER !== $payer) {
            return 'payer must be "account" or "partner", or left out';
        }
        $partnerPays = OidcPartnerPlan::PAYER_PARTNER === $payer;
        foreach (['level', 'accountUrl', 'levelClaim', 'accountUrlClaim'] as $field) {
            if (!array_key_exists($field, $entry)) {
                continue;
            }
            if (!$partnerPays) {
                return $field.' needs payer "partner"';
            }
            if (!is_string($entry[$field]) || '' === trim($entry[$field])) {
                return $field.' must be a non-empty string or left out';
            }
        }
        if (!$partnerPays) {
            return null;
        }
        if (!in_array($entry['level'] ?? null, OidcPartnerPlan::LEVELS, true)) {
            return 'payer "partner" needs a level: '.implode(', ', OidcPartnerPlan::LEVELS);
        }
        if (isset($entry['accountUrl']) && !OidcPartnerPlan::isAccountUrl(trim($entry['accountUrl']), $this->allowsHttp())) {
            return $this->allowsHttp()
                ? 'accountUrl must be an http or https URL of at most '.OidcPartnerPlan::URL_MAX.' characters'
                : 'accountUrl must be an https URL of at most '.OidcPartnerPlan::URL_MAX.' characters';
        }
        foreach (['levelClaim', 'accountUrlClaim'] as $field) {
            if (isset($entry[$field]) && 1 !== preg_match('/^[A-Za-z0-9_.:\/-]{1,128}$/', trim($entry[$field]))) {
                return $field.' must be the name of a claim of the access token';
            }
        }

        return null;
    }

    private function allowsHttp(): bool
    {
        return in_array($this->appEnv, ['dev', 'test'], true);
    }

    /**
     * @param array<string, mixed> $entry an entry {@see refusal()} accepted
     */
    private function partner(array $entry): OidcProvider
    {
        $slug = (string) $entry['slug'];

        return OidcProvider::partner(
            slug: $slug,
            name: trim((string) $entry['name']),
            issuer: (string) $entry['issuer'],
            clientId: trim((string) $entry['clientId']),
            clientSecret: ($this->variable)(self::secretVariable($slug)),
            audience: trim((string) ($entry['audience'] ?? '')),
            scopes: self::withOpenid((string) ($entry['scopes'] ?? self::DEFAULT_SCOPES)),
            enabled: (bool) ($entry['enabled'] ?? true),
            listed: (bool) ($entry['listed'] ?? false),
            provisioning: (bool) ($entry['provisioning'] ?? true),
            groupsClaim: trim((string) ($entry['groupsClaim'] ?? '')),
            source: OidcProvider::SOURCE_ENV,
            managerRole: (string) ($entry['managerRole'] ?? ''),
            managerClaim: trim((string) ($entry['managerClaim'] ?? '')),
            plan: new OidcPartnerPlan(
                partnerPays: OidcPartnerPlan::PAYER_PARTNER === ($entry['payer'] ?? null),
                level: (string) ($entry['level'] ?? ''),
                accountUrl: trim((string) ($entry['accountUrl'] ?? '')),
                levelClaim: trim((string) ($entry['levelClaim'] ?? '')),
                accountUrlClaim: trim((string) ($entry['accountUrlClaim'] ?? '')),
                allowHttp: $this->allowsHttp(),
            ),
        );
    }

    private function isIssuer(string $issuer): bool
    {
        $parts = parse_url($issuer);
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);

        return 'https' === $scheme || ('http' === $scheme && $this->allowsHttp());
    }

    private static function withOpenid(string $scopes): string
    {
        $names = preg_split('/\s+/', trim($scopes)) ?: [];

        return in_array('openid', $names, true) ? implode(' ', $names) : implode(' ', ['openid', ...$names]);
    }
}
