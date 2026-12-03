<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\User;
use App\Service\Hub\HubAccess;
use App\Service\Hub\HubAccessResolver;
use App\Service\Hub\HubCallResult;
use App\Service\Hub\HubCallService;
use App\Service\Hub\HubCatalog;
use App\Service\Hub\HubTool;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\RequestContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The hub on Synaplan's MCP server: every tool a client may call through
 * the hub ({@see HubCatalog}) as a native MCP tool, with the service's own
 * schema and hints. A call is relayed by {@see HubCallService} and answers
 * with the service's result as it came.
 *
 * The schemas come from other servers. One the SDK would refuse is replaced
 * by an open object schema, so a single odd server cannot take the whole
 * endpoint down for the person.
 */
final readonly class McpHubTools
{
    private const OPEN_SCHEMA = ['type' => 'object'];

    public function __construct(
        private HubCatalog $catalog,
        private HubCallService $calls,
        private HubAccessResolver $access,
        private RateLimiterFactoryInterface $hubDiscoveryLimiter,
        private LoggerInterface $logger,
    ) {
    }

    public function sessionFor(Request $request): McpHubSession
    {
        return new McpHubSession($this->access->resolve($request, HubAccess::VIA_MCP), $this);
    }

    public function register(Builder $builder, User $user, HubAccess $access): void
    {
        // Every MCP request builds the catalog, and the catalog asks the shared connections.
        if (!$this->hubDiscoveryLimiter->create('user:'.(int) $user->getId())->consume()->isAccepted()) {
            $this->logger->warning('McpHubTools: hub tools left out, too many requests', ['user_id' => $user->getId(), 'client' => $access->client]);

            return;
        }
        foreach ($this->catalog->toolsFor($user, $access) as $tool) {
            $builder->addTool(
                fn (RequestContext $context): CallToolResult => $this->relay($user, $access, $tool->name, $context),
                $tool->name,
                $tool->title,
                self::description($tool),
                self::annotations($tool),
                $this->inputSchema($tool),
            );
        }
    }

    private function relay(User $user, HubAccess $access, string $name, RequestContext $context): CallToolResult
    {
        $request = $context->getRequest();
        $arguments = [];
        foreach ($request instanceof CallToolRequest ? $request->arguments : [] as $key => $value) {
            $arguments[(string) $key] = $value;
        }
        $result = $this->calls->call($user, $access, $name, $arguments);
        if (HubCallResult::DONE !== $result->status) {
            return CallToolResult::error([new TextContent($result->text)]);
        }

        try {
            return CallToolResult::fromArray([
                'content' => [] === $result->content ? [['type' => 'text', 'text' => $result->text]] : $result->content,
                'isError' => $result->isError,
            ] + (null === $result->structured ? [] : ['structuredContent' => $result->structured]));
        } catch (\Throwable $e) {
            // A content block this SDK cannot read reaches the client as text.
            $this->logger->info('McpHubTools: content passed on as text', ['tool' => $name, 'error' => $e->getMessage()]);

            return new CallToolResult([new TextContent($result->text)], $result->isError);
        }
    }

    private static function description(HubTool $tool): string
    {
        $note = 'approve' === $tool->permission ? ' Every call waits for the person\'s approval in Synaplan; call again with the same arguments once it is approved.' : '';

        return '['.$tool->service->name.' through Synaplan] '.trim($tool->description).$note;
    }

    private static function annotations(HubTool $tool): ToolAnnotations
    {
        $hint = static fn (string $key): ?bool => is_bool($tool->annotations[$key] ?? null) ? $tool->annotations[$key] : null;

        return new ToolAnnotations($tool->title, $hint('readOnlyHint'), $hint('destructiveHint'), $hint('idempotentHint'), $hint('openWorldHint'));
    }

    /**
     * @return array<string, mixed>
     */
    private function inputSchema(HubTool $tool): array
    {
        $schema = $tool->inputSchema;
        $schema['type'] ??= 'object';
        try {
            new Tool($tool->name, $tool->title, $schema, null, null);

            return $schema;
        } catch (\Throwable $e) {
            $this->logger->warning('McpHubTools: schema of a shared tool replaced by an open one', ['tool' => $tool->name, 'error' => $e->getMessage()]);

            return self::OPEN_SCHEMA;
        }
    }
}
