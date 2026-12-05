<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Service\Mcp\Notion\NotionFetchArguments;

/**
 * What a read needs that the planner cannot know: the Atlassian site of a
 * Jira or Confluence call, one Notion page id where the plan pasted a whole
 * search result, and the OpenCloud space of a file. Other servers' arguments
 * pass through unchanged.
 */
final readonly class McpFetchArguments
{
    public function __construct(
        private AtlassianToolArguments $atlassian,
        private NotionFetchArguments $notion,
        private ?OpenCloudSpaceArguments $openCloud = null,
    ) {
    }

    /**
     * @param array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>} $tool
     * @param array<string, mixed>                                                                                           $arguments
     *
     * @return array<string, mixed>
     */
    public function complete(McpServerConfig $server, array $tool, array $arguments, string $sourceText): array
    {
        $arguments = $this->notion->complete(
            $server,
            $tool,
            $this->atlassian->complete($server, $tool, $arguments, $sourceText),
            $sourceText,
        );

        return null === $this->openCloud ? $arguments : $this->openCloud->complete($server, $tool, $arguments, $sourceText);
    }

    /**
     * What the planner reads under a server's tools, one line each.
     *
     * @param list<array{name: string, inputSchema?: array<string, mixed>}> $tools
     *
     * @return list<string>
     */
    public function serverHints(array $tools): array
    {
        $hint = OpenCloudSpaceArguments::plannerHint($tools);

        return '' === $hint ? [] : explode("\n", $hint);
    }

    /** What the planner reads after the tool's name, for tools whose arguments it often gets wrong. */
    public function argumentHint(string $serverUrl, string $toolName): string
    {
        return $this->notion->argumentHint($serverUrl, $toolName);
    }
}
