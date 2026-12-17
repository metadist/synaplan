<?php

declare(strict_types=1);

namespace App\Tests\Integration\Mcp;

use App\Entity\Chat;
use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\PromptMeta;
use App\Entity\User;
use App\Entity\Widget;
use App\Repository\ConfigRepository;
use App\Service\Agent\AgentConfig;
use App\Service\Agent\AgentPublisher;
use App\Service\Agent\AgentService;
use App\Service\Agent\Definition\AgentDefinition;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Message\MessageProcessor;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Research\UrlContentService;
use App\Service\Security\SsrfGuard;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A widget visitor has no account, yet the visitor's message carries the
 * account of the widget's owner. A widget turn therefore never reaches a
 * connection of the owner: no page of it is read, no tool of it is listed or
 * called, whatever the widget answers with and whatever the visitor writes.
 * A link the visitor pastes is read like any public page.
 *
 * The widget endpoint, the turn and the link readers are the real ones. The
 * MCP client is a stand-in that records every request to a connection, and
 * the public page reader fetches through a stand-in that records the address
 * and answers with a sign-in page, so no request leaves the test.
 */
final class WidgetTurnOwnerConnectionsTest extends WebTestCase
{
    private const PAGE = 'https://acme.atlassian.net/wiki/spaces/OPS/pages/424242/Runbook';
    private const LINK = 'What does '.self::PAGE.' say?';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    /** @var \ArrayObject<int, string> every request to a connection: method, then tool */
    private \ArrayObject $connection;

