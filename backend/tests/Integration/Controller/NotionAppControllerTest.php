<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\Config;
use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Service\Mcp\McpOAuthState;
use App\Service\Security\EncryptionService;
use App\Tests\Trait\AuthenticatedTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Apps → Notion: hidden while the admin flag is off, then status and the
 * writing switch on a connection that belongs only to the test user.
 */
class NotionAppControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private string $token;
    private User $user;

    private ?string $oauthFlagBefore = null;
    private bool $createdOauthFlag = false;

    /** @var list<int> */
    private array $createdServerIds = [];

    /** @var list<int> */
    private array $createdConfigIds = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        $email = 'notion-app-itest@synaplan.test';
        $user = $em->getRepository(User::class)->findOneBy(['mail' => $email]);
        if (!$user instanceof User) {
            $user = (new User())
                ->setMail($email)
                ->setType('WEB')
                ->setProviderId('notion-app-itest')
                ->setUserLevel('PRO');
            $user->setCreated(date('YmdHis'));
            $user->setEmailVerified(true);
            $em->persist($user);
            $em->flush();
        }
        $this->user = $user;
        $this->token = $this->authenticateClient($this->client, $user);

        $flag = $em->getRepository(Config::class)->findOneBy([
            'ownerId' => 0,
            'group' => 'MCP',
            'setting' => 'OAUTH_CONNECTORS_ENABLED',
        ]);
        $this->oauthFlagBefore = $flag instanceof Config ? $flag->getValue() : null;
        $this->createdOauthFlag = !$flag instanceof Config;

        $clientFlag = (new Config())
            ->setOwnerId($user->getId())
            ->setGroup('MCP')
            ->setSetting('CLIENT_ENABLED')
            ->setValue('1');
        $em->persist($clientFlag);
        $em->flush();
        $this->createdConfigIds[] = (int) $clientFlag->getId();
    }

    protected function tearDown(): void
    {
        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $connection = $em->getConnection();
        $userId = $this->user->getId();
        $promptIds = $connection->fetchFirstColumn('SELECT BID FROM BPROMPTS WHERE BOWNERID = ?', [$userId]);
        foreach ($promptIds as $promptId) {
            $connection->executeStatement('DELETE FROM BPROMPTMETA WHERE BPROMPTID = ?', [$promptId]);
        }
        if ([] !== $promptIds) {
            $connection->executeStatement('DELETE FROM BPROMPTS WHERE BOWNERID = ?', [$userId]);
        }

        foreach ($this->createdServerIds as $id) {
            $entity = $em->find(McpServerConfig::class, $id);
            if ($entity instanceof McpServerConfig) {
                $em->remove($entity);
            }
        }
        foreach ($this->createdConfigIds as $id) {
            $entity = $em->find(Config::class, $id);
            if ($entity instanceof Config) {
                $em->remove($entity);
            }
        }

        $flag = $em->getRepository(Config::class)->findOneBy([
            'ownerId' => 0,
            'group' => 'MCP',
            'setting' => 'OAUTH_CONNECTORS_ENABLED',
        ]);
        if ($this->createdOauthFlag && $flag instanceof Config) {
            $em->remove($flag);
        } elseif ($flag instanceof Config && null !== $this->oauthFlagBefore) {
            $flag->setValue($this->oauthFlagBefore);
        }
        $em->flush();

        parent::tearDown();
    }

    public function testNotionIsAbsentWhileOauthConnectorsAreOff(): void
    {
        $this->setOauthFlag('0');

        $this->request('GET', '/api/v1/apps/notion');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());

        $this->request('GET', '/api/v1/apps/notion/account');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testStatusWritingAndConnect(): void
    {
        $this->setOauthFlag('1');
        $this->setAct('1');

        $empty = $this->request('GET', '/api/v1/apps/notion');
        self::assertSame('not_connected', $empty['status']);
        self::assertNull($empty['server_id']);
        self::assertSame('not_connected', $empty['save_step']);

        $noAccount = $this->request('GET', '/api/v1/apps/notion/account');
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertTrue($noAccount['success']);
        self::assertNull($noAccount['workspace_name']);
        self::assertNull($noAccount['user_email']);

        $this->request('PATCH', '/api/v1/apps/notion', ['allow_write' => true]);
        self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $this->client->getResponse()->getStatusCode());

        $em = $this->client->getContainer()->get('doctrine')->getManager();
        /** @var EncryptionService $encryption */
        $encryption = $this->client->getContainer()->get(EncryptionService::class);
        $server = new McpServerConfig();
        $server->setUserId($this->user->getId())
            ->setName('Notion')
            ->setUrl('https://mcp.notion.com/mcp')
            ->setAuthMode(McpServerConfig::AUTH_MODE_OAUTH)
            ->setEnabled(true);
        $server->setDecryptedOAuthState(new McpOAuthState(
            resource: 'https://mcp.notion.com/mcp',
            status: McpOAuthState::STATUS_CONNECTED,
            accessToken: 'at-test',
        ), $encryption);
        $em->persist($server);
        $em->flush();
        $this->createdServerIds[] = (int) $server->getId();

        $connected = $this->request('GET', '/api/v1/apps/notion');
        self::assertSame('connected', $connected['status']);
        self::assertSame('ready', $connected['save_step']);
        self::assertArrayNotHasKey('allow_write', $connected);
        self::assertArrayNotHasKey('write_auto', $connected);
        self::assertSame(['shared_by' => null, 'shared_server_id' => null, 'can_share' => false, 'shared_on' => false], $connected['sharing']);

        $this->setAct('0');
        $actOff = $this->request('GET', '/api/v1/apps/notion');
        self::assertSame('connected', $actOff['status']);
        self::assertSame('act_off', $actOff['save_step']);

        $sharing = $this->request('PATCH', '/api/v1/apps/notion/sharing', ['shared' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame('Only an admin can share their own Notion connection. Nothing was shared.', $sharing['error']);
    }

    public function testNewNotionEndpointsAreAbsentWhileOauthConnectorsAreOff(): void
    {
        $this->setOauthFlag('0');

        foreach ([['GET', '/api/v1/apps/notion/activity'], ['GET', '/api/v1/apps/notion/watches'], ['DELETE', '/api/v1/apps/notion/watches/1']] as [$method, $uri]) {
            $this->request($method, $uri);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }
    }

    public function testActivityWatchesAndFilesWithoutAConnection(): void
    {
        $this->setOauthFlag('1');

        $activity = $this->request('GET', '/api/v1/apps/notion/activity');
        self::assertSame(['success' => true, 'items' => []], $activity);

        $watches = $this->request('GET', '/api/v1/apps/notion/watches');
        self::assertSame([], $watches['watches']);
        self::assertSame(20, $watches['limit']);

        $follow = $this->request('POST', '/api/v1/apps/notion/watches', [
            'page' => 'https://www.notion.so/Roadmap-39797ad60eb3806db59eef7653838664',
            'action' => 'searchable',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame('Connect Notion first. Nothing is followed yet.', $follow['error']);

        $push = $this->request('POST', '/api/v1/apps/notion/files', ['file_id' => 999999, 'page' => 'https://www.notion.so/x']);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertStringContainsString('Nothing was added to Notion.', (string) $push['error']);

        $shared = $this->request('POST', '/api/v1/apps/notion/shared/use');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertSame('Nobody shares a Notion connection here. Connect your own instead.', $shared['error']);

        $this->request('PATCH', '/api/v1/apps/notion/watches/999999', ['enabled' => false]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /** "Act through connected tools" as an own row of the test user. */
    private function setAct(string $value): void
    {
        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $row = ['ownerId' => $this->user->getId(), 'group' => 'MULTITASK', 'setting' => 'MCP_ACTION_ENABLED'];
        $act = $em->getRepository(Config::class)->findOneBy($row);
        if (!$act instanceof Config) {
            $act = (new Config())->setOwnerId($row['ownerId'])->setGroup($row['group'])->setSetting($row['setting']);
            $em->persist($act);
        }
        $act->setValue($value);
        $em->flush();
        $this->createdConfigIds[] = (int) $act->getId();
    }

    private function setOauthFlag(string $value): void
    {
        $em = $this->client->getContainer()->get('doctrine')->getManager();
        $flag = $em->getRepository(Config::class)->findOneBy([
            'ownerId' => 0,
            'group' => 'MCP',
            'setting' => 'OAUTH_CONNECTORS_ENABLED',
        ]);
        if (!$flag instanceof Config) {
            $flag = (new Config())->setOwnerId(0)->setGroup('MCP')->setSetting('OAUTH_CONNECTORS_ENABLED');
            $em->persist($flag);
            $this->createdOauthFlag = true;
        }
        $flag->setValue($value);
        $em->flush();
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $uri, array $payload = []): array
    {
        $this->client->request($method, $uri, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], [] === $payload && 'POST' !== $method ? null : (string) json_encode($payload));

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
