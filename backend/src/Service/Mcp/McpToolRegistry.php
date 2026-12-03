<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Model\Mcp\McpToolUi;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\Notion\NotionSharing;
use App\Service\Mcp\Notion\NotionToolHints;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Cached per-server tool discovery for the outbound MCP client (plan 09
 * §3.2). Feeds two consumers:
 *   - the Settings UI ("browse this server's tools"), and
 *   - the planner's dynamic `mcp_fetch` sub-catalog (Sprint 6), which is
 *     rendered on EVERY planned turn — hence the short-TTL cache so plan
 *     latency never includes a live `tools/list` round-trip.
 *
 * Discovery failures degrade to an empty tool list (logged); the Settings
 * "test connection" path uses {@see refresh()} to surface the real error.
 *
 * A tool only its view may call (MCP Apps visibility without `model`) is in
 * no list a model reads; {@see allToolsFor()} still has it. A server may
 * describe its tools differently when told its views are shown, so that is
 * part of the cache key.
 *
 * @phpstan-type McpToolList list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>, ui?: array{resourceUri: string|null, visibility: list<string>}}>
 */
final readonly class McpToolRegistry
{
    /** Tool catalogs change rarely; five minutes keeps planning snappy. */
    private const CACHE_TTL_SECONDS = 300;

    public function __construct(
        private McpClient $client,
        private McpServerConfigRepository $servers,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private NotionToolHints $notionHints = new NotionToolHints(),
        private ?NotionSharing $notionSharing = null,
        private ?OidcCloudMcpServers $builtIn = null,
        private ?OidcCloudMcp $oidcCloud = null,
    ) {
    }

    /**
     * Gives a person signed in through the shared identity provider their
     * built-in server of the paired cloud before the servers are read. Does
     * nothing elsewhere and never throws.
     */
    public function ensureBuiltIn(int $userId): void
    {
        $this->builtIn?->ensureFor($userId);
    }

    /**
     * The organisation's shared Notion for a person without their own Notion
     * connection. Read-only: only `mcp_fetch` resolves it.
     *
     * @return list<array{server: McpServerConfig, tools: McpToolList}>
     */
    public function sharedCatalogFor(int $userId): array
    {
        $server = $this->sharedNotion($userId);

        return null === $server ? [] : [['server' => $server, 'tools' => $this->toolsFor($server)]];
    }

    public function sharedServer(int $serverId, int $userId): ?McpServerConfig
    {
        $server = $this->sharedNotion($userId);

        return null !== $server && $server->getId() === $serverId ? $server : null;
    }

    private function sharedNotion(int $userId): ?McpServerConfig
    {
        if (null === $this->notionSharing || $userId <= 0) {
            return null;
        }
        foreach ($this->servers->findEnabledByUser($userId) as $own) {
            if (NotionToolHints::isNotion($own->getUrl())) {
                return null;
            }
        }

        return $this->notionSharing->sharedServer($userId);
    }

    /**
     * Cached tools of one server a model may call. Never throws — planning
     * must not break on an unreachable server.
     *
     * @return McpToolList
     */
    public function toolsFor(McpServerConfig $server, bool $views = false): array
    {
        return self::forModel($this->allToolsFor($server, $views));
    }

    /**
     * Cached tools of one server, also those only its view calls: the tool
     * permissions page and the approval allowance. Never throws.
     *
     * @return McpToolList
     */
    public function allToolsFor(McpServerConfig $server, bool $views = false): array
    {
        try {
            $tools = $this->cache->get($this->cacheKey($server, $views), function (ItemInterface $item) use ($server, $views): array {
                $item->expiresAfter(self::CACHE_TTL_SECONDS);

                return $this->client->listTools($server, $views);
            });
        } catch (\Throwable $e) {
            $this->logger->warning('McpToolRegistry: tool discovery failed', [
                'server_id' => $server->getId(),
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        return $this->notionHints->apply($server, $this->toolList($tools));
    }

    /**
     * Live (uncached) discovery — Settings "test connection". Lets
     * {@see McpClientException} propagate so the UI can show the reason, and
     * primes the cache on success. Returns the tools a model may call.
     *
     * @return McpToolList
     */
    public function refresh(McpServerConfig $server, bool $views = false): array
    {
        $tools = $this->client->listTools($server, $views);

        $this->cache->delete($this->cacheKey($server, $views));
        $this->cache->get($this->cacheKey($server, $views), function (ItemInterface $item) use ($tools): array {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            return $tools;
        });

        return self::forModel($this->notionHints->apply($server, $tools));
    }

    /**
     * Tools of one server ONLY when discovery already ran and is still cached
     * — never a network round-trip. Null when nothing is cached (or the pool
     * cannot be inspected). For callers on the sorter's critical path that
     * may hint at tool names but must not pay for discovery.
     *
     * @return McpToolList|null
     */
    public function cachedToolsFor(McpServerConfig $server, bool $views = false): ?array
    {
        if (!$this->cache instanceof CacheItemPoolInterface) {
            return null;
        }

        try {
            $item = $this->cache->getItem($this->cacheKey($server, $views));
        } catch (\Throwable) {
            return null;
        }
        if (!$item->isHit()) {
            return null;
        }
        $tools = $item->get();

        return is_array($tools) ? self::forModel($this->notionHints->apply($server, $this->toolList($tools))) : null;
    }

    /**
     * Every enabled server of a user with its cached tools — the shape the
     * planner sub-catalog renders from. With $onlyServerIds, only those
     * servers are asked for their tools.
     *
     * @param list<int>|null $onlyServerIds
     *
     * @return list<array{server: McpServerConfig, tools: McpToolList}>
     */
    public function catalogForUser(int $userId, ?array $onlyServerIds = null): array
    {
        $servers = $this->availableServersFor($userId);
        if (null !== $onlyServerIds) {
            $servers = array_values(array_filter($servers, static fn (McpServerConfig $server): bool => \in_array((int) $server->getId(), $onlyServerIds, true)));
        }

        return array_map(fn (McpServerConfig $server): array => ['server' => $server, 'tools' => $this->toolsFor($server)], $servers);
    }

    /**
     * Every enabled server of a user that can be called in the running
     * request, without asking any of them for its tools.
     *
     * @return list<McpServerConfig>
     */
    public function availableServersFor(int $userId): array
    {
        $this->ensureBuiltIn($userId);

        $available = [];
        foreach ($this->servers->findEnabledByUser($userId) as $server) {
            // The built-in server exists only with its owner's sign-in in the
            // running request. A background run does not see it at all.
            if ($server->isOidc() && true !== $this->oidcCloud?->isUsable($server)) {
                continue;
            }
            $available[] = $server;
        }

        return $available;
    }

    /**
     * @return McpToolList
     */
    private function toolList(mixed $tools): array
    {
        if (!is_array($tools)) {
            return [];
        }

        $list = [];
        foreach ($tools as $tool) {
            if (!is_array($tool) || !is_string($tool['name'] ?? null)) {
                continue;
            }
            $entry = [
                'name' => $tool['name'],
                'description' => is_string($tool['description'] ?? null) ? $tool['description'] : '',
                'inputSchema' => is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [],
                'annotations' => is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [],
            ];
            $ui = McpToolUi::fromArray($tool['ui'] ?? null);
            if (null !== $ui) {
                $entry['ui'] = $ui->toArray();
            }
            $list[] = $entry;
        }

        return $list;
    }

    /**
     * @param McpToolList $tools
     *
     * @return McpToolList
     */
    private static function forModel(array $tools): array
    {
        return array_values(array_filter(
            $tools,
            static fn (array $tool): bool => McpToolUi::fromArray($tool['ui'] ?? null)?->forModel() ?? true,
        ));
    }

    private function cacheKey(McpServerConfig $server, bool $views): string
    {
        // The URL/auth revision is part of the key so editing a server never
        // serves the previous endpoint's cached tools, and so is whether the
        // server was told its views are shown.
        return sprintf('mcp_tools_%d_%s_%s', (int) $server->getId(), md5($server->getUrl().'|'.$server->getUpdated()), $views ? 'views' : 'text');
    }
}
