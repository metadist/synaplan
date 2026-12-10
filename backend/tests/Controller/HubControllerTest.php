<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\CustomTool;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Security\ApiKeyScope;
use App\Service\Hub\HubSharing;
use App\Service\Tool\ToolsConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The hub end to end through the kernel: what the browser shares, what a key
 * with a hub scope reaches over REST and over the MCP server, and the
 * approval a write waits for. Custom tools stand in for services, so no call
 * leaves the test.
 */
final class HubControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private const MAIL = 'hub-test@synaplan.internal';
    private const KEY_READ = 'sk_hub_test_read_0000000000000000000000000000000000000000000001';
    private const KEY_WRITE = 'sk_hub_test_write_000000000000000000000000000000000000000000002';
    private const KEY_LEGACY = 'sk_hub_test_legacy_00000000000000000000000000000000000000000003';
    private const KEY_MIXED = 'sk_hub_test_mixed_000000000000000000000000000000000000000000004';
    private const PROTOCOL_VERSION = '2025-11-25';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $user;
    private int $weatherId;
    private int $noteId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->user = $this->person();
        $userId = (int) $this->user->getId();
        $config = $this->config();
        $config->setValue($userId, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_CUSTOM_HTTP_ENABLED, '1');
        $config->setValue($userId, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_APPROVALS_ENABLED, '1');
        $config->deleteValue($userId, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_HUB_ENABLED);
        $this->share([]);
        $this->weatherId = $this->customTool('hub_weather', 'Weather', 'read', null);
        $this->noteId = $this->customTool('hub_post_note', 'Post note', 'write', ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]]);
        $this->key(self::KEY_READ, ['hub:read']);
        $this->key(self::KEY_WRITE, ['hub:write']);
        $this->key(self::KEY_LEGACY, [ApiKeyScope::LEGACY]);
        $this->key(self::KEY_MIXED, ['hub:read', 'iam:read']);
    }

    public function testWhatIsSharedIsChosenInTheBrowserOnly(): void
    {
        $this->authenticateClient($this->client, $this->user);
        $this->client->request('GET', '/api/v1/hub/sharing');
        self::assertResponseIsSuccessful();
        $services = $this->json()['services'];
        self::assertContains(['kind' => 'custom', 'id' => $this->weatherId, 'name' => 'Weather', 'enabled' => true, 'shareable' => true, 'level' => 'off', 'tools' => 1, 'note' => null], $services);

        $this->client->request('PUT', '/api/v1/hub/sharing/custom/'.$this->weatherId, server: ['CONTENT_TYPE' => 'application/json'], content: '{"level":"read"}');
        self::assertResponseIsSuccessful();
        self::assertSame('read', $this->json()['service']['level']);
        $this->client->request('PUT', '/api/v1/hub/sharing/custom/'.$this->weatherId, server: ['CONTENT_TYPE' => 'application/json'], content: '{"level":"everything"}');
        self::assertResponseStatusCodeSame(422);
        $this->client->request('PUT', '/api/v1/hub/sharing/custom/999999999', server: ['CONTENT_TYPE' => 'application/json'], content: '{"level":"all"}');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('PUT', '/api/v1/hub/sharing/custom/'.$this->noteId, server: ['CONTENT_TYPE' => 'application/json'], content: '{"level":"all"}');
        $this->client->request('PUT', '/api/v1/hub/sharing/custom/'.$this->weatherId, server: ['CONTENT_TYPE' => 'application/json'], content: '{"level":"off"}');
        $this->client->request('GET', '/api/v1/hub/sharing');
        $levels = array_column(array_filter($this->json()['services'], static fn (array $service): bool => 'custom' === $service['kind']), 'level', 'id');
        self::assertSame(['off', 'all'], [$levels[$this->weatherId], $levels[$this->noteId]], 'each service keeps its own level');

        $token = $this->authenticateClient($this->client, $this->user);
        $this->client->getCookieJar()->clear();
        $this->client->request('PUT', '/api/v1/hub/sharing/custom/'.$this->weatherId.'?token='.$token, server: ['CONTENT_TYPE' => 'application/json'], content: '{"level":"all"}');
        self::assertResponseStatusCodeSame(403, 'a token in the address is not the session');
        foreach ([self::KEY_WRITE, self::KEY_LEGACY] as $key) {
            $this->client->request('PUT', '/api/v1/hub/sharing/custom/'.$this->noteId, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $key], content: '{"level":"all"}');
            self::assertResponseStatusCodeSame(403, 'no key widens what it reaches');
        }
    }

    public function testAKeyReachesTheSharedToolsItsScopeAllows(): void
    {
        $this->share(['custom:'.$this->weatherId => 'all', 'custom:'.$this->noteId => 'all']);

        self::assertSame([$this->hubName('weather')], $this->toolNames(self::KEY_READ));
        self::assertEqualsCanonicalizing([$this->hubName('weather'), $this->hubName('post_note')], $this->toolNames(self::KEY_WRITE));
        self::assertSame([], $this->toolNames(self::KEY_LEGACY), 'a legacy full-access key does not inherit the hub');

        $this->client->request('GET', '/api/v1/hub/tools', server: ['HTTP_X_API_KEY' => self::KEY_WRITE]);
        self::assertStringContainsString('"inputSchema":{"type":"object","properties":{}}', (string) $this->client->getResponse()->getContent(), 'an empty schema stays a JSON object');
        $note = array_values(array_filter($this->json()['tools'], fn (array $tool): bool => $this->hubName('post_note') === $tool['name']))[0];
        self::assertSame(['write', 'approve', 'Post note'], [$note['sideEffect'], $note['permission'], $note['title']]);

        $this->config()->setValue((int) $this->user->getId(), ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_HUB_ENABLED, '0');
        $this->client->request('GET', '/api/v1/hub/tools', server: ['HTTP_X_API_KEY' => self::KEY_WRITE]);
        self::assertResponseStatusCodeSame(404, 'switched off, the hub is not there');
    }

    public function testAWriteWaitsForTheApprovalItAskedForOnceAndARejectionStands(): void
    {
        $this->share(['custom:'.$this->noteId => 'all']);
        $call = ['tool' => $this->hubName('post_note'), 'arguments' => ['text' => 'Meeting moved to 3 pm']];

        $this->call(self::KEY_WRITE, $call);
        self::assertResponseStatusCodeSame(202);
        $first = $this->json();
        self::assertSame('approval_required', $first['status']);
        $approvalId = $first['approval']['id'];

        $this->call(self::KEY_WRITE, ['tool' => $call['tool'], 'arguments' => ['text' => 'Meeting moved to 3 pm']]);
        self::assertResponseStatusCodeSame(202);
        self::assertSame($approvalId, $this->json()['approval']['id'], 'asking again does not ask the person twice');

        $this->client->request('GET', '/api/v1/hub/approvals/'.$approvalId, server: ['HTTP_X_API_KEY' => self::KEY_READ]);
        self::assertSame('pending', $this->json()['approval']['status']);
        $token = $this->authenticateClient($this->client, $this->user);
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/v1/hub/approvals/'.$approvalId.'?token='.$token);
        self::assertResponseStatusCodeSame(404, 'a token in the address reaches nothing of the hub');

        $this->authenticateClient($this->client, $this->user);
        $this->client->request('POST', '/api/v1/approvals/'.$approvalId.'/reject', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseIsSuccessful();
        $this->client->getCookieJar()->clear();

        $this->call(self::KEY_WRITE, $call);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('rejected', $this->json()['status']);
    }

    public function testACallTheHubCannotReadOrAToolItDoesNotHaveIsRefused(): void
    {
        $this->share(['custom:'.$this->weatherId => 'all']);

        $this->client->request('POST', '/api/v1/hub/call', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => self::KEY_WRITE], content: '{"tool":"x","arguments":[1,2]}');
        self::assertResponseStatusCodeSame(400);
        $this->call(self::KEY_WRITE, ['tool' => 'custom:hub_weather', 'arguments' => []]);
        self::assertResponseStatusCodeSame(404, 'only catalog names run');
        $this->call(self::KEY_READ, ['tool' => $this->hubName('post_note'), 'arguments' => []]);
        self::assertResponseStatusCodeSame(404, 'a tool outside the sharing does not exist for the client');
    }

    public function testTheMcpServerOffersTheHubAndAHubKeySeesNothingElse(): void
    {
        $this->share(['custom:'.$this->weatherId => 'all', 'custom:'.$this->noteId => 'all']);

        $hubOnly = $this->mcpTools(self::KEY_WRITE);
        self::assertEqualsCanonicalizing([$this->hubName('weather'), $this->hubName('post_note')], $hubOnly);

        $legacy = $this->mcpTools(self::KEY_LEGACY);
        self::assertContains('synaplan_chat', $legacy);
        self::assertNotContains($this->hubName('weather'), $legacy, 'a legacy key does not inherit the hub');

        self::assertSame([$this->hubName('weather')], $this->mcpTools(self::KEY_MIXED), 'another scope next to the hub does not open Synaplan\'s own tools');

        $session = $this->mcpSession(self::KEY_WRITE);
        $result = $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => $this->hubName('post_note'), 'arguments' => ['text' => 'hi']]], self::KEY_WRITE, $session);
        self::assertTrue($result['result']['isError']);
        self::assertStringContainsString('needs the approval of the person in Synaplan', $result['result']['content'][0]['text']);
    }

    private function hubName(string $tool): string
    {
        return sprintf('custom__%d__hub_%s', 'weather' === $tool ? $this->weatherId : $this->noteId, $tool);
    }

    /**
     * @return list<string>
     */
    private function toolNames(string $key): array
    {
        $this->client->request('GET', '/api/v1/hub/tools', server: ['HTTP_X_API_KEY' => $key]);
        self::assertResponseIsSuccessful();

        return array_values(array_filter(array_column($this->json()['tools'], 'name'), static fn (string $name): bool => str_contains($name, '__hub_')));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $key, array $body): void
    {
        $this->client->request('POST', '/api/v1/hub/call', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $key], content: (string) json_encode($body));
    }

    /**
     * @return list<string>
     */
    private function mcpTools(string $key): array
    {
        $result = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $key, $this->mcpSession($key));
        $names = array_column($result['result']['tools'], 'name');

        return array_values(array_filter($names, static fn (string $name): bool => !str_starts_with($name, 'custom__') || str_contains($name, '__hub_')));
    }

    private function mcpSession(string $key): string
    {
        $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => self::PROTOCOL_VERSION, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'phpunit-hub', 'version' => '1.0.0']]], $key, null);
        $session = (string) $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $this->rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $key, $session);

        return $session;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function rpc(array $payload, string $key, ?string $session): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => self::PROTOCOL_VERSION, 'HTTP_X_API_KEY' => $key];
        if (null !== $session && '' !== $session) {
            $server['HTTP_MCP_SESSION_ID'] = $session;
        }
        $this->client->request('POST', '/mcp', server: $server, content: (string) json_encode($payload));
        $body = (string) $this->client->getResponse()->getContent();
        if (str_contains($body, 'data:')) {
            $lines = array_values(array_filter(explode("\n", $body), static fn (string $line): bool => str_starts_with($line, 'data:')));
            $body = substr((string) end($lines), 5);
        }
        $decoded = json_decode(trim($body), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, string> $levels
     */
    private function share(array $levels): void
    {
        $userId = (int) $this->user->getId();
        $config = $this->config();
        foreach (array_keys($config->ownValues($userId, HubSharing::CONFIG_GROUP)) as $service) {
            $config->deleteValue($userId, HubSharing::CONFIG_GROUP, $service);
        }
        foreach ($levels as $service => $level) {
            $config->upsertValue($userId, HubSharing::CONFIG_GROUP, $service, $level);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function config(): ConfigRepository
    {
        return static::getContainer()->get(ConfigRepository::class);
    }

    private function person(): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['mail' => self::MAIL]);
        if (!$user instanceof User) {
            $user = new User();
            $user->setMail(self::MAIL);
            $user->setCreated(date('YmdHis'));
            $user->setType('WEB');
            $user->setProviderId('hub-test');
            $user->setUserLevel('PRO');
            $user->setEmailVerified(true);
            $this->em->persist($user);
            $this->em->flush();
        }

        return $user;
    }

    /**
     * @param array<string, mixed>|null $schema
     */
    private function customTool(string $name, string $title, string $sideEffect, ?array $schema): int
    {
        $tool = $this->em->getRepository(CustomTool::class)->findOneBy(['ownerId' => $this->user->getId(), 'name' => $name]);
        if (!$tool instanceof CustomTool) {
            $tool = new CustomTool((int) $this->user->getId(), $name, $title);
            $tool->setSpec(['method' => 'POST', 'url' => 'https://tools.example.com/'.$name]);
            $this->em->persist($tool);
        }
        $tool->setInputSchema($schema);
        $tool->setSideEffect($sideEffect);
        $tool->setEnabled(true);
        $this->em->flush();

        return (int) $tool->getId();
    }

    /**
     * @param list<string> $scopes
     */
    private function key(string $secret, array $scopes): void
    {
        $key = $this->em->getRepository(ApiKey::class)->findOneBy(['key' => $secret]);
        if (!$key instanceof ApiKey) {
            $key = new ApiKey();
            $key->setOwner($this->user);
            $key->setKey($secret);
            $key->setName('Hub test');
            $this->em->persist($key);
        }
        $key->setStatus('active');
        $key->setScopes($scopes);
        $this->em->flush();
    }
}
