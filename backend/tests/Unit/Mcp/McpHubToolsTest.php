<?php

declare(strict_types=1);

namespace App\Tests\Unit\Mcp;

use App\Entity\ApiKey;
use App\Entity\Approval;
use App\Entity\User;
use App\Mcp\McpHubTools;
use App\Security\ApiKeyScope;
use App\Service\Hub\HubAccess;
use App\Service\Hub\HubAccessResolver;
use App\Service\Hub\HubCallResult;
use App\Service\Hub\HubCallService;
use App\Service\Hub\HubCatalog;
use App\Service\Hub\HubServiceRef;
use App\Service\Hub\HubSharing;
use App\Service\Hub\HubTool;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\RequestContext;
use Mcp\Server\Server;
use Mcp\Server\Session\SessionInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class McpHubToolsTest extends TestCase
{
    public function testEverySharedToolBecomesAnMcpToolWithTheServicesSchemaAndHints(): void
    {
        $tools = $this->registered([
            $this->tool('mcp__95__search', ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]], ['readOnlyHint' => true, 'openWorldHint' => false]),
            $this->tool('mcp__95__create', ['properties' => ['title' => ['type' => 'string']]], ['destructiveHint' => false], 'approve'),
        ]);

        self::assertSame(['mcp__95__search', 'mcp__95__create'], array_column($tools, 'name'));
        self::assertSame(['type' => 'object', 'properties' => ['query' => ['type' => 'string']]], $tools[0]['inputSchema']);
        self::assertSame(['properties' => ['title' => ['type' => 'string']], 'type' => 'object'], $tools[1]['inputSchema'], 'a schema without its type gets it');
        self::assertInstanceOf(ToolAnnotations::class, $tools[0]['annotations']);
        self::assertSame([true, null, false], [$tools[0]['annotations']->readOnlyHint, $tools[0]['annotations']->destructiveHint, $tools[0]['annotations']->openWorldHint]);
        self::assertStringStartsWith('[Jira through Synaplan] Does it.', (string) $tools[0]['description']);
        self::assertStringContainsString('waits for the person\'s approval', (string) $tools[1]['description']);
    }

    public function testASessionCarriesWhatTheRequestsKeyReachesAndRegistersItsTools(): void
    {
        $key = new ApiKey();
        $key->setScopes([ApiKeyScope::HUB_READ]);
        (new \ReflectionProperty($key, 'id'))->setValue($key, 12);
        $request = new Request();
        $request->attributes->set('api_key', $key);
        $catalog = $this->createMock(HubCatalog::class);
        $catalog->expects(self::once())->method('toolsFor')
            ->with(self::isInstanceOf(User::class), self::callback(static fn (HubAccess $access): bool => $access->read && !$access->write && HubAccess::VIA_MCP === $access->via))
            ->willReturn([$this->tool('mcp__95__search', ['type' => 'object'], [])]);

        $session = $this->hubTools($catalog)->sessionFor($request);
        $builder = Server::builder();
        $session->register($builder, new User());

        self::assertSame([true, false, true, 'api_key:12'], [$session->access->read, $session->access->write, $session->access->onlyHub, $session->access->client]);
        /** @var list<array{name: string}> $tools */
        $tools = (new \ReflectionProperty(Builder::class, 'tools'))->getValue($builder);
        self::assertSame(['mcp__95__search'], array_column($tools, 'name'));
    }

    public function testARequestBeyondTheDiscoveryLimitAsksNoService(): void
    {
        $catalog = $this->createMock(HubCatalog::class);
        $catalog->expects(self::once())->method('toolsFor')->willReturn([$this->tool('mcp__95__search', ['type' => 'object'], [])]);
        $tools = $this->hubTools($catalog, discoveries: 1);
        $access = new HubAccess(true, true, HubAccess::VIA_MCP, 'api_key:1');

        $first = Server::builder();
        $tools->register($first, new User(), $access);
        $second = Server::builder();
        $tools->register($second, new User(), $access);

        $registered = static fn (Builder $builder): int => count((array) (new \ReflectionProperty(Builder::class, 'tools'))->getValue($builder));
        self::assertSame([1, 0], [$registered($first), $registered($second)]);
    }

    public function testASchemaTheSdkWouldRefuseIsReplacedByAnOpenOne(): void
    {
        $tools = $this->registered([$this->tool('mcp__95__odd', ['type' => 'array', 'items' => ['type' => 'string']], [])]);

        self::assertSame(['type' => 'object'], $tools[0]['inputSchema']);
    }

    public function testACallRelaysTheServicesAnswerAsItCame(): void
    {
        $answer = new HubCallResult(HubCallResult::DONE, 'mcp__95__search', 'Found 2', [['type' => 'text', 'text' => 'Found 2']], ['hits' => 2], false);
        $result = $this->relay($answer, ['query' => 'invoice']);

        self::assertFalse($result->isError);
        self::assertSame('Found 2', $result->content[0] instanceof TextContent ? $result->content[0]->text : null);
        self::assertSame(['hits' => 2], $result->structuredContent);
    }

    public function testAWaitingOrRefusedCallIsAToolErrorTheModelCanRead(): void
    {
        $approval = new Approval(7, 'hub:x', 'mcp:95:search', 'read', time() + 60);
        $waiting = $this->relay(new HubCallResult(HubCallResult::APPROVAL_REQUIRED, 'mcp__95__search', 'This call needs the approval of the person in Synaplan.', approval: $approval), []);
        $odd = $this->relay(new HubCallResult(HubCallResult::DONE, 'mcp__95__search', 'plain', [['type' => 'video', 'url' => 'x']]), []);

        self::assertTrue($waiting->isError);
        self::assertSame('This call needs the approval of the person in Synaplan.', $waiting->content[0] instanceof TextContent ? $waiting->content[0]->text : null);
        self::assertFalse($odd->isError);
        self::assertSame('plain', $odd->content[0] instanceof TextContent ? $odd->content[0]->text : null, 'a block the SDK cannot read arrives as text');
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function relay(HubCallResult $answer, array $arguments): CallToolResult
    {
        $calls = $this->createMock(HubCallService::class);
        $calls->expects(self::once())->method('call')->with(self::isInstanceOf(User::class), self::isInstanceOf(HubAccess::class), 'mcp__95__search', $arguments)->willReturn($answer);
        $tools = $this->registered([$this->tool('mcp__95__search', ['type' => 'object'], [])], $calls);
        $context = new RequestContext($this->createStub(SessionInterface::class), new CallToolRequest('mcp__95__search', $arguments));

        return ($tools[0]['handler'])($context);
    }

    /**
     * @param list<HubTool> $catalogTools
     *
     * @return list<array{handler: \Closure, name: string, title: string, description: string, annotations: ToolAnnotations, inputSchema: array<string, mixed>}>
     */
    private function registered(array $catalogTools, ?HubCallService $calls = null): array
    {
        $catalog = $this->createStub(HubCatalog::class);
        $catalog->method('toolsFor')->willReturn($catalogTools);
        $builder = Server::builder();
        $this->hubTools($catalog, $calls)->register($builder, new User(), new HubAccess(true, true, HubAccess::VIA_MCP, 'api_key:1'));

        /** @var list<array{handler: \Closure, name: string, title: string, description: string, annotations: ToolAnnotations, inputSchema: array<string, mixed>}> $tools */
        $tools = (new \ReflectionProperty(Builder::class, 'tools'))->getValue($builder);

        return $tools;
    }

    private function hubTools(HubCatalog $catalog, ?HubCallService $calls = null, int $discoveries = 100): McpHubTools
    {
        $limiter = new RateLimiterFactory(['id' => 'hub_discovery', 'policy' => 'sliding_window', 'limit' => $discoveries, 'interval' => '1 minute'], new InMemoryStorage());

        return new McpHubTools($catalog, $calls ?? $this->createStub(HubCallService::class), new HubAccessResolver(), $limiter, new NullLogger());
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $hints
     */
    private function tool(string $name, array $schema, array $hints, string $permission = 'auto'): HubTool
    {
        return new HubTool($name, 'Jira · '.$name, 'Does it.', $schema, SideEffect::Read, $permission, new HubServiceRef(HubSharing::KIND_MCP, 95, 'Jira'), $hints, new ToolDescriptor('mcp:95:x', 'x', '', [], SideEffect::Read, ToolSource::Mcp, 7));
    }
}
