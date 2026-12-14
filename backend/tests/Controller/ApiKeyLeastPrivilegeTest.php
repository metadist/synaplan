<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Service\ApiKey\ManualApiKeyService;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A key made on the API keys page reaches the model gateway and nothing
 * else unless its owner picks more, and no key manages keys.
 */
final class ApiKeyLeastPrivilegeTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    public function testAKeyWithoutChosenScopesReachesTheGatewayOnly(): void
    {
        $owner = $this->user('least-privilege-default@synaplan.internal', 'ADMIN');
        $this->authenticateClient($this->client, $owner);
        $this->send('POST', '/api/v1/apikeys', ['name' => 'News batch jobs']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        self::assertSame(['api'], $this->json()['api_key']['scopes']);
        $secret = (string) $this->json()['api_key']['key'];
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        foreach (['/api/v1/apikeys', '/api/v1/admin/users', '/api/v1/chats', '/api/v1/files'] as $path) {
            $this->client->request('GET', $path, server: ['HTTP_X_API_KEY' => $secret]);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $path);
            self::assertSame('insufficient_scope', $this->json()['code'], $path);
        }
    }

    public function testALegacyKeyKeepsItsReachButCannotManageKeys(): void
    {
        $owner = $this->user('least-privilege-legacy@synaplan.internal', 'PRO');
        $secret = 'sk_'.bin2hex(random_bytes(20));
        $this->persistKey($owner, ['legacy'], $secret);
        $server = ['HTTP_X_API_KEY' => $secret];

        $this->client->request('GET', '/api/v1/chats', server: $server);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/api/v1/apikeys', server: $server);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAFullAccessKeyCannotManageKeysButCanRevokeItself(): void
    {
        $owner = $this->user('least-privilege-wildcard@synaplan.internal', 'PRO');
        $other = $this->persistKey($owner, ['api']);
        $secret = 'sk_'.bin2hex(random_bytes(20));
        $self = $this->persistKey($owner, ['*'], $secret);
        $server = ['HTTP_X_API_KEY' => $secret];

        $this->client->request('GET', '/api/v1/apikeys', server: $server);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->send('POST', '/api/v1/apikeys', ['name' => 'Spawned', 'scopes' => ['*']], $server);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->send('PATCH', '/api/v1/apikeys/'.$other->getId(), ['scopes' => ['*']], $server);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('DELETE', '/api/v1/apikeys/'.$other->getId(), server: $server);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('DELETE', '/api/v1/apikeys/'.$self->getId(), server: $server);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $this->em->clear();
        self::assertNull($this->em->getRepository(ApiKey::class)->find($self->getId()));
        $kept = $this->em->getRepository(ApiKey::class)->find($other->getId());
        self::assertInstanceOf(ApiKey::class, $kept);
        self::assertSame(['api'], $kept->getScopes());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedCreates')]
    public function testInvalidInputIsRefusedAndNothingIsStored(array $body, string $param): void
    {
        $owner = $this->user('least-privilege-invalid@synaplan.internal', 'PRO');
        $before = \count($this->em->getRepository(ApiKey::class)->findBy(['ownerId' => $owner->getId()]));
        $this->authenticateClient($this->client, $owner);

        $this->send('POST', '/api/v1/apikeys', $body);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST, (string) $this->client->getResponse()->getContent());
        self::assertSame('INVALID_INPUT', $this->json()['code']);
        self::assertSame($param, $this->json()['param']);
        self::assertCount($before, $this->em->getRepository(ApiKey::class)->findBy(['ownerId' => $owner->getId()]));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedCreates(): iterable
    {
        yield 'no name' => [['scopes' => ['api']], 'name'];
        yield 'blank name' => [['name' => '   '], 'name'];
        yield 'name is not a string' => [['name' => ['Bot']], 'name'];
        yield 'name too long' => [['name' => str_repeat('a', 129)], 'name'];
        yield 'scopes is a string' => [['name' => 'Bot', 'scopes' => 'api'], 'scopes'];
        yield 'empty scopes' => [['name' => 'Bot', 'scopes' => []], 'scopes'];
        yield 'unknown scope' => [['name' => 'Bot', 'scopes' => ['api', 'admin']], 'scopes'];
        yield 'demo scope' => [['name' => 'Bot', 'scopes' => ['freeapi']], 'scopes'];
        yield 'legacy scope' => [['name' => 'Bot', 'scopes' => ['legacy']], 'scopes'];
        yield 'scope is not a string' => [['name' => 'Bot', 'scopes' => [7]], 'scopes'];
    }

    public function testTheNameZeroIsAName(): void
    {
        $this->authenticateClient($this->client, $this->user('least-privilege-zero@synaplan.internal', 'PRO'));

        $this->send('POST', '/api/v1/apikeys', ['name' => '0', 'scopes' => ['api', 'webhooks:email']]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        self::assertSame('0', $this->json()['api_key']['name']);
        self::assertSame(['api', 'webhooks:email'], $this->json()['api_key']['scopes']);
    }

    public function testAnUpdateWithInvalidScopesChangesNothing(): void
    {
        $owner = $this->user('least-privilege-update@synaplan.internal', 'PRO');
        $key = $this->persistKey($owner, ['api']);
        $this->authenticateClient($this->client, $owner);

        $this->send('PATCH', '/api/v1/apikeys/'.$key->getId(), ['name' => 'Renamed', 'scopes' => []]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->em->clear();
        $stored = $this->em->getRepository(ApiKey::class)->find($key->getId());
        self::assertInstanceOf(ApiKey::class, $stored);
        self::assertSame(['api'], $stored->getScopes());
        self::assertSame('Least privilege', $stored->getName());
    }

    public function testTheActiveKeyCountIsCapped(): void
    {
        $owner = $this->user('least-privilege-limit@synaplan.internal', 'PRO');
        $active = \count($this->em->getRepository(ApiKey::class)->findBy(['ownerId' => $owner->getId(), 'status' => 'active']));
        for ($i = $active; $i < ManualApiKeyService::MAX_ACTIVE_KEYS; ++$i) {
            $this->persistKey($owner, ['api']);
        }
        $inactive = $this->persistKey($owner, ['api']);
        $inactive->setStatus('inactive');
        $this->em->flush();
        $this->authenticateClient($this->client, $owner);

        $this->send('POST', '/api/v1/apikeys', ['name' => 'One too many']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('API_KEY_LIMIT_REACHED', $this->json()['code']);

        $this->send('PATCH', '/api/v1/apikeys/'.$inactive->getId(), ['status' => 'active']);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $server
     */
    private function send(string $method, string $uri, array $payload, array $server = []): void
    {
        $this->client->request($method, $uri, server: ['CONTENT_TYPE' => 'application/json'] + $server, content: (string) json_encode($payload));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, 'Response was not JSON: '.$this->client->getResponse()->getContent());

        return $decoded;
    }

    private function user(string $email, string $level): User
    {
        $existing = $this->em->getRepository(User::class)->findOneBy(['mail' => $email]);
        if ($existing instanceof User) {
            return $existing;
        }

        $user = (new User())
            ->setMail($email)
            ->setType('WEB')
            ->setProviderId('least-privilege-'.uniqid())
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * @param list<string> $scopes
     */
    private function persistKey(User $owner, array $scopes, ?string $secret = null): ApiKey
    {
        $key = (new ApiKey())
            ->setOwner($owner)
            ->setKey($secret ?? 'sk_'.bin2hex(random_bytes(20)))
            ->setStatus('active')
            ->setName('Least privilege')
            ->setScopes($scopes);
        $this->em->persist($key);
        $this->em->flush();

        return $key;
    }
}
