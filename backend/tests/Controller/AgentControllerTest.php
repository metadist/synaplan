<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Agent;
use App\Entity\Prompt;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Agent\AgentConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class AgentControllerTest extends WebTestCase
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

    public function testCreateListGetPatchDelete(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-crud@synaplan.internal');
        $this->authenticateClient($this->client, $user);

        $this->postJson('/api/v1/agents', ['name' => 'Contract review']);
        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $created = $this->json()['agent'];
        self::assertSame('Contract review', $created['name']);
        self::assertSame('contract-review', $created['slug']);
        self::assertSame('draft', $created['status']);
        self::assertSame('agent.v1', $created['draft']['schema']);
        self::assertGreaterThan(0, $created['promptId']);

        $this->client->request('GET', '/api/v1/agents');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $list = $this->json();
        self::assertTrue($list['success']);
        self::assertNotEmpty($list['agents']);
        self::assertArrayNotHasKey('draft', $list['agents'][0]);

        $id = $created['id'];
        $this->client->request('GET', '/api/v1/agents/'.$id);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('contract-review', $this->json()['agent']['slug']);

        $this->client->request(
            'PATCH',
            '/api/v1/agents/'.$id,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'description' => 'Reviews NDAs',
                'draft' => ['schema' => 'agent.v1', 'models' => ['chat' => 'anthropic:claude-sonnet-4:chat']],
                'routable' => true,
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $updated = $this->json()['agent'];
        self::assertSame('Reviews NDAs', $updated['description']);
        self::assertTrue($updated['routable']);
        self::assertSame('anthropic:claude-sonnet-4:chat', $updated['draft']['models']['chat']);

        $promptId = (int) $created['promptId'];
        $this->client->request('DELETE', '/api/v1/agents/'.$id);
        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
        $this->em->clear();
        self::assertNull($this->em->getRepository(Prompt::class)->find($promptId));
    }

    public function testForeignIdIs404(): void
    {
        $this->enableFlag();
        $owner = $this->createUser('agent-owner@synaplan.internal');
        $other = $this->createUser('agent-other@synaplan.internal');
        $this->authenticateClient($this->client, $owner);
        $this->postJson('/api/v1/agents', ['name' => 'Private assistant']);
        $id = $this->json()['agent']['id'];

        $this->authenticateClient($this->client, $other);
        $this->client->request('GET', '/api/v1/agents/'.$id);
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    public function testInvalidDraftReturns400WithPath(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-bad-draft@synaplan.internal');
        $this->authenticateClient($this->client, $user);
        $this->postJson('/api/v1/agents', ['name' => 'Draft check']);
        $id = $this->json()['agent']['id'];

        $this->client->request(
            'PATCH',
            '/api/v1/agents/'.$id,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['draft' => ['schema' => 'agent.v1', 'tools' => ['foo' => true]]], JSON_THROW_ON_ERROR),
        );
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $body = $this->json();
        self::assertSame('tools.foo', $body['path']);
        self::assertStringContainsString('Unknown key "tools.foo"', $body['error']);
    }

    /**
     * The tasks of an assistant are found by its owner and its prompt, and
     * the prompt is deleted with the assistant: a prompt is one assistant's.
     */
    public function testAPromptThatIsAlreadyAnAssistantsIsRefused(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-shared-prompt@synaplan.internal');
        $this->authenticateClient($this->client, $user);
        $this->postJson('/api/v1/agents', ['name' => 'First on the prompt']);
        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $first = $this->json()['agent'];
        $before = $this->em->getRepository(Agent::class)->count(['ownerId' => $user->getId()]);

        $this->postJson('/api/v1/agents', ['name' => 'Second on the prompt', 'promptId' => $first['promptId']]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame(['error' => 'promptId is already the prompt of another assistant', 'path' => 'promptId'], $this->json());
        self::assertSame($before, $this->em->getRepository(Agent::class)->count(['ownerId' => $user->getId()]));
    }

    /** A prompt of the caller that no assistant uses can still become one's. */
    public function testAPromptOfTheCallerThatNoAssistantUsesIsTaken(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-own-prompt@synaplan.internal');
        $other = $this->createUser('agent-own-prompt-other@synaplan.internal');
        $free = $this->prompt((int) $user->getId(), 'free-'.bin2hex(random_bytes(4)));
        $foreign = $this->prompt((int) $other->getId(), 'foreign-'.bin2hex(random_bytes(4)));
        $this->authenticateClient($this->client, $user);

        $this->postJson('/api/v1/agents', ['name' => 'On a prompt of mine', 'promptId' => $free]);
        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame($free, $this->json()['agent']['promptId']);

        $this->postJson('/api/v1/agents', ['name' => 'On a prompt of someone else', 'promptId' => $foreign]);
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        self::assertSame(['error' => 'promptId was not found', 'path' => 'promptId'], $this->json());
    }

    public function testCreateTakesTheInstructions(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-instructions@synaplan.internal');
        $this->authenticateClient($this->client, $user);
        $text = fn (): ?string => $this->em->find(Prompt::class, $this->json()['agent']['promptId'])?->getPrompt();

        $this->postJson('/api/v1/agents', ['name' => 'Contracts', 'instructions' => 'You check contracts.']);
        self::assertSame('You check contracts.', $text());

        $this->postJson('/api/v1/agents', ['name' => 'Contracts', 'instructions' => '  ']);
        self::assertNotSame('', trim((string) $text()), 'An agent without instructions gets the ones to start from.');
    }

    public function testCreateRequiresName(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-noname@synaplan.internal');
        $this->authenticateClient($this->client, $user);
        $this->postJson('/api/v1/agents', ['description' => 'no name']);
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $body = $this->json();
        self::assertSame('name', $body['path']);
        self::assertSame('name is required', $body['error']);
    }

    public function testPatchEmptyNameReturnsPath(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-empty-name@synaplan.internal');
        $this->authenticateClient($this->client, $user);
        $this->postJson('/api/v1/agents', ['name' => 'Keep the rest']);
        $id = $this->json()['agent']['id'];

        $this->client->request(
            'PATCH',
            '/api/v1/agents/'.$id,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['name' => '   '], JSON_THROW_ON_ERROR),
        );
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $body = $this->json();
        self::assertSame('name', $body['path']);
        self::assertSame('name must not be empty', $body['error']);
    }

    public function testPatchOverlongNameReturnsPath(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-long-name@synaplan.internal');
        $this->authenticateClient($this->client, $user);
        $this->postJson('/api/v1/agents', ['name' => 'Short']);
        $id = $this->json()['agent']['id'];

        $this->client->request(
            'PATCH',
            '/api/v1/agents/'.$id,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['name' => str_repeat('a', 129)], JSON_THROW_ON_ERROR),
        );
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $body = $this->json();
        self::assertSame('name', $body['path']);
        self::assertSame('name must be at most 128 characters', $body['error']);
    }

    public function testPatchCountsUnicodeCharactersNotBytes(): void
    {
        $this->enableFlag();
        $user = $this->createUser('agent-unicode-name@synaplan.internal');
        $this->authenticateClient($this->client, $user);
        $this->postJson('/api/v1/agents', ['name' => 'Short']);
        $id = $this->json()['agent']['id'];

        $this->client->request(
            'PATCH',
            '/api/v1/agents/'.$id,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['name' => str_repeat('é', 128)], JSON_THROW_ON_ERROR),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame(str_repeat('é', 128), $this->json()['agent']['name']);

        $this->client->request(
            'PATCH',
            '/api/v1/agents/'.$id,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['name' => str_repeat('é', 129)], JSON_THROW_ON_ERROR),
        );
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $body = $this->json();
        self::assertSame('name', $body['path']);
    }

    private function enableFlag(): void
    {
        static::getContainer()->get(ConfigRepository::class)
            ->setValue(0, AgentConfig::CONFIG_GROUP, AgentConfig::KEY_ENABLED, '1');
        $this->em->flush();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postJson(string $uri, array $payload): void
    {
        $this->client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($payload));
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

    private function prompt(int $ownerId, string $topic): int
    {
        $prompt = new Prompt();
        $prompt->setOwnerId($ownerId);
        $prompt->setLanguage('en');
        $prompt->setTopic($topic);
        $prompt->setShortDescription('A prompt of the test');
        $prompt->setPrompt('Answer briefly.');
        $this->em->persist($prompt);
        $this->em->flush();

        return (int) $prompt->getId();
    }

    private function createUser(string $email): User
    {
        $existing = $this->em->getRepository(User::class)->findOneBy(['mail' => $email]);
        if ($existing instanceof User) {
            return $existing;
        }

        $user = (new User())
            ->setMail($email)
            ->setType('WEB')
            ->setProviderId('agent-rest-'.uniqid())
            ->setUserLevel('NEW');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
