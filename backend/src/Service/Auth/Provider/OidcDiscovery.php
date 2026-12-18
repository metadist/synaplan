<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

use App\Service\Auth\OidcProviderUnavailableException;
use App\Service\Egress\EgressCall;
use App\Service\Security\BlockedAddressException;
use App\Service\Security\SsrfGuard;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The discovery document of each OpenID Connect provider (OpenID Connect
 * Discovery 1.0), read once per process and kept per provider key, so the
 * providers' endpoints never mix.
 *
 * A provider with a fixed issuer (every partner) is refused when its
 * document names another one: the strings must be identical, as the
 * specification requires (section 4.3), because token validation and the
 * account key then use the named issuer. The main provider takes the issuer
 * its document names, as it always did. A partner is refused, too, when the
 * main provider's document names the partner's issuer: the registry can
 * only compare the main provider's discovery URL, and that URL may be an
 * alias of another issuer.
 *
 * A partner's document also names the addresses this install calls and
 * sends browsers to. It must name the authorization, token and key
 * addresses. Each address must be an absolute URL with `https` (or `http`
 * when the issuer is `http`, which only `dev` and `test` allow). One on
 * another host than the issuer's must not reach a private, loopback or
 * reserved address. A partner that names anything else is refused, so its
 * document cannot turn the sign-out into a `javascript:` address or the
 * token calls into requests inside the network. {@see requestOptions()}
 * keeps it so for every later request.
 */
final class OidcDiscovery
{
    /** The addresses of a partner's document that are called or opened. */
    private const ENDPOINTS = ['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint', 'revocation_endpoint', 'end_session_endpoint'];

    /** A partner's answers are not followed elsewhere: a redirect would lead past the address checks. */
    private const NO_REDIRECTS = ['max_redirects' => 0];

    /** The addresses without which a partner cannot sign anybody in. */
    private const REQUIRED_ENDPOINTS = ['authorization_endpoint', 'token_endpoint', 'jwks_uri'];

