<?php

declare(strict_types=1);

namespace App\Service\Tool\Execution;

use App\Entity\McpServerConfig;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;

/**
 * One outbound MCP tool call. The result text matches the caller that
 * used to format it; fetch and action runners still wrap transport
 * failures in their own sentence.
 */
final readonly class McpToolExecutor implements ToolExecutorInterface
{
    public function __construct(
        private McpClient $client,
        private McpServerConfigRepository $servers,
        private ?McpToolRegistry $catalog = null,
    ) {
    }

    public function supports(ToolDescriptor $tool): bool
    {
        return ToolSource::Mcp === $tool->source;
    }

    public function execute(ToolDescriptor $tool, ToolInvocation $invocation): ToolExecution
    {
        $serverId = (int) ($tool->meta['serverId'] ?? 0);
        $mcpTool = is_string($tool->meta['tool'] ?? null) ? $tool->meta['tool'] : '';
        $userId = (int) ($invocation->caller->userId ?? 0);
        $server = $this->serverFor($invocation, $serverId, $userId);
        if (null === $server || '' === $mcpTool) {
            return $this->unavailable($invocation, $serverId, $mcpTool);
        }

        try {
            $call = $this->client->callTool(
                $server,
                $mcpTool,
                $invocation->arguments,
                $this->approvedByPerson($invocation),
            );
        } catch (McpClientException $e) {
            if (!$e->refusedArguments()) {
                return new ToolExecution($e->getMessage(), true, 'mcp', $tool->sideEffect->value, details: [
                    'transport' => true,
                    'httpStatus' => $e->httpStatus,
                    'content' => [],
                ] + ($e->getPrevious() instanceof TimeoutExceptionInterface ? ['timedOut' => true] : []));
            }
            // Servers built before MCP 2025-11-25 refuse arguments as a
            // protocol error; to every caller it is the tool's error.
            $call = ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        }

        $content = $call['content'];
        $toolError = $call['isError'];
        // `meta` is the result's `_meta`, for the tool's view, also of an
        // error. It is never part of the text a model reads.
        $meta = isset($call['meta']) ? ['meta' => $call['meta']] : [];
        if (ToolChannel::RESUME === $invocation->caller->channel && $toolError) {
            return new ToolExecution(
                sprintf('MCP tool %s reported an error: %s', $mcpTool, $this->plain($content)),
                true,
                'mcp',
                $tool->sideEffect->value,
                details: ['content' => $content, 'toolError' => true] + $meta,
            );
        }

        return new ToolExecution($this->format($invocation->caller->channel, $content), $toolError, 'mcp', $tool->sideEffect->value, details: [
            'content' => $content,
            'structured' => $call['structuredContent'] ?? null,
            'toolError' => $toolError,
            'ref' => 'mcp:'.$serverId.':'.$mcpTool,
            'summary' => $this->plain($content),
        ] + $meta);
    }

    /**
     * A person approved this call: the gate opened an approval for it and it
     * was granted. A call the gate let through on its own never counts.
     */
    private function approvedByPerson(ToolInvocation $invocation): bool
    {
        $approvalId = $invocation->caller->approvalId;

        return (null !== $approvalId && $approvalId > 0) || true === $invocation->decision?->alreadyApproved;
    }

    /**
     * Ownership first. A read-only fetch may then use the organisation's
     * shared Notion connection. Write channels never do.
     */
    private function serverFor(ToolInvocation $invocation, int $serverId, int $userId): ?McpServerConfig
    {
        $owned = $serverId > 0 ? $this->servers->findByIdAndUser($serverId, $userId) : null;
        if (null !== $owned && $owned->isEnabled()) {
            return $owned;
        }
        if (ToolChannel::MCP_FETCH !== $invocation->caller->channel || null === $this->catalog || $serverId < 1) {
            return null;
        }
        $shared = $this->catalog->sharedServer($serverId, $userId);

        return null !== $shared && $shared->isEnabled() ? $shared : null;
    }

    private function unavailable(ToolInvocation $invocation, int $serverId, string $mcpTool): ToolExecution
    {
        $text = ToolChannel::RESUME === $invocation->caller->channel
            ? sprintf('MCP server %d for tool %s is not available', $serverId, $invocation->toolName)
            : 'MCP server is not available.';

        return new ToolExecution($text, true, 'mcp', 'read', details: [
            'unavailable' => true,
            'tool' => $mcpTool,
        ]);
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    private function format(string $channel, array $content): string
    {
        if (ToolChannel::MESSAGES === $channel) {
            return $this->gateway($content);
        }
        if (ToolChannel::OPENAI === $channel || ToolChannel::SAVED_TASK === $channel) {
            return $this->lines($content, ToolChannel::SAVED_TASK === $channel ? "\n" : "\n\n", false);
        }

        return $this->plain($content);
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    private function gateway(array $content): string
    {
        $parts = [];
        foreach ($content as $block) {
            $type = $block['type'] ?? null;
            if ('text' === $type && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            } elseif (is_array($block['resource'] ?? null) && is_string($block['resource']['text'] ?? null)) {
                $parts[] = $block['resource']['text'];
            } else {
                $encoded = json_encode($block, \JSON_INVALID_UTF8_SUBSTITUTE);
                if (false !== $encoded) {
                    $parts[] = $encoded;
                }
            }
        }

        return trim(implode("\n\n", $parts));
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    private function plain(array $content): string
    {
        return $this->lines($content, "\n\n", true);
    }

    /**
     * @param list<array<string, mixed>> $content
     */
    private function lines(array $content, string $glue, bool $includeResource): string
    {
        $parts = [];
        foreach ($content as $block) {
            if ('text' === ($block['type'] ?? null) && is_string($block['text'] ?? null) && '' !== $block['text']) {
                $parts[] = $block['text'];
            } elseif ($includeResource && is_array($block['resource'] ?? null) && is_string($block['resource']['text'] ?? null)) {
                $parts[] = $block['resource']['text'];
            }
        }

        return trim(implode($glue, $parts));
    }
}
