<?php

declare(strict_types=1);

namespace App\Service\Multitask;

use App\Entity\Message;
use App\Service\Multitask\Execution\CardTrace;
use App\Service\Multitask\Execution\HostOnlyAddresses;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\NodeStatus;
use App\Service\Multitask\Execution\StepOutput;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Persists a {@see TaskPlan} to BMESSAGE_TASKS (one row per node).
 *
 * v1 uses plain DBAL rather than a Doctrine entity: the table is
 * observability/derived data and shadow mode only needs append-on-create. A
 * proper entity/repository can come with the Sprint 6 admin view.
 *
 * REPLACE semantics: a message has exactly one row per plan node (enforced by
 * the UNIQUE (BMESSAGEID, BNODEID) constraint). Persisting again for the same
 * message — shadow run followed by executed run, or an /again re-turn —
 * atomically replaces the previous rows instead of stacking duplicates.
 *
 * Best-effort: persistence failures are logged and swallowed — they must
 * never break a user turn (shadow mode especially).
 */
final readonly class TaskPlanStore
{
    /** How many of the previous turn's reads a follow-up's planner reads. */
    private const MAX_EARLIER_READS = 4;

    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Replace the plan rows for a message, one row per plan node. In shadow
     * mode nodes are recorded as 'pending' (they are never executed). Returns
     * the number of rows written (0 when persistence failed).
     */
    public function persist(int $messageId, TaskPlan $plan, ?int $modelId = null, string $status = 'pending'): int
    {
        return $this->persistWithStatuses($messageId, $plan, $modelId, [], $status);
    }

    /**
     * Replace the plan rows for a message using a per-node status map
     * (nodeId => status), defaulting to $default for nodes not present in the
     * map. Used by the DAG executor to record each node's final outcome.
     * Atomic (delete + inserts in one transaction) and best-effort.
     *
     * @param array<string, string>                                                                                                                                                                 $statuses
     * @param array<string, string>                                                                                                                                                                 $jobKeys  nodeId => MediaJob job_key (async media)
     * @param array<string, array{text?: ?string, url?: ?string, error?: ?string, query?: ?string, resultsCount?: ?int, type?: ?string, connection?: ?array<mixed>, output?: array<string, mixed>}> $results
     */
    public function persistWithStatuses(
        int $messageId,
        TaskPlan $plan,
        ?int $modelId,
        array $statuses,
        string $default = 'pending',
        array $jobKeys = [],
        array $results = [],
    ): int {
        try {
            return (int) $this->connection->transactional(function (Connection $connection) use ($messageId, $plan, $modelId, $statuses, $default, $jobKeys, $results): int {
                $connection->delete('BMESSAGE_TASKS', ['BMESSAGEID' => $messageId]);

                $written = 0;
                foreach ($plan->nodes as $node) {
                    $connection->insert('BMESSAGE_TASKS', $this->row($messageId, $node, $statuses[$node->id] ?? $default, $modelId, $jobKeys[$node->id] ?? '', $results[$node->id] ?? []));
                    ++$written;
                }

                return $written;
            });
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanStore: failed to persist task plan', [
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * Update a single node's status for a still-running turn (best-effort).
     *
     * Used by the DAG progress path (#1142) so BMESSAGE_TASKS reflects live
     * per-node progress WHILE the turn runs — a client that reloads mid-stream
     * can then rebuild running/completed cards instead of seeing only the bare
     * user prompt. A miss only affects that transient reload view, never the
     * turn, so failures are logged and swallowed.
     *
     * @param array{text?: ?string, url?: ?string, error?: ?string, query?: ?string, resultsCount?: ?int, type?: ?string, step_input?: ?string, step_output?: ?string, step_output_truncated?: ?bool, duration_ms?: ?int, ask_user?: ?array<string, mixed>, folder_read?: ?array<string, mixed>, recovery?: ?array<mixed>, connection?: ?array<mixed>, output?: array<string, mixed>} $result
     */
    public function updateNodeStatus(int $messageId, string $nodeId, string $status, array $result = []): void
    {
        if ('' === $nodeId) {
            return;
        }

        try {
            $data = ['BSTATUS' => $status];
            $payload = $this->encodeResultPayload($result);
            if (null !== $payload['BRESULTREF']) {
                $data['BRESULTREF'] = $payload['BRESULTREF'];
            }
            if (array_key_exists('error', $result)) {
                // Explicit null clears a previous error; omit key to leave column alone.
                $data['BERROR'] = $payload['BERROR'];
            } elseif (null !== $payload['BERROR']) {
                $data['BERROR'] = $payload['BERROR'];
            }
            $this->connection->update(
                'BMESSAGE_TASKS',
                $data,
                ['BMESSAGEID' => $messageId, 'BNODEID' => $nodeId],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanStore: failed to update node status', [
                'message_id' => $messageId,
                'node_id' => $nodeId,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Record how the steps stand after a paused run went on. Only the steps
     * that ran since then are written: the rows of the earlier ones hold what
     * those steps delivered, and the run can pause again and need it. A step
     * added to the task during the pause has no row yet and gets one.
     *
     * @param array<string, NodeResult> $before the results the run went on with
     */
    public function storeResumed(int $messageId, TaskPlan $plan, NodeContext $context, array $before): void
    {
        $stored = array_column($this->loadRows($messageId), 'nodeId');
        foreach ($context->allResults() as $nodeId => $result) {
            if (($before[$nodeId] ?? null) === $result) {
                continue;
            }
            $file = $result->firstFile();
            $trace = CardTrace::fromResult($result);
            if (null !== $result->error && isset($trace['step_output'])) {
                $trace['step_output'] = HostOnlyAddresses::in($trace['step_output']);
            }
            $card = [
                ...$trace,
                // The card of a search or a tool shows what it called, not the whole answer.
                'text' => 'search' === $plan->nodeById((string) $nodeId)?->capability->uiKind() ? null : $result->text,
                'url' => is_string($file['path'] ?? null) ? $file['path'] : null,
                'type' => is_string($file['type'] ?? null) ? $file['type'] : null,
                'query' => is_string($result->metadata['query'] ?? null) ? $result->metadata['query'] : null,
                'error' => null === $result->error ? null : HostOnlyAddresses::in($result->error),
                'output' => StepOutput::of($plan, (string) $nodeId, $result),
            ];
            $node = $plan->nodeById((string) $nodeId);
            if (null === $node || in_array($node->id, $stored, true)) {
                $this->updateNodeStatus($messageId, (string) $nodeId, $result->status->value, $card);
                continue;
            }
            try {
                $this->connection->insert('BMESSAGE_TASKS', $this->row($messageId, $node, $result->status->value, null, '', $card));
            } catch (\Throwable $e) {
                $this->logger->warning('TaskPlanStore: failed to add the row of a new step', [
                    'message_id' => $messageId,
                    'node_id' => $nodeId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Compare-and-set: whoever gets true runs the step the run waited for.
     * Nobody gets it twice, so a step never runs again after a worker stopped
     * half way.
     */
    public function claimWaiting(int $messageId, string $nodeId): bool
    {
        return $this->connection->update(
            'BMESSAGE_TASKS',
            ['BSTATUS' => NodeStatus::Running->value],
            ['BMESSAGEID' => $messageId, 'BNODEID' => $nodeId, 'BSTATUS' => NodeStatus::WaitingApproval->value],
        ) > 0;
    }

    /**
     * The end of a step that will not finish. A write that fails is thrown, not
     * logged: the caller stores the end of the run together with it.
     */
    public function endUnfinished(int $messageId, string $nodeId, NodeStatus $status, ?string $reason): void
    {
        $this->connection->update(
            'BMESSAGE_TASKS',
            ['BSTATUS' => $status->value, 'BERROR' => $reason],
            ['BMESSAGEID' => $messageId, 'BNODEID' => $nodeId],
        );
    }

    /**
     * @return array<array-key, NodeStatus> the steps of a paused run that wait, run or have not started
     */
    public function unfinishedSteps(int $messageId): array
    {
        return array_filter(
            array_map(NodeStatus::tryFrom(...), array_column($this->loadRows($messageId), 'status', 'nodeId')),
            static fn (?NodeStatus $status): bool => in_array($status, [NodeStatus::WaitingApproval, NodeStatus::Running, NodeStatus::Pending], true),
        );
    }

    /**
     * Load the persisted per-node cards for a message as the client-facing
     * shape used to render task cards on reload (#1142 / #1343). Hidden
     * assembler nodes (compose_reply) are excluded — they are not user-visible
     * cards. Ordered by insertion (BID) so cards render in plan order.
     *
     * Best-effort: a read failure returns an empty list (the caller falls back
     * to showing only the persisted messages).
     *
     * @return list<array{nodeId: string, capability: string, kind: string, state: string, text?: string, url?: string, error?: string, query?: string, resultsCount?: int, type?: string}>
     */
    /**
     * Expiry stored on the paused ask-the-user card. The plan node itself
     * does not carry it; AskUserRunner writes ask_user.expiresAt into the
     * result payload.
     */
    public function askUserExpiresAt(int $messageId, string $nodeId): ?int
    {
        try {
            $raw = $this->connection->fetchOne(
                'SELECT BRESULTREF FROM BMESSAGE_TASKS WHERE BMESSAGEID = ? AND BNODEID = ?',
                [$messageId, $nodeId],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanStore: failed to read ask-user expiry', [
                'message_id' => $messageId,
                'node_id' => $nodeId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
        if (!is_string($raw) || '' === $raw) {
            return null;
        }
        $decoded = json_decode($raw, true);
        $expires = is_array($decoded) ? ($decoded['ask_user']['expiresAt'] ?? null) : null;
        if (is_int($expires)) {
            return $expires;
        }

        return is_numeric($expires) ? (int) $expires : null;
    }

    public function loadCards(int $messageId): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT BNODEID, BCAPABILITY, BSTATUS, BRESULTREF, BERROR FROM BMESSAGE_TASKS WHERE BMESSAGEID = ? ORDER BY BID ASC',
                [$messageId],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanStore: failed to load task cards', [
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $cards = [];
        foreach ($rows as $row) {
            $capability = (string) $row['BCAPABILITY'];
            $kind = Capability::tryFromString($capability)?->uiKind() ?? 'text';
            if ('hidden' === $kind) {
                continue;
            }
            $card = [
                'nodeId' => (string) $row['BNODEID'],
                'capability' => $capability,
                'kind' => $kind,
                'state' => (string) $row['BSTATUS'],
            ];
            foreach ($this->decodeResultPayload($row['BRESULTREF'] ?? null) as $key => $value) {
                $card[$key] = $value;
            }
            $error = $row['BERROR'] ?? null;
            if (is_string($error) && '' !== $error) {
                $card['error'] = $error;
            }
            $cards[] = $card;
        }

        return $cards;
    }

    /**
     * The reads of the turn before this message in its chat that worked: the
     * `mcp_fetch` steps that finished, each with the connection and tool it
     * called and the arguments it ran with. Empty when it cannot be read.
     *
     * @return list<array{serverId: int, tool: string, input: string}>
     */
    public function previousConnectionReads(int $chatId, int $messageId): array
    {
        try {
            $statement = $this->connection->prepare(
                'SELECT t.BRESULTREF FROM BMESSAGE_TASKS t
                 WHERE t.BMESSAGEID = (SELECT MAX(m.BID) FROM BMESSAGES m WHERE m.BCHATID = :chat AND m.BID < :message AND m.BDIRECT = :in AND m.BSTATUS <> :hidden)
                   AND t.BCAPABILITY = :fetch AND t.BSTATUS = :done
                 ORDER BY t.BID ASC',
            );
            $statement->bindValue('chat', $chatId);
            $statement->bindValue('message', $messageId);
            $statement->bindValue('in', 'IN');
            $statement->bindValue('hidden', Message::STATUS_HIDDEN);
            $statement->bindValue('fetch', Capability::McpFetch->value);
            $statement->bindValue('done', 'done');
            $refs = $statement->executeQuery()->fetchFirstColumn();
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanStore: failed to read the previous turn', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $reads = [];
        foreach ($refs as $ref) {
            $decoded = $this->decodeResultPayload($ref);
            $connection = $decoded['connection'] ?? [];
            $serverId = $connection['server_id'] ?? null;
            $tool = $connection['tool'] ?? null;
            $input = $decoded['step_input'] ?? null;
            if (is_int($serverId) && is_string($tool) && is_string($input)) {
                $reads[] = ['serverId' => $serverId, 'tool' => $tool, 'input' => $input];
            }
        }

        return array_slice($reads, 0, self::MAX_EARLIER_READS);
    }

    /**
     * Whether the turn before this message in its chat read or wrote through
     * a connected system (an `mcp_fetch` or `mcp_action` step). False when it
     * cannot be read: a follow-up is then routed like any other message.
     */
    public function previousTurnUsedConnection(int $chatId, int $messageId): bool
    {
        return [] !== array_intersect($this->previousTurnCapabilities($chatId, $messageId), [Capability::McpFetch->value, Capability::McpAction->value]);
    }

    /**
     * Whether the turn before this message in its chat read, or tried to read,
     * a connected folder (a `folder_fetch` step).
     */
    public function previousTurnReadFolder(int $chatId, int $messageId): bool
    {
        return in_array(Capability::FolderFetch->value, $this->previousTurnCapabilities($chatId, $messageId), true);
    }

    /**
     * @return list<string> empty when the turn cannot be read
     */
    private function previousTurnCapabilities(int $chatId, int $messageId): array
    {
        try {
            $statement = $this->connection->prepare(
                'SELECT DISTINCT t.BCAPABILITY FROM BMESSAGE_TASKS t
                 WHERE t.BMESSAGEID = (SELECT MAX(m.BID) FROM BMESSAGES m WHERE m.BCHATID = :chat AND m.BID < :message AND m.BDIRECT = :in AND m.BSTATUS <> :hidden)',
            );
            $statement->bindValue('chat', $chatId);
            $statement->bindValue('message', $messageId);
            $statement->bindValue('in', 'IN');
            $statement->bindValue('hidden', Message::STATUS_HIDDEN);

            return array_map(strval(...), $statement->executeQuery()->fetchFirstColumn());
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanStore: failed to read the previous turn', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * All persisted nodes for a message, including hidden assembler nodes.
     * Used to rehydrate a DAG resume.
     *
     * @return list<array{nodeId: string, capability: string, status: string, text: ?string, url: ?string, type: ?string, jobKey: ?string, error: ?string, output?: array<array-key, mixed>}>
     */
    public function loadRows(int $messageId): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT BNODEID, BCAPABILITY, BSTATUS, BRESULTREF, BERROR, BJOBKEY FROM BMESSAGE_TASKS WHERE BMESSAGEID = ? ORDER BY BID ASC',
                [$messageId],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanStore: failed to load node rows', [
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $decoded = $this->decodeResultPayload($row['BRESULTREF'] ?? null);
            $error = $row['BERROR'] ?? null;
            $jobKey = $row['BJOBKEY'] ?? null;
            $out[] = [
                'nodeId' => (string) $row['BNODEID'],
                'capability' => (string) ($row['BCAPABILITY'] ?? ''),
                'status' => (string) $row['BSTATUS'],
                'text' => is_string($decoded['text'] ?? null) ? $decoded['text'] : null,
                'url' => is_string($decoded['url'] ?? null) ? $decoded['url'] : null,
                'type' => is_string($decoded['type'] ?? null) ? $decoded['type'] : null,
                'jobKey' => is_string($jobKey) && '' !== $jobKey ? $jobKey : null,
                'error' => is_string($error) && '' !== $error ? $error : null,
                'output' => $this->decodeOutput($row['BRESULTREF'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * What the step hands to the steps after a pause ({@see StepOutput}). It
     * is no part of the card, so no client gets it.
     *
     * @return array<array-key, mixed>
     */
    private function decodeOutput(mixed $raw): array
    {
        $decoded = is_string($raw) && '' !== $raw ? json_decode($raw, true) : null;
        $output = is_array($decoded) ? $decoded['output'] ?? null : null;

        return is_array($output) ? $output : [];
    }

    /**
     * @param array{text?: ?string, url?: ?string, error?: ?string, query?: ?string, resultsCount?: ?int, type?: ?string, step_input?: ?string, step_output?: ?string, step_output_truncated?: ?bool, duration_ms?: ?int, ask_user?: ?array<string, mixed>, folder_read?: ?array<string, mixed>, recovery?: ?array<mixed>, connection?: ?array<mixed>, output?: array<string, mixed>} $result
     *
     * @return array<string, int|string|null>
     */
    private function row(int $messageId, TaskNode $node, string $status, ?int $modelId, string $jobKey, array $result): array
    {
        $row = [
            'BMESSAGEID' => $messageId,
            'BNODEID' => $node->id,
            'BCAPABILITY' => $node->capability->value,
            'BDEPENDSON' => json_encode($node->dependsOn, \JSON_UNESCAPED_SLASHES) ?: '[]',
            'BSTATUS' => $status,
            'BMODELID' => $modelId,
        ];
        if ('' !== $jobKey) {
            $row['BJOBKEY'] = $jobKey;
        }

        return $row + array_filter($this->encodeResultPayload($result), static fn (?string $value): bool => null !== $value);
    }

    /**
     * Encode card body fields into the BRESULTREF / BERROR columns (#1343).
     *
     * @param array{text?: ?string, url?: ?string, error?: ?string, query?: ?string, resultsCount?: ?int, type?: ?string, step_input?: ?string, step_output?: ?string, step_output_truncated?: ?bool, duration_ms?: ?int, ask_user?: ?array<string, mixed>, folder_read?: ?array<string, mixed>, recovery?: ?array<mixed>, connection?: ?array<mixed>, output?: array<string, mixed>} $result
     *
     * @return array{BRESULTREF: ?string, BERROR: ?string}
     */
    private function encodeResultPayload(array $result): array
    {
        $ref = [];
        foreach (['text', 'url', 'query', 'type', 'step_input', 'step_output'] as $key) {
            $value = $result[$key] ?? null;
            if (is_string($value) && '' !== $value) {
                $ref[$key] = $value;
            }
        }
        $resultsCount = $result['resultsCount'] ?? null;
        if (is_int($resultsCount) && $resultsCount > 0) {
            $ref['resultsCount'] = $resultsCount;
        }
        $durationMs = $result['duration_ms'] ?? null;
        if (is_int($durationMs) && $durationMs >= 0) {
            $ref['duration_ms'] = $durationMs;
        }
        if (true === ($result['step_output_truncated'] ?? false)) {
            $ref['step_output_truncated'] = true;
        }
        foreach (['ask_user', 'folder_read', 'recovery', 'connection'] as $key) {
            if (is_array($result[$key] ?? null)) {
                $ref[$key] = $result[$key];
            }
        }
        $output = is_array($result['output'] ?? null) ? $result['output'] : [];
        if (($output['text'] ?? null) === ($ref['text'] ?? null)) {
            unset($output['text']);
        }
        if ([] !== $output) {
            $ref['output'] = $output;
        }

        $error = $result['error'] ?? null;
        $errorValue = is_string($error) && '' !== $error ? $error : null;

        return [
            'BRESULTREF' => [] === $ref
                ? null
                : (json_encode($ref, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE) ?: null),
            'BERROR' => $errorValue,
        ];
    }

    /**
     * @return array{text?: string, url?: string, query?: string, resultsCount?: int, type?: string, step_input?: string, step_output?: string, duration_ms?: int, step_output_truncated?: true, ask_user?: array<mixed>, folder_read?: array<mixed>, recovery?: array<mixed>, connection?: array<mixed>}
     */
    private function decodeResultPayload(mixed $raw): array
    {
        if (!is_string($raw) || '' === $raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach (['text', 'url', 'query', 'type', 'step_input', 'step_output'] as $key) {
            $value = $decoded[$key] ?? null;
            if (is_string($value) && '' !== $value) {
                $out[$key] = $value;
            }
        }
        $resultsCount = $decoded['resultsCount'] ?? null;
        if (is_int($resultsCount) && $resultsCount > 0) {
            $out['resultsCount'] = $resultsCount;
        }
        $durationMs = $decoded['duration_ms'] ?? null;
        if (is_int($durationMs) && $durationMs >= 0) {
            $out['duration_ms'] = $durationMs;
        }
        if (true === ($decoded['step_output_truncated'] ?? false)) {
            $out['step_output_truncated'] = true;
        }
        foreach (['ask_user', 'folder_read', 'recovery', 'connection'] as $key) {
            if (is_array($decoded[$key] ?? null)) {
                $out[$key] = $decoded[$key];
            }
        }

        return $out;
    }

    /**
     * Record the terminal outcome of an async media node after the turn ended.
     *
     * The DAG persists such nodes as 'running' (the background job outlives the
     * request); when the job reaches its terminal state the worker heals the row
     * via the job key stamped at persist time (#1239 / #1343). Best-effort like
     * the rest of this store — a miss only affects observability, never the user
     * turn.
     *
     * @param array{text?: ?string, url?: ?string, error?: ?string, type?: ?string} $result
     */
    public function updateStatusByJobKey(string $jobKey, string $status, array $result = []): void
    {
        if ('' === $jobKey) {
            return;
        }

        try {
            $data = ['BSTATUS' => $status];
            $payload = $this->encodeResultPayload($result);
            if (null !== $payload['BRESULTREF']) {
                $data['BRESULTREF'] = $payload['BRESULTREF'];
            }
            if (null !== $payload['BERROR']) {
                $data['BERROR'] = $payload['BERROR'];
            }
            $this->connection->update('BMESSAGE_TASKS', $data, ['BJOBKEY' => $jobKey]);
        } catch (\Throwable $e) {
            $this->logger->warning('TaskPlanStore: failed to update node status by job key', [
                'job_key' => $jobKey,
                'status' => $status,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
