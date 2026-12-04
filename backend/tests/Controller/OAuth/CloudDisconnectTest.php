<?php

declare(strict_types=1);

namespace App\Tests\Controller\OAuth;

use App\Entity\ExternalIdentity;
use App\Entity\PlatformInstance;
use App\Entity\User;
use App\Repository\PlatformInstanceRepository;
use App\Service\Admin\AdminUserProvisioningService;
use App\Service\Federation\FederationSigner;
use App\Service\PlatformLink\DeliveryOriginPolicy;
use App\Service\PlatformLink\Exception\PlatformManagedByAdministratorException;
use App\Service\PlatformLink\NotificationToken;
use App\Service\PlatformLink\NotifyKeyStore;
use App\Service\PlatformLink\SignedNotificationClient;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person disconnects one cloud under Apps -> Connected
 * (DELETE /api/v1/me/platform-links/{id}): that link's tokens stop working,
 * the cloud is told, and nothing else the person connected changes.
 *
 * Each cloud has a delivery address an administrator approved; what
 * Synaplan sends there is recorded instead of leaving the machine.
 */
final class CloudDisconnectTest extends WebTestCase
{
    use CloudClientTrait;

    /** A documentation address (RFC 5737), approved for every cloud here. */
    private const CLOUD_ADDRESS = '198.51.100.7';
    private const DELIVERY_URL = 'https://'.self::CLOUD_ADDRESS.'/apps/synaplan/notify';

    /** @var list<array{url: string, body: string}> */
    private array $sent = [];

    /** @var array<string, string> host of each registered cloud, by client id */
    private array $hosts = [];

    protected function setUp(): void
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

    protected function tearDown(): void
    {
        $this->forgetFailedAuthentications();
        parent::tearDown();
    }

