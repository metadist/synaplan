<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Execution;

use App\Entity\McpServerConfig;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\McpServerConfigRepository;
use App\Repository\UserRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpOAuthState;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\Notion\NotionSharing;
use App\Service\Security\EncryptionService;
use App\Service\Tool\Execution\McpToolExecutor;
use App\Service\Tool\Execution\ToolCaller;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\ToolSource;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TimeoutException;

final class McpToolExecutorTest extends TestCase
{
    use ToolExecutionExamples;

    public function testResumeNamesTheMissingServer(): void
    {
        $executor = new McpToolExecutor($this->createStub(McpClient::class), $this->servers(null));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Mcp, 'create_issue', ['serverId' => 4, 'tool' => 'create_issue']),
            $this->invocation(ToolChannel::RESUME, 'create_issue'),
        );

        self::assertTrue($result->isError);
        self::assertSame('MCP server 4 for tool create_issue is not available', $result->text);
    }

    public function testOtherChannelsShareTheShortUnavailableSentence(): void
    {
        $executor = new McpToolExecutor($this->createStub(McpClient::class), $this->servers(null));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Mcp, 'search', ['serverId' => 1, 'tool' => 'search']),
            $this->invocation(ToolChannel::MESSAGES, 'search'),
        );

        self::assertSame('MCP server is not available.', $result->text);
    }

    public function testOnlyAnApprovedCallMayDeleteContent(): void
    {
        $seen = [];
        $client = $this->createMock(McpClient::class);
        $client->method('callTool')->willReturnCallback(static function ($server, string $tool, array $args, bool $approved = false) use (&$seen): array {
            $seen[] = $approved;

            return ['content' => [], 'isError' => false];
        });
        $executor = new McpToolExecutor($client, $this->servers($this->server()));
        $descriptor = $this->descriptor(ToolSource::Mcp, 'update', ['serverId' => 1, 'tool' => 'update']);

        $executor->execute($descriptor, $this->invocation(ToolChannel::MESSAGES, 'update'));
        $executor->execute($descriptor, new ToolInvocation('update', [], new ToolCaller(7, ToolChannel::MESSAGES, approvalId: 5)));

        self::assertSame([false, true], $seen);
    }

    public function testATransportFailureKeepsTheClientMessage(): void
    {
        $client = $this->createMock(McpClient::class);
        $client->expects(self::once())->method('callTool')->willThrowException(new McpClientException('timed out', httpStatus: 504));
        $executor = new McpToolExecutor($client, $this->servers($this->server()));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Mcp, 'search', ['serverId' => 1, 'tool' => 'search']),
            $this->invocation(ToolChannel::MCP_FETCH, 'search'),
        );

        self::assertTrue($result->isError);
        self::assertSame('timed out', $result->text);
        self::assertSame(504, $result->details['httpStatus']);
        self::assertTrue($result->details['transport']);
        self::assertArrayNotHasKey('timedOut', $result->details, 'a status from the server is not our timeout');
    }

    public function testAClientTimeoutIsMarkedAsOne(): void
    {
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willThrowException(new McpClientException('MCP request failed: Idle timeout reached', 0, new TimeoutException('Idle timeout reached')));
        $result = (new McpToolExecutor($client, $this->servers($this->server())))->execute(
            $this->descriptor(ToolSource::Mcp, 'search', ['serverId' => 1, 'tool' => 'search']),
            $this->invocation(ToolChannel::HUB, 'search'),
        );

        self::assertTrue($result->isError);
        self::assertSame([true, true], [$result->details['transport'], $result->details['timedOut']]);
    }

    public function testArgumentsTheServerRefusedAreTheToolsErrorNotTheConnections(): void
    {
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willThrowException(new McpClientException('Invalid params: limit must be at most 100', rpcCode: McpClientException::INVALID_PARAMS));
        $executor = new McpToolExecutor($client, $this->servers($this->server()));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Mcp, 'search', ['serverId' => 1, 'tool' => 'search']),
            $this->invocation(ToolChannel::MCP_FETCH, 'search'),
        );

        self::assertTrue($result->isError);
        self::assertSame('Invalid params: limit must be at most 100', $result->text);
        self::assertTrue($result->details['toolError']);
        self::assertArrayNotHasKey('transport', $result->details);
    }

    public function testResumeTurnsAToolErrorIntoTheOldSentence(): void
    {
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturn(['content' => [['type' => 'text', 'text' => 'nope']], 'isError' => true]);
        $executor = new McpToolExecutor($client, $this->servers($this->server()));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Mcp, 'create_issue', ['serverId' => 1, 'tool' => 'create_issue']),
            $this->invocation(ToolChannel::RESUME, 'create_issue'),
        );

        self::assertSame('MCP tool create_issue reported an error: nope', $result->text);
    }

    public function testMessagesJoinTextBlocksTheWayTheGatewayDid(): void
    {
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturn([
            'content' => [
                ['type' => 'text', 'text' => 'one'],
                ['type' => 'text', 'text' => 'two'],
            ],
            'isError' => false,
        ]);
        $executor = new McpToolExecutor($client, $this->servers($this->server()));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Mcp, 'search', ['serverId' => 1, 'tool' => 'search']),
            $this->invocation(ToolChannel::MESSAGES, 'search'),
        );

        self::assertSame("one\n\ntwo", $result->text);
        self::assertSame('mcp:1:search', $result->details['ref']);
    }

    public function testTheResultMetaReachesTheDetailsAndNotTheText(): void
    {
        $meta = ['opencloud.eu/tools' => ['list_folder'], 'opencloud.eu/again' => ['name' => 'list_folder', 'arguments' => ['path' => '/secret-plan']]];
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturn([
            'content' => [['type' => 'text', 'text' => '3 items']],
            'isError' => false,
            'meta' => $meta,
        ]);
        $executor = new McpToolExecutor($client, $this->servers($this->server()));

        foreach ([ToolChannel::MESSAGES, ToolChannel::RESUME] as $channel) {
            $result = $executor->execute(
                $this->descriptor(ToolSource::Mcp, 'list_folder', ['serverId' => 1, 'tool' => 'list_folder']),
                $this->invocation($channel, 'list_folder'),
            );

            self::assertSame($meta, $result->details['meta'] ?? null);
            self::assertStringNotContainsString('opencloud.eu', $result->text);
            self::assertStringNotContainsString('secret-plan', $result->text);
            self::assertStringNotContainsString('secret-plan', (string) $result->details['summary']);
        }
    }

    public function testAnErrorResultKeepsItsMetaOnEveryChannel(): void
    {
        $meta = ['opencloud.eu/again' => ['name' => 'list_folder', 'arguments' => ['path' => '/secret-plan']]];
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturn([
            'content' => [['type' => 'text', 'text' => 'no such folder']],
            'isError' => true,
            'meta' => $meta,
        ]);
        $executor = new McpToolExecutor($client, $this->servers($this->server()));

        foreach ([ToolChannel::RESUME, ToolChannel::MESSAGES] as $channel) {
            $result = $executor->execute(
                $this->descriptor(ToolSource::Mcp, 'list_folder', ['serverId' => 1, 'tool' => 'list_folder']),
                $this->invocation($channel, 'list_folder'),
            );

            self::assertTrue($result->isError);
            self::assertSame($meta, $result->details['meta'] ?? null, $channel);
            self::assertStringNotContainsString('secret-plan', $result->text);
        }
    }

    public function testAReadOnlyFetchUsesTheSharedNotionConnection(): void
    {
        $shared = $this->sharedNotion();
        $client = $this->createMock(McpClient::class);
        $client->expects(self::once())->method('callTool')->with($shared, 'notion-fetch', [])->willReturn([
            'content' => [['type' => 'text', 'text' => 'page']],
            'isError' => false,
        ]);
        $executor = new McpToolExecutor($client, $this->servers(null), $this->catalog($shared));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Mcp, 'notion-fetch', ['serverId' => 12, 'tool' => 'notion-fetch']),
            $this->invocation(ToolChannel::MCP_FETCH, 'notion-fetch'),
        );

        self::assertSame('page', $result->text);
        self::assertFalse($result->isError);
    }

    public function testAWriteChannelDoesNotUseTheSharedNotionConnection(): void
    {
        $client = $this->createMock(McpClient::class);
        $client->expects(self::never())->method('callTool');
        $executor = new McpToolExecutor($client, $this->servers(null), $this->catalog($this->sharedNotion()));
        $result = $executor->execute(
            $this->descriptor(ToolSource::Mcp, 'notion-update-page', ['serverId' => 12, 'tool' => 'notion-update-page']),
            $this->invocation(ToolChannel::MCP_ACTION, 'notion-update-page'),
        );

        self::assertSame('MCP server is not available.', $result->text);
        self::assertTrue($result->isError);
    }

    private function servers(?McpServerConfig $server): McpServerConfigRepository
    {
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturn($server);

        return $servers;
    }

    private function server(): McpServerConfig
    {
        $server = $this->createStub(McpServerConfig::class);
        $server->method('isEnabled')->willReturn(true);

        return $server;
    }

    private function catalog(McpServerConfig $shared): McpToolRegistry
    {
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findEnabledByUser')->willReturn([]);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn('12');
        $sharingServers = $this->createStub(McpServerConfigRepository::class);
        $sharingServers->method('find')->willReturn($shared);
        $owner = $this->createStub(User::class);
        $owner->method('isAdmin')->willReturn(true);
        $owner->method('getId')->willReturn(4);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($owner);

        return new McpToolRegistry(
            $this->createStub(McpClient::class),
            $servers,
            new ArrayAdapter(),
            new NullLogger(),
            notionSharing: new NotionSharing($config, $sharingServers, $users, new EncryptionService('test-secret', new NullLogger())),
        );
    }

    private function sharedNotion(): McpServerConfig
    {
        $server = $this->createStub(McpServerConfig::class);
        $server->method('getId')->willReturn(12);
        $server->method('getUserId')->willReturn(4);
        $server->method('isEnabled')->willReturn(true);
        $server->method('isOAuth')->willReturn(true);
        $server->method('getUrl')->willReturn('https://mcp.notion.com/mcp');
        $server->method('getDecryptedOAuthState')->willReturn(new McpOAuthState(
            status: McpOAuthState::STATUS_CONNECTED,
            accessToken: 'at',
        ));

        return $server;
    }
}
