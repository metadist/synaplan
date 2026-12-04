<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Service\Mcp\Permissions\McpToolPermissions;
use App\Service\Tool\Policy\PolicyOutcome;
use Psr\Log\LoggerInterface;

/**
 * The `space` of a read from an OpenCloud MCP server.
 *
 * Its tools take a space by its name or id "as list_spaces gives it", and the
 * planner cannot know those names. It leaves the space out, or writes a folder
 * of the person's own space as the space ("Projects" for
 * Projects/Apollo/budget.csv), and the server refuses the call. So, for a
 * server that offers `list_spaces`:
 *
 * - an id passes unchanged;
 * - a space's name in other letter case gets its exact name;
 * - a required space that is missing is the person's personal space;
 * - a name no space has is a folder of the personal space: it goes in front of
 *   the path, or the longer path the message names when that ends with both;
 *   for a tool without a path, an optional space is left out (all spaces).
 *
 * Reads only: a write keeps the arguments it was approved with. The lookup
 * itself runs only when it needs no approval: `list_spaces` must be declared
 * read-only and its policy on the connection must be auto. Otherwise the
 * arguments stay as the planner wrote them.
 */
final readonly class OpenCloudSpaceArguments
{
    public const SPACES_TOOL = 'list_spaces';

    private const SPACE = 'space';
    private const PATH = 'path';
    private const PERSONAL = 'personal';

    /** A space id joins two ids with `$`; no space name the planner writes has one. */
    private const ID_SEPARATOR = '$';

    public function __construct(
        private McpClient $client,
        private McpToolRegistry $registry,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array{name: string, inputSchema: array<string, mixed>} $tool
     * @param array<string, mixed>                                   $arguments
     *
     * @return array<string, mixed>
     */
    public function complete(McpServerConfig $server, array $tool, array $arguments, string $sourceText): array
    {
        $properties = is_array($tool['inputSchema']['properties'] ?? null) ? $tool['inputSchema']['properties'] : [];
        $required = is_array($tool['inputSchema']['required'] ?? null) && in_array(self::SPACE, $tool['inputSchema']['required'], true);
        $given = is_string($arguments[self::SPACE] ?? null) ? trim($arguments[self::SPACE]) : '';
        if (!isset($properties[self::SPACE]) || str_contains($given, self::ID_SEPARATOR) || ('' === $given && !$required)) {
            return $arguments;
        }
        if (!$this->offersSpaces($server)) {
            return $arguments;
        }
        $spaces = $this->spaces($server);
        foreach ($spaces as $space) {
            if ('' !== $given && 0 === strcasecmp($space['name'], $given)) {
                $arguments[self::SPACE] = $space['name'];

                return $arguments;
            }
        }
        $personal = self::personal($spaces);
        if (null === $personal) {
            return $arguments;
        }

        if ('' !== $given && isset($properties[self::PATH])) {
            $path = is_string($arguments[self::PATH] ?? null) ? $arguments[self::PATH] : '';
            $arguments[self::PATH] = self::folderPath($given, $path, $sourceText);
        } elseif ('' !== $given && !$required) {
            unset($arguments[self::SPACE]);
            $this->logged($server, $tool['name'], 'unknown space left out');

            return $arguments;
        }
        $arguments[self::SPACE] = $personal;
        $this->logged($server, $tool['name'], '' === $given ? 'personal space filled' : 'unknown space read as a folder');

        return $arguments;
    }

    /**
     * What the planner reads under a server that offers `list_spaces`, or ''
     * for any other server.
     *
     * @param list<array{name: string, inputSchema?: array<string, mixed>}> $tools
     */
    public static function plannerHint(array $tools): string
    {
        $names = array_column($tools, 'name');
        $spaced = array_filter($tools, static fn (array $tool): bool => is_array($tool['inputSchema']['properties'][self::SPACE] ?? null));
        if (!in_array(self::SPACES_TOOL, $names, true) || [] === $spaced) {
            return '';
        }
        $hint = '(space: leave it out for the person\'s own files, their personal space is filled in; a folder goes in path, never in space)';
        if (in_array('search', $names, true) && in_array('read_file', $names, true)) {
            $hint .= "\n(search returns excerpts: to answer from a file's content, add another mcp_fetch node after it with params.tool \"read_file\" and inputs.arguments {\"space\": \"\$nX.space\", \"path\": \"\$nX.path\"}, nX being the search node)";
        }

        return $hint;
    }

    /**
     * The server lists its spaces, and listing them needs no approval.
     */
    private function offersSpaces(McpServerConfig $server): bool
    {
        try {
            $tools = $this->registry->toolsFor($server);
        } catch (\Throwable) {
            return false;
        }

        foreach ($tools as $tool) {
            if (self::SPACES_TOOL === $tool['name']) {
                return McpToolAnnotations::onlyReads($tool['annotations'])
                    && PolicyOutcome::Auto === (new McpToolPermissions())->outcomeForTool($server, $tool);
            }
        }

        return false;
    }

    /**
     * @return list<array{name: string, type: string}>
     */
    private function spaces(McpServerConfig $server): array
    {
        try {
            $result = $this->client->callTool($server, self::SPACES_TOOL, []);
        } catch (McpClientException $e) {
            $this->logger->warning('OpenCloudSpaceArguments: spaces not listed', [
                'server_id' => $server->getId(),
                'error' => $e->getMessage(),
            ]);

            return [];
        }
        $listed = $result['structuredContent']['spaces'] ?? null;
        if ($result['isError'] || !is_array($listed)) {
            return [];
        }
        $spaces = [];
        foreach ($listed as $space) {
            if (is_array($space) && is_string($space['name'] ?? null) && '' !== trim($space['name'])) {
                $spaces[] = ['name' => trim($space['name']), 'type' => is_string($space['type'] ?? null) ? $space['type'] : ''];
            }
        }

        return $spaces;
    }

    /**
     * The one personal space's name; null when there is none or several.
     *
     * @param list<array{name: string, type: string}> $spaces
     */
    private static function personal(array $spaces): ?string
    {
        $personal = array_values(array_filter($spaces, static fn (array $space): bool => self::PERSONAL === $space['type']));

        return 1 === count($personal) ? $personal[0]['name'] : null;
    }

    /**
     * $folder in front of $path, or the longest path in the message that ends
     * with both: "Apollo" + "budget.csv" in a message naming
     * Projects/Apollo/budget.csv is that path.
     */
    private static function folderPath(string $folder, string $path, string $sourceText): string
    {
        $joined = trim(trim($folder, '/').'/'.trim($path, '/'), '/');
        $found = $joined;
        foreach (preg_split('/[\s"\'<>()\[\]]+/u', $sourceText) ?: [] as $token) {
            $candidate = trim(rtrim($token, '.,;:!?'), '/');
            if (strlen($candidate) > strlen($found) && str_ends_with($candidate, '/'.$joined)) {
                $found = $candidate;
            }
        }

        return $found;
    }

    private function logged(McpServerConfig $server, string $tool, string $change): void
    {
        $this->logger->info('OpenCloudSpaceArguments: '.$change, [
            'server_id' => $server->getId(),
            'tool' => $tool,
        ]);
    }
}
