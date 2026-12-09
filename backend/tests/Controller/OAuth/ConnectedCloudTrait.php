<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Entity\ExternalIdentity;
use App\Entity\PlatformInstance;
use App\Entity\User;
use App\Repository\PlatformInstanceRepository;
use App\Service\Federation\FederationSigner;
use App\Service\PlatformLink\DeliveryOriginPolicy;
use App\Service\PlatformLink\NotifyKeyStore;
use App\Service\PlatformLink\SignedNotificationClient;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Clouds a person has connected, each with a delivery address an
 * administrator approved. What Synaplan sends there is recorded instead of
 * leaving the machine, and answered with an empty JSON object.
 */
trait ConnectedCloudTrait
{
    use CloudClientTrait;

    /** A documentation address (RFC 5737), approved for every cloud here. */
    private const CLOUD_ADDRESS = '198.51.100.7';
    private const DELIVERY_URL = 'https://'.self::CLOUD_ADDRESS.'/apps/synaplan/notify';

    /** @var list<array{url: string, body: string}> */
    private array $sent = [];

    /** @var array<string, string> host of each registered cloud, by client id */
    private array $hosts = [];

    private function bootConnectedClouds(): void
    {
        $this->bootCloud();
        $container = static::getContainer();
        $container->set(SignedNotificationClient::class, new SignedNotificationClient(
            new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
                $this->sent[] = ['url' => $url, 'body' => (string) $options['body']];

                return new MockResponse('{}');
            }),
            $container->get(NotifyKeyStore::class),
            $container->get(FederationSigner::class),
            $container->get(DeliveryOriginPolicy::class),
            new NullLogger(),
            $this->issuer(),
        ));
    }

    /**
     * Registers a cloud on a host of its own, with the approved delivery
     * address; returns its client id.
     */
    private function cloud(): string
    {
        $this->host = 'cloud-'.bin2hex(random_bytes(4)).'.example.com';
        $this->reuseInitialAccessToken();
        $clientId = (string) $this->register(self::IAT)['client_id'];
        $this->hosts[$clientId] = $this->host;

        $instance = static::getContainer()->get(PlatformInstanceRepository::class)->findByInstanceId($clientId);
        self::assertInstanceOf(PlatformInstance::class, $instance);
        $instance->setApprovedHosts([self::CLOUD_ADDRESS]);
        $instance->setDeliveryUrl(self::DELIVERY_URL);
        $this->em->flush();

        return $clientId;
    }

    /**
     * @return array<string, mixed> the tokens the cloud holds for this account
     */
    private function link(string $clientId, User $user, string $externalId): array
    {
        $this->host = $this->hosts[$clientId];

        return $this->grant($clientId, $user, $externalId);
    }

    private function linkId(string $clientId, string $externalId): int
    {
        $identity = $this->identities()->findOneByTriple('nextcloud', $clientId, $externalId);
        self::assertInstanceOf(ExternalIdentity::class, $identity);

        return (int) $identity->getId();
    }

    /**
     * The notification keys as a cloud reads them from Synaplan.
     *
     * @return list<string>
     */
    private function publishedNotificationKeys(): array
    {
        $this->client->request('GET', '/.well-known/jwks.json');
        self::assertResponseIsSuccessful();
        $keys = [];
        foreach ($this->json()['keys'] as $key) {
            if ('OKP' === ($key['kty'] ?? null)) {
                $keys[] = (string) $key['x'];
            }
        }

        return $keys;
    }
}
