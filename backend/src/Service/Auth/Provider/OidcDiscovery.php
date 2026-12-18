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
 * document names another one. The main provider takes the issuer its
 * document names, as it always did.
 */
final class OidcDiscovery
{
    /** @var array<string, array<string, mixed>> */
    private array $documents = [];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \Throwable when the document cannot be read, or names another issuer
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
        if (null !== $expected && (!is_string($named) || OidcProviders::issuerOf($named) !== OidcProviders::issuerOf($expected))) {
            $this->logger->error('OIDC discovery document names another issuer', [
                'provider' => $provider->key,
                'expected' => $expected,
                'named' => is_string($named) ? $named : null,
            ]);
            throw new \UnexpectedValueException('The discovery document names another issuer.');
        }

        $this->logger->debug('OIDC discovery config loaded', [
            'issuer' => is_string($named) ? $named : 'unknown',
            'provider' => $provider->key,
        ]);

        return $this->documents[$provider->key] = $document;
    }
}