    public function testDisconnectingACloudEndsItsAccessAndRefreshTokens(): void
    {
        $user = $this->person();
        $cloud = $this->cloud();
        $tokens = $this->link($cloud, $user, 'ada');
        self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']));

        $this->disconnect($user, $this->linkId($cloud, 'ada'));
        self::assertResponseIsSuccessful();
        self::assertSame(['success' => true], $this->json());

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->readFilesWith((string) $tokens['access_token']), 'the access token is refused');
        $this->refresh($cloud, (string) $tokens['refresh_token']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, 'the refresh token is revoked');
        self::assertSame('invalid_grant', $this->json()['error']);
    }

    public function testDisconnectingRevokesTheIdentityAndTellsTheCloud(): void
    {
        $user = $this->person();
        $cloud = $this->cloud();
        $this->link($cloud, $user, 'ada');
        $linkId = $this->linkId($cloud, 'ada');
        self::assertContains($linkId, $this->listedLinks($user));

        $this->disconnect($user, $linkId);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame(ExternalIdentity::STATUS_REVOKED, $this->identities()->find($linkId)?->getStatus());
        self::assertNotContains($linkId, $this->listedLinks($user), 'Apps -> Connected no longer lists it');

        self::assertCount(1, $this->sent, 'one notice');
        self::assertSame(self::DELIVERY_URL, $this->sent[0]['url']);
        $token = $this->sent[0]['body'];
        $keys = $this->publishedNotificationKeys();
        self::assertSame(NotificationToken::OK, NotificationToken::verdict($token, $this->issuer(), $cloud, $keys, time()), 'the cloud accepts it with the keys Synaplan publishes');
        $claims = NotificationToken::verifiedClaims($token, $keys);
        self::assertSame(['identity_revoked', 'ada'], [$claims['type'] ?? null, $claims['sub'] ?? null]);
        self::assertStringStartsWith($linkId.'.', (string) ($claims['id'] ?? ''));
    }

    public function testDisconnectingOneCloudLeavesThePersonsOtherLinksWorking(): void
    {
        $user = $this->person();
        $cloud = $this->cloud();
        $ada = $this->link($cloud, $user, 'ada');
        $grace = $this->link($cloud, $user, 'grace');
        $elsewhere = $this->cloud();
        $sameNameElsewhere = $this->link($elsewhere, $user, 'ada');

        $this->disconnect($user, $this->linkId($cloud, 'ada'));
        self::assertResponseIsSuccessful();
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->readFilesWith((string) $ada['access_token']));

        foreach (['another account on the same cloud' => [$cloud, $grace, 'grace'], 'the same account name on another cloud' => [$elsewhere, $sameNameElsewhere, 'ada']] as $what => [$clientId, $tokens, $externalId]) {
            self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']), $what);
            $this->refresh($clientId, (string) $tokens['refresh_token']);
            self::assertResponseIsSuccessful($what);
            $this->em->clear();
            self::assertSame(ExternalIdentity::STATUS_ACTIVE, $this->identities()->find($this->linkId($clientId, $externalId))?->getStatus(), $what);
        }
    }

    public function testAnotherAccountCannotDisconnectTheLink(): void
    {
        $owner = $this->person();
        $cloud = $this->cloud();
        $tokens = $this->link($cloud, $owner, 'ada');
        $linkId = $this->linkId($cloud, 'ada');

        $this->disconnect($this->person(), $linkId);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(['success' => false, 'error' => 'Link not found.'], $this->json());

        self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']));
        $this->em->clear();
        self::assertSame(ExternalIdentity::STATUS_ACTIVE, $this->identities()->find($linkId)?->getStatus());
        self::assertSame([], $this->sent, 'the cloud is told nothing');
    }

    public function testALinkTheAdministratorManagesCannotBeDisconnectedByThePerson(): void
    {
        $cloud = $this->cloud();
        $instance = static::getContainer()->get(PlatformInstanceRepository::class)->findByInstanceId($cloud);
        self::assertInstanceOf(PlatformInstance::class, $instance);
        $user = static::getContainer()->get(AdminUserProvisioningService::class)
            ->provision('nextcloud', 'managed', 'managed-'.bin2hex(random_bytes(4)).'@synaplan.internal', instance: $instance)['user'];
        $linkId = $this->linkId($cloud, 'managed');
        self::assertSame(ExternalIdentity::MODE_PROVISION, $this->identities()->find($linkId)?->getMode());

        $this->disconnect($user, $linkId);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(PlatformManagedByAdministratorException::CODE, $this->json()['code']);

        $this->em->clear();
        self::assertSame(ExternalIdentity::STATUS_ACTIVE, $this->identities()->find($linkId)?->getStatus());
        self::assertContains($linkId, $this->listedLinks($user));
        self::assertSame([], $this->sent, 'the cloud is told nothing');
    }

    public function testDisconnectIsGoneWhilePlatformLinksAreOff(): void
    {
        $user = $this->person();
        $cloud = $this->cloud();
        $tokens = $this->link($cloud, $user, 'ada');
        $linkId = $this->linkId($cloud, 'ada');

        $this->switchPlatformLinks(false);
        $this->disconnect($user, $linkId);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertArrayNotHasKey('success', $this->json(), 'the route is gone, not the link');

        $this->switchPlatformLinks(true);
        $this->em->clear();
        self::assertSame(ExternalIdentity::STATUS_ACTIVE, $this->identities()->find($linkId)?->getStatus(), 'the 404 did not disconnect anything');
        self::assertSame(Response::HTTP_OK, $this->readFilesWith((string) $tokens['access_token']));
        self::assertSame([], $this->sent, 'the cloud is told nothing');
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
     * The Disconnect button. The person's session ends with the request.
     */
    private function disconnect(User $user, int $linkId): void
    {
        $this->authenticateClient($this->client, $user);
        $this->client->request('DELETE', '/api/v1/me/platform-links/'.$linkId, server: ['HTTP_ACCEPT' => 'application/json']);
        $this->client->getCookieJar()->clear();
    }

    /**
     * @return list<int> the link ids Apps -> Connected shows the person
     */
    private function listedLinks(User $user): array
    {
        $this->authenticateClient($this->client, $user);
        $this->client->request('GET', '/api/v1/me/platform-links');
        $this->client->getCookieJar()->clear();
        self::assertResponseIsSuccessful();

        return array_map(static fn (array $link): int => (int) $link['id'], $this->json()['links']);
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
