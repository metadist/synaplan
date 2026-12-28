<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Recovery;

use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Repository\McpServerConfigRepository;
use App\Service\Mcp\McpArgumentCheck;
use App\Service\Mcp\McpToolAnnotations;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use Psr\Log\LoggerInterface;

/**
 * A second try for a connected system's read that went wrong because of its
 * arguments.
 *
 * Two cases: the system refused the call with an error (it writes those for
 * models: "metric aggregation needs a numeric field"), or it answered but
 * the arguments held fields the tool's schema does not have, which a system
 * drops without a word. A model reads the tool as the system describes it
 * now, the arguments and the problem, and corrects the arguments; the call
 * runs once more through the same runner, so every gate runs again.
 *
 * One try per step, paid from the turn's recovery budget it shares with
 * {@see SearchRecovery}. Only a tool the system declares read-only: a write
 * that failed may have changed something. Not a read whose result a write
 * uses: corrected arguments can find a different item, and the write would
 * change that one. Not a call a person approved: they approved the arguments
 * they saw.
 */
final readonly class ToolCallRecovery
{
    /** Result metadata a runner sets on a call this class may correct. */
    public const META = 'tool_call';

    /** Result metadata of a step that was tried with corrected arguments once already. */
    public const META_CORRECTED = 'arguments_corrected';

    public function __construct(
        private ToolArgumentRepair $repair,
        private McpServerConfigRepository $servers,
        private McpToolRegistry $toolRegistry,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param (callable(): void)|null $onRetry fired before the corrected call
     */
    public function recover(TaskRunner $runner, TaskNode $node, NodeContext $context, NodeResult $result, ?callable $onRetry = null, ?TaskPlan $plan = null): NodeResult
    {
        $call = $result->metadata[self::META] ?? null;
        if (Capability::McpFetch !== $node->capability || !is_array($call) || $context->isApproved($node->id)) {
            return $result;
        }
        if (null !== $plan && WriteDependency::feedsWrite($plan, $node->id)) {
            return $result;
        }
        $error = is_string($call['error'] ?? null) ? trim($call['error']) : '';
        $refused = $result->isReportableFailure() && '' !== $error;
        $ignoring = $result->isSuccessful() && is_array($call['problems'] ?? null) && [] !== $call['problems'];
        if ((!$refused && !$ignoring) || !$context->canSpendRecovery()) {
            return $result;
        }

        $userId = (int) ($context->userId ?? Message::personOf($context->message));
        $serverId = is_numeric($node->params['server_id'] ?? null) ? (int) $node->params['server_id'] : 0;
        $toolName = is_string($node->params['tool'] ?? null) ? trim($node->params['tool']) : '';
        $tool = $this->currentTool($serverId, $userId, $toolName);
        $sent = is_array($call['arguments'] ?? null) ? self::stringKeys($call['arguments']) : [];
        if (null === $tool) {
            return $result;
        }
        // Read against the schema as it is now: a field the kept schema did
        // not have may be one the system has added since.
        $problem = $this->problem($refused ? $error : null, McpArgumentCheck::problems($sent, $tool['inputSchema']));
        if (null === $problem) {
            return $result;
        }

        $corrected = $this->repair->correct((string) $context->message->getText(), $tool, $sent, $problem, $userId);
        if (null === $corrected) {
            $this->logger->info('ToolCallRecovery: no correction', ['node' => $node->id, 'tool' => $toolName]);

            return $result;
        }
        $context->spendRecovery();
        $this->logger->info('ToolCallRecovery: calling again with corrected arguments', [
            'node' => $node->id,
            'server_id' => $serverId,
            'tool' => $toolName,
        ]);
        if (null !== $onRetry) {
            $onRetry();
        }

        $retried = $runner->run(new TaskNode($node->id, $node->capability, $node->dependsOn, ['arguments' => $corrected] + $node->inputs, $node->params), $context);
        if (!$retried->isSuccessful() && $result->isSuccessful()) {
            $metadata = $result->metadata;
            unset($metadata[self::META]);
            $metadata[self::META_CORRECTED] = true;

            return new NodeResult($result->status, $result->text, $result->files, $metadata, $result->error);
        }
        $metadata = $retried->metadata;
        unset($metadata[self::META]);
        $recorded = is_array($metadata['trace_input'] ?? null) ? $metadata['trace_input'] : [];
        $metadata['trace_input'] = ['arguments' => $corrected] + $recorded;
        $metadata[self::META_CORRECTED] = true;

        return new NodeResult($retried->status, $retried->text, $retried->files, $metadata, $retried->error);
    }

    /**
     * What the model gets to read, or null when there is nothing to correct.
     *
     * @param string|null                             $error    what the system said when it refused the call; null when it answered
     * @param list<array{kind: string, text: string}> $problems the arguments read against the tool's current schema
     */
    private function problem(?string $error, array $problems): ?string
    {
        if (null !== $error) {
            $listed = McpArgumentCheck::describe($problems);

            return '' === $listed ? $error : $error."\n\nFields that do not match the schema:\n".$listed;
        }
        $ignored = array_values(array_filter($problems, static fn (array $problem): bool => McpArgumentCheck::UNKNOWN_FIELD === $problem['kind']));

        return [] === $ignored ? null : "The system answered, but ignored fields it does not have:\n".McpArgumentCheck::describe($ignored);
    }

    /**
     * The tool as the system describes it now: read again, because a tool
     * list kept from before an update would correct the call against an old
     * schema. The kept list when the system cannot be asked.
     *
     * @return array{name: string, description: string, inputSchema: array<string, mixed>}|null
     */
    private function currentTool(int $serverId, int $userId, string $toolName): ?array
    {
        $server = $this->server($serverId, $userId);
        if (null === $server || '' === $toolName) {
            return null;
        }
        try {
            $tools = $this->toolRegistry->refresh($server);
        } catch (\Throwable $e) {
            $this->logger->info('ToolCallRecovery: tool list not refreshed', ['server_id' => $serverId, 'error' => $e->getMessage()]);
            $tools = $this->toolRegistry->toolsFor($server);
        }
        foreach ($tools as $tool) {
            // A call that failed half way may have written something already;
            // only a tool the system says only reads is called again.
            if ($tool['name'] === $toolName && McpToolAnnotations::onlyReads($tool['annotations'])) {
                return ['name' => $tool['name'], 'description' => $tool['description'], 'inputSchema' => $tool['inputSchema']];
            }
        }

        return null;
    }

    private function server(int $serverId, int $userId): ?McpServerConfig
    {
        if ($serverId <= 0 || $userId <= 0) {
            return null;
        }
        $server = $this->servers->findByIdAndUser($serverId, $userId) ?? $this->toolRegistry->sharedServer($serverId, $userId);

        return null !== $server && $server->isEnabled() ? $server : null;
    }

    /**
     * @param array<mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function stringKeys(array $arguments): array
    {
        $out = [];
        foreach ($arguments as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }
}
