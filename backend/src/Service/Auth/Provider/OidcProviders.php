<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Which OpenID Connect providers this install signs people in with.
 *
 * The main provider comes from the `OIDC_*` variables, exactly as before
 * partners existed: it is there whenever `OIDC_DISCOVERY_URL` is set, with
 * or without a client id, so an install that only accepts its paired
 * cloud's `Bearer` tokens keeps working.
 *
 * Partners come from the tagged {@see OidcPartnerSource} services, in
 * priority order. Per slug the first source wins, even when its entry is
 * refused or turned off. A partner whose issuer is
 * already taken, by the main provider or by an earlier partner, is skipped
 * with a log line: the account key is the issuer plus the subject, so two
 * providers may never share one, not even in another case. A source that fails is skipped too, and
 * the main provider and the other partners keep working.
 */
final class OidcProviders
{
    private const MAIN_NAME = 'Enterprise SSO';

    private readonly ?OidcProvider $main;

    /** @var array<string, OidcProvider>|null by key, read once per process */
    private ?array $partners = null;

    /**
     * @param iterable<OidcPartnerSource> $partnerSources highest priority first
     */
    public function __construct(
        string $mainDiscoveryUrl,
        string $mainClientId,
        #[\SensitiveParameter]
        string $mainClientSecret,
        string $mainBearerAudience,
        string $mainScopes,
        private readonly iterable $partnerSources = [],
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->main = '' === trim($mainDiscoveryUrl)
            ? null
            : OidcProvider::main($mainDiscoveryUrl, $mainClientId, $mainClientSecret, $mainBearerAudience, $mainScopes, self::MAIN_NAME);
    }

    /** The install's own provider, or null when `OIDC_DISCOVERY_URL` is empty. */
    public function main(): ?OidcProvider
    {
        return $this->main;
    }

    /**
     * The provider a key names, or null when it is unknown, has no settings,
     * or is a partner that is turned off.
     */
    public function get(string $key): ?OidcProvider
    {
        if (OidcProvider::MAIN_KEY === $key) {
            return $this->main;
        }

        $partner = $this->all()[$key] ?? null;

        return null !== $partner && $partner->enabled ? $partner : null;
    }

    /**
     * Every partner, turned on or off.
     *
     * @return list<OidcProvider>
     */
    public function partners(): array
    {
        return array_values($this->all());
    }

    /**
     * @return list<OidcProvider>
     */
    public function enabledPartners(): array
    {
        return array_values(array_filter($this->all(), static fn (OidcProvider $partner): bool => $partner->enabled));
    }

    /**
     * @return array<string, OidcProvider>
     */
    private function all(): array
    {
        if (null !== $this->partners) {
            return $this->partners;
        }

        $partners = [];
        $claimed = [];
        $issuers = null === $this->main ? [] : [self::issuerOf($this->main->client->discoveryUrl) => OidcProvider::MAIN_KEY];
        foreach ($this->partnerSources as $source) {
            try {
                $named = $source->partners();
            } catch (\Throwable $e) {
                $this->logger->error('OIDC partner source failed; its partners are skipped', [
                    'source' => $source::class,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            foreach ($named as $partner) {
                // The first source that names a key owns it, also when its
                // entry is refused below: a later source never takes it over.
                if (isset($claimed[$partner->key])) {
                    continue;
                }
                $claimed[$partner->key] = true;
                $issuer = self::issuerOf((string) $partner->client->issuer);
                if (isset($issuers[$issuer])) {
                    $this->logger->error('OIDC partner skipped: its issuer belongs to another provider', [
                        'provider' => $partner->key,
                        'taken_by' => $issuers[$issuer],
                    ]);
                    continue;
                }
                $issuers[$issuer] = $partner->key;
                $partners[$partner->key] = $partner;
            }
        }

        return $this->partners = $partners;
    }

    /**
     * An issuer in the form two providers are compared by: without the
     * discovery path, without a trailing slash, in lower case and without
     * accents. The database keys that hold an issuer (identities, directory
     * groups) compare with `utf8mb4_unicode_ci`, so two issuers that differ
     * only in case or accents would share their accounts and groups there.
     */
    public static function issuerOf(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $url = preg_replace('#/\.well-known/openid-configuration$#', '', $url) ?? $url;

        return self::folded(rtrim($url, '/'));
    }

    /**
     * What `utf8mb4_unicode_ci` treats as equal: case, accents, compatibility
     * forms (`ﬁ`, full-width letters) and `ß` against `ss`. Letters of their
     * own, such as `ø` or `ł`, stay apart there and here.
     */
    private static function folded(string $text): string
    {
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_KD);
        $bare = preg_replace('/\p{Mn}+/u', '', false === $decomposed ? $text : $decomposed) ?? $text;

        return strtr(mb_strtolower($bare), ['ß' => 'ss']);
    }
}
