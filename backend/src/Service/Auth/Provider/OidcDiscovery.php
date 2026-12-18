<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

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
 */
final class OidcDiscovery
{
    /** @var array<string, array<string, mixed>> */
    private array $documents = [];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly OidcProviders $providers,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \Throwable when the document cannot be read, names another
     *                    issuer, or names the main provider's issuer for a
     *                    partner
     */
    public function document(OidcProvider $provider): array
    {
        if (isset($this->documents[$provider->key])) {
            return $this->documents[$provider->key];
        }

        $endpoint = $provider->client->discoveryEndpoint();
        try {
            $document = $this->httpClient->request('GET', $endpoint)->toArray();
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
            $this->assertNotTheMainIssuer($provider);
        }

        $this->logger->debug('OIDC discovery config loaded', [
            'issuer' => is_string($named) ? $named : 'unknown',
            'provider' => $provider->key,
        ]);

        return $this->documents[$provider->key] = $document;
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
