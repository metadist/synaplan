<?php

declare(strict_types=1);

namespace App\Model\Mcp;

/**
 * Who asks an MCP server for its tools or calls one, as far as views
 * (MCP Apps) go. Only the chat can show a view. The Messages and OpenAI
 * gateways, saved tasks, workers and the hub keep the text answer.
 */
enum McpViewChannel: string
{
    case Chat = 'chat';
    case Text = 'text';

    public function rendersViews(): bool
    {
        return self::Chat === $this;
    }
}