    /** @var array<string, array<string, mixed>> */
    private array $documents = [];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly OidcProviders $providers,
        private readonly SsrfGuard $ssrfGuard = new SsrfGuard(),
    ) {
    }

    /**
     * A document that fails is not kept, so the next call reads it again.
     *
     * @return array<string, mixed>
     *
     * @throws OidcProviderUnavailableException when a partner's address on another host has no DNS answer right now
     * @throws \Throwable                       when the document cannot be read, names another
     *                                          issuer, or names the main provider's issuer or an
     *                                          address it may not name for a partner
     */
    public function document(OidcProvider $provider): array
    {
        if (isset($this->documents[$provider->key])) {
            return $this->documents[$provider->key];
        }

        $endpoint = $provider->client->discoveryEndpoint();
        try {
            $document = $this->httpClient->request('GET', $endpoint, $provider->isMain() ? [] : self::NO_REDIRECTS)->toArray();
        } catch (\Throwable $e) {
            $this->logger->error('Failed to load OIDC discovery config', [
                'url' => $endpoint,
                'provider' => $provider->key,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $expected = $provider->client->issuer;
        $named = $document['issuer'] ?? null;
        if (null !== $expected && $named !== $expected) {
            $this->logger->error('OIDC discovery document names another issuer', [
                'provider' => $provider->key,
                'expected' => $expected,
                'named' => is_string($named) ? $named : null,
            ]);
            throw new \UnexpectedValueException('The discovery document names another issuer.');
        }

        if (!$provider->isMain()) {
            $this->assertSafeEndpoints($provider, $document);
            $this->assertNotTheMainIssuer($provider);
        }

        $this->logger->debug('OIDC discovery config loaded', [
            'issuer' => is_string($named) ? $named : 'unknown',
            'provider' => $provider->key,
        ]);

        return $this->documents[$provider->key] = $document;
    }

    /**
     * HTTP client options for a request to one of the provider's addresses.
     * The main provider's requests stay as they were. A partner's follow no
     * redirects. One to another host than the partner's issuer goes to the
     * public address this check resolves now, so a DNS answer cannot move it
     * into the network after the document was read. It is marked pinned
     * ({@see EgressCall::pinned()}), so the egress client keeps that address
     * behind a proxy too, where the proxy would resolve the host again; the
     * egress allowlist still decides the host. The issuer's own host is the
     * operator's choice and is not pinned.
     *
     * A name without any answer right now is an outage, not a refusal: the
     * partner named a public host, and the next lookup may find it again.
     *
     * @return array<string, mixed>
     *
     * @throws OidcProviderUnavailableException when the other host's name has no answer right now
     * @throws \UnexpectedValueException        when the address now reaches a private, loopback or reserved host
     */
    public function requestOptions(OidcProvider $provider, string $url): array
    {
        if ($provider->isMain()) {
            return [];
        }

        $parts = parse_url($url);
        $issuer = parse_url((string) $provider->client->issuer);
        if (is_array($parts) && is_array($issuer) && self::authority($parts) === self::authority($issuer)) {
            return self::NO_REDIRECTS;
        }

        try {
            if ($this->ssrfGuard->isBlockedUrl($url)) {
                throw new BlockedAddressException();
            }

            return EgressCall::pinned([...self::NO_REDIRECTS, ...$this->ssrfGuard->pinnedResolveOption($url)]);
        } catch (BlockedAddressException) {
            if ($this->hasNoAnswer($url)) {
                $this->logger->warning('OIDC partner request postponed: its address has no DNS answer', [
                    'provider' => $provider->key,
                ]);
                throw new OidcProviderUnavailableException('The partner\'s address has no DNS answer right now.');
            }

            $this->logger->error('OIDC partner request refused: its address no longer reaches a public host', [
                'provider' => $provider->key,
            ]);
            throw new \UnexpectedValueException('The partner\'s address no longer reaches a public host.');
        }
    }

    /** Refused only because the host's name has no DNS answer right now ({@see SsrfGuard::hasNoAnswer()}). */
    private function hasNoAnswer(string $url): bool
    {
        $host = (string) parse_url($url, \PHP_URL_HOST);

        return '' !== $host && $this->ssrfGuard->hasNoAnswer($host);
    }

    /**
     * A well-formed address on another host whose name has no DNS answer
     * right now is an outage, as in {@see requestOptions()}: the partner
     * named a public host, and the next read may find it again.
     *
     * @param array<mixed> $document
     *
     * @throws \UnexpectedValueException        when an address is missing or not one the partner may name
     * @throws OidcProviderUnavailableException when an address on another host has no DNS answer right now
     */
    private function assertSafeEndpoints(OidcProvider $partner, array $document): void
    {
        $issuer = parse_url((string) $partner->client->issuer);
        $issuerAuthority = is_array($issuer) ? self::authority($issuer) : null;
        $httpAllowed = is_array($issuer) && 'http' === strtolower((string) ($issuer['scheme'] ?? ''));

        foreach (self::ENDPOINTS as $field) {
            if (!array_key_exists($field, $document) && !in_array($field, self::REQUIRED_ENDPOINTS, true)) {
                continue;
            }
            $url = $document[$field] ?? null;
            $parts = is_string($url) ? parse_url($url) : false;
            if (!is_string($url) || !is_array($parts) || !self::wellFormed($parts, $httpAllowed)) {
                throw $this->refusedAddress($partner, $field);
            }
            if (self::authority($parts) === $issuerAuthority || !$this->ssrfGuard->isBlockedUrl($url)) {
                continue;
            }
            if ($this->hasNoAnswer($url)) {
                $this->logger->warning('OIDC partner discovery postponed: an address has no DNS answer', [
                    'provider' => $partner->key,
                    'field' => $field,
                ]);
                throw new OidcProviderUnavailableException(sprintf('An address of the discovery document has no DNS answer right now (%s).', $field));
            }

            throw $this->refusedAddress($partner, $field);
        }
    }

    private function refusedAddress(OidcProvider $partner, string $field): \UnexpectedValueException
    {
        $this->logger->error('OIDC partner refused: its discovery document names an address it may not use', [
            'provider' => $partner->key,
            'field' => $field,
        ]);

        return new \UnexpectedValueException(sprintf('The discovery document names an address that is not allowed (%s).', $field));
    }

    /**
     * A host, no credentials, and `https` (or `http` for an `http` issuer).
     *
     * @param array<string, int|string> $parts
     */
    private static function wellFormed(array $parts, bool $httpAllowed): bool
    {
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ('' === (string) ($parts['host'] ?? '') || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return 'https' === $scheme || ('http' === $scheme && $httpAllowed);
    }

    /**
     * Scheme, host and port, as a browser compares origins.
     *
     * @param array<string, int|string> $parts
     */
    private static function authority(array $parts): string
    {
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $port = $parts['port'] ?? ('http' === $scheme ? 80 : 443);

        return $scheme.'://'.strtolower((string) ($parts['host'] ?? '')).':'.$port;
    }

    /**
     * Reads the main provider's document first (once per process, like any
     * other), so a partner never works while the main issuer cannot be
     * checked.
     *
     * @throws \Throwable when the main document cannot be read, or names the partner's issuer
     */
    private function assertNotTheMainIssuer(OidcProvider $partner): void
    {
        $main = $this->providers->main();
        if (null === $main) {
            return;
        }

        $mainIssuer = $this->document($main)['issuer'] ?? null;
        if (is_string($mainIssuer) && OidcProviders::issuerOf($mainIssuer) === OidcProviders::issuerOf((string) $partner->client->issuer)) {
            $this->logger->error('OIDC partner refused: the main provider already has its issuer', [
                'provider' => $partner->key,
                'issuer' => $mainIssuer,
            ]);
            throw new \UnexpectedValueException('The partner shares the main provider\'s issuer.');
        }
    }
}
