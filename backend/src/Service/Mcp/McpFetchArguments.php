<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Service\Mcp\Notion\NotionFetchArguments;

/**
 * What a read needs that the planner cannot know: the Atlassian site of a
 * Jira or Confluence call, and one Notion page id where the plan pasted a
 * whole search result. Other servers' arguments pass through unchanged.
 */
final readonly class McpFetchArguments
{
    public function __construct(
        private AtlassianToolArguments $atlassian,
        private NotionFetchArguments $notion,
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
        return $this->notion->complete(
            $server,
            $tool,
            $this->atlassian->complete($server, $tool, $arguments, $sourceText),
            $sourceText,
        );
    }

    /** What the planner reads after the tool's name, for tools whose arguments it often gets wrong. */
    public function argumentHint(string $serverUrl, string $toolName): string
    {
        return $this->notion->argumentHint($serverUrl, $toolName);
    }
}