    /** @var \ArrayObject<int, string> every address the public page reader fetched */
    private \ArrayObject $publicReads;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = new \ArrayObject();
        $this->publicReads = new \ArrayObject();
        static::getContainer()->set(McpClient::class, $this->recordingConnection());
        static::getContainer()->set(UrlContentService::class, $this->recordingPublicReader());
    }

    /**
     * What the widget answers with: standard routing (an empty topic, so the
     * sorter picks the catch-all topic, which ships with "MCP data sources"
     * on), a prompt of the owner with MCP data sources on, or a published
     * assistant that may use the connection.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function setups(): iterable
    {
        yield 'standard routing' => ['standard'];
        yield 'own prompt with MCP data sources' => ['prompt'];
        yield 'assistant with the connection' => ['assistant'];
    }

    #[DataProvider('setups')]
    public function testAPastedLinkInAWidgetIsReadAsAPublicPage(string $answersWith): void
    {
        [, $widget] = $this->arrange($answersWith);

        $this->visitorWrites($widget, self::LINK);

        self::assertSame([], $this->connection->getArrayCopy(), 'a widget turn reached a connection of the owner');
        self::assertNotSame([], array_filter($this->publicReads->getArrayCopy(), static fn (string $url): bool => str_starts_with($url, 'https://acme.atlassian.net/')), 'the visitor\'s link was not read as a public page');
    }

    /**
     * Pins the planner's rule: a widget never plans, so naming a connected
     * system does not start a step that looks it up.
     */
    public function testAWidgetTurnThatNamesAConnectedSystemDoesNotReachIt(): void
    {
        [, $widget] = $this->arrange('standard');

        $this->visitorWrites($widget, 'What is the status of our open issues in Jira and Confluence?');

        self::assertSame([], $this->connection->getArrayCopy(), 'a widget turn reached a connection of the owner');
    }

    /**
     * The same setup and link in a turn of the owner's own: the page is read
     * through the connection. Without this, the widget cases above would also
     * pass when the setup could not reach the connection at all.
     */
    #[DataProvider('setups')]
    public function testTheOwnersOwnTurnReadsThePageThroughTheConnection(string $answersWith): void
    {
        [$owner, , $options] = $this->arrange($answersWith);

        $chat = (new Chat())->setUserId((int) $owner->getId())->setTitle('Runbook')->setSource('web');
        $this->em->persist($chat);
        $message = (new Message())
            ->setUserId((int) $owner->getId())
            ->setChat($chat)
            ->setText(self::LINK)
            ->setDirection('IN')
            ->setStatus('processing')
            ->setTrackingId(time())
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setProviderIndex('test');
        $this->em->persist($message);
        $this->em->flush();

        $result = static::getContainer()->get(MessageProcessor::class)->processStream($message, static function (): void {
        }, null, $options);

        self::assertTrue($result['success'] ?? false, (string) ($result['error'] ?? ''));
        self::assertContains('callTool getConfluencePage', $this->connection->getArrayCopy());
    }

    /**
     * The owner with an Atlassian connection, a widget answering as the setup
     * says, and the options of a turn of the owner's own with that setup.
     *
     * @return array{0: User, 1: Widget, 2: array<string, mixed>}
     */
    private function arrange(string $answersWith): array
    {
        $owner = $this->owner();
        $server = $this->atlassian($owner);
        if ('standard' === $answersWith) {
            return [$owner, $this->widget($owner, ''), []];
        }
        if ('prompt' === $answersWith) {
            $topic = $this->topicWithMcp($owner);

            return [$owner, $this->widget($owner, $topic), ['fixed_task_prompt' => $topic]];
        }

        $widget = $this->widget($owner, 'tools:widget-default');
        $agentId = $this->assistantWith($owner, $server);
        $widget->setAgentId($agentId);
        $this->em->flush();

        return [$owner, $widget, ['agentId' => $agentId]];
    }

    private function visitorWrites(Widget $widget, string $text): void
    {
        $this->client->request('POST', '/api/v1/widget/'.$widget->getWidgetId().'/message', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'sessionId' => 'sess_owner_conn_'.bin2hex(random_bytes(4)),
            'text' => $text,
        ]));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"complete"', (string) $this->client->getInternalResponse()->getContent(), 'the visitor got an answer');
    }

    private function recordingConnection(): McpClient
    {
        /** @var \ArrayObject<int, string> $requests */
        $requests = $this->connection;
        $mcp = $this->createStub(McpClient::class);
        $mcp->method('listTools')->willReturnCallback(static function () use ($requests): array {
            $requests[] = 'listTools';

            return [[
                'name' => 'getConfluencePage',
                'description' => 'Reads a page',
                'inputSchema' => ['type' => 'object', 'properties' => ['cloudId' => ['type' => 'string'], 'pageId' => ['type' => 'string']]],
                'annotations' => ['readOnlyHint' => true],
            ]];
        });
        $mcp->method('callTool')->willReturnCallback(static function (McpServerConfig $server, string $tool) use ($requests): array {
            $requests[] = 'callTool '.$tool;

            return ['content' => [['type' => 'text', 'text' => 'Internal runbook.']], 'isError' => false];
        });
        $mcp->method('listResources')->willReturnCallback(static function () use ($requests): array {
            $requests[] = 'listResources';

            return [];
        });
        $mcp->method('readResource')->willReturnCallback(static function () use ($requests): array {
            $requests[] = 'readResource';

            return [];
        });

        return $mcp;
    }

    /** The public page reader, fetching through a stand-in: a sign-in page for every address. */
    private function recordingPublicReader(): UrlContentService
    {
        /** @var \ArrayObject<int, string> $reads */
        $reads = $this->publicReads;
        $http = new MockHttpClient(static function (string $method, string $url) use ($reads): MockResponse {
            $reads[] = $url;

            return new MockResponse('<html><head><title>Log in</title></head><body>Log in to continue.</body></html>', [
                'http_code' => 200,
                'response_headers' => ['content-type' => 'text/html'],
            ]);
        });

        return new UrlContentService($http, $this->createStub(SsrfGuard::class), new NullLogger());
    }

    private function owner(): User
    {
        $owner = (new User())
            ->setMail('widget-conn-'.bin2hex(random_bytes(3)).'@example.org')
            ->setType('WEB')
            ->setProviderId('local')
            ->setUserLevel('PRO');
        $owner->setCreated(date('YmdHis'));
        $owner->setEmailVerified(true);
        $this->em->persist($owner);
        $this->em->flush();
        $config = static::getContainer()->get(ConfigRepository::class);
        $ownerId = (int) $owner->getId();
        $config->setValue($ownerId, McpClientConfig::CONFIG_GROUP, McpClientConfig::KEY_CLIENT_ENABLED, '1');
        $config->setValue($ownerId, MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, '1');
        $config->setValue($ownerId, MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, '1');

        return $owner;
    }

    private function atlassian(User $owner): McpServerConfig
    {
        $server = (new McpServerConfig())->setUserId((int) $owner->getId())->setName('Atlassian')->setUrl('https://mcp.atlassian.com/v1/mcp')->setEnabled(true);
        $this->em->persist($server);
        $this->em->flush();

        return $server;
    }

    /** A topic of the owner with "MCP data sources" on. */
    private function topicWithMcp(User $owner): string
    {
        $prompt = new Prompt();
        $prompt->setOwnerId((int) $owner->getId());
        $prompt->setLanguage('en');
        $prompt->setTopic('support-'.bin2hex(random_bytes(4)));
        $prompt->setShortDescription('Support');
        $prompt->setPrompt('You answer questions about our product.');
        $this->em->persist($prompt);
        $this->em->flush();
        $meta = new PromptMeta();
        $meta->setPrompt($prompt);
        $meta->setMetaKey('tool_mcp');
        $meta->setMetaValue('1');
        $this->em->persist($meta);
        $this->em->flush();

        return $prompt->getTopic();
    }

    private function widget(User $owner, string $topic): Widget
    {
        $widget = new Widget();
        $widget->setOwnerId((int) $owner->getId());
        $widget->setOwner($owner);
        $widget->setWidgetId('wdg_conn_'.bin2hex(random_bytes(6)));
        $widget->setTaskPromptTopic($topic);
        $widget->setName('Support');
        $widget->setStatus('active');
        $widget->setConfig([]);
        $this->em->persist($widget);
        $this->em->flush();

        return $widget;
    }

    /** A published assistant of the owner that may use the connection; its id. */
    private function assistantWith(User $owner, McpServerConfig $server): int
    {
        static::getContainer()->get(ConfigRepository::class)->setValue((int) $owner->getId(), AgentConfig::CONFIG_GROUP, AgentConfig::KEY_ENABLED, '1');
        $draft = AgentDefinition::defaults()->toArray();
        $draft['tools']['mcpServers'] = [(int) $server->getId()];
        $agent = static::getContainer()->get(AgentService::class)->create($owner, 'Support assistant', null, $draft);
        static::getContainer()->get(AgentPublisher::class)->publish($agent, $owner, 'First version');

        return (int) $agent->getId();
    }
}
