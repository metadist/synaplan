<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Entity\Message;
use App\Service\Message\AttachedFileText;
use App\Service\Message\Chat\FreshInfoRequest;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Plan\TaskPlan;

/**
 * Execution context shared across a plan's nodes.
 *
 * Holds the inbound message, thread, resolved user id, the base classification,
 * processing options, and the accumulated per-node results. Resolves a node's
 * typed input references against the message and upstream node outputs.
 *
 * Reference grammar (string values in a node's `inputs`):
 *   - "$message.text"      → inbound message text
 *   - "$message.fileText"  → inbound extracted file text
 *   - "$message.files"     → inbound file descriptors (list)
 *   - "$nX.text"           → upstream node X text
 *   - "$nX.file"           → upstream node X first file descriptor
 *   - "$nX.files"          → upstream node X all file descriptors
 *   - "$nX.<field>"        → that field of node X's JSON output, or of its
 *                            first result row ({@see StructuredField})
 *   - anything else        → literal value (passed through unchanged)
 *   - a list of the above   → resolved element-wise
 *
 * When a string is NOT a pure reference (does not start with `$`) but contains
 * embedded `$nX.text` or `$message.text` tokens, those tokens are interpolated
 * in-place. This prevents literal placeholder text (e.g. "Summary: $n1.text")
 * from leaking into the persisted reply when the planner emits prose with
 * embedded references instead of a pure `"$n1.text"` value.
 *
 * Planner models also write the text field under other names
 * (`$n1.output`, `$n1.result`, `$n1.content`, …). Those aliases resolve to the
 * node text as well ({@see TEXT_FIELD_ALIASES}); leaving them unresolved would
 * hand the answering model a literal placeholder instead of the data.
 */
final class NodeContext
{
    /** Hard stop so one request cannot keep widening empty searches. */
    public const MAX_RECOVERY_PER_TURN = 4;

    /**
     * Field names planners use for a node's text output besides `text`. All
     * resolve to {@see NodeResult::$text}; `file`/`files` keep their meaning.
     */
    public const TEXT_FIELD_ALIASES = ['text', 'output', 'result', 'results', 'content', 'data', 'response', 'value', 'summary', 'answer'];

    /** Alternation with longer spellings first (`results` before `result`). */
    private const TEXT_FIELD_PATTERN = 'text|output|results|result|content|data|response|value|summary|answer';

    /** @var array<string, NodeResult> nodeId => result */
    private array $results = [];

    /** @var (callable(string, string): void)|null sink for streamed token chunks: (nodeId, chunk) */
    private $chunkSink;

    /** @var array<string, true> node ids that emitted at least one text chunk */
    private array $streamedNodeIds = [];

    /** Extra read calls already spent widening empty searches in this turn. */
    private int $recoveryAttempts = 0;

    /** @var (callable(string, array<string, mixed>): void)|null sink for live media progress: (nodeId, progress) */
    private $progressSink;

    private ?string $currentNodeId = null;

    /** @var array<string, mixed> the turn's processing options */
    public readonly array $options;

    /**
     * Ids of media-generation nodes that MUST render synchronously in-turn
     * because another node depends on their file output (a downstream
     * `file_analysis` reads the bytes, `compose_reply` attaches them). Async
     * detach would leave those dependents blocked forever (#1218).
     *
     * @var array<string, true>
     */
    private array $inlineMediaNodeIds = [];

    /**
     * Node ids whose tool call was approved by the owner. Runners skip the
     * approval gate for these — the approval IS the policy decision, and
     * consulting the gate again would open a second approval and pause forever.
     *
     * @var array<string, true>
     */
    private array $approvedNodeIds = [];

    /**
     * The approval that allowed one resumed node. Later nodes in the same
     * run do not inherit it.
     *
     * @var array<string, int>
     */
    private array $grantedApprovalIds = [];

    /**
     * The steps of the plan this context runs, by id.
     *
     * @var array<string, TaskNode>
     */
    private array $planNodes = [];

    /** @var (\Closure(string): string)|null what stands for the text of an attached file, see {@see quotingFiles()} */
    private ?\Closure $fileQuote = null;

    /**
     * @param array<int, Message|array{role: string, content: string}> $thread
     *                                                                                   Message entities in-process; plain `{role, content}`
     *                                                                                   snapshots inside a media-node subprocess (entities cannot
     *                                                                                   cross the process boundary — handlers accept both shapes)
     * @param array<string, mixed>                                     $classification
     * @param array<string, mixed>                                     $options
     * @param list<string>                                             $planCapabilities capability string values of ALL nodes in this plan
     *                                                                                   (sibling awareness — lets a runner know that, e.g.,
     *                                                                                   a `text2sound` step will handle the audio so a `chat`
     *                                                                                   node must not refuse/own that part)
     */
    public function __construct(
        public readonly Message $message,
        public readonly array $thread,
        public readonly ?int $userId,
        public readonly array $classification,
        array $options = [],
        public readonly array $planCapabilities = [],
    ) {
        // A node's result is folded into the plan, so a node can never hand a
        // request for a web search back to the turn.
        unset($options[FreshInfoRequest::OPTION]);
        $this->options = $options;
    }

    /**
     * Register a sink for streamed token chunks. The executor wires this to emit
     * `task_chunk` SSE events tagged with the running node id.
     *
     * @param (callable(string, string): void)|null $sink
     */
    public function setChunkSink(?callable $sink): void
    {
        $this->chunkSink = $sink;
    }

    /** Mark which node is currently executing (so streamed chunks are tagged). */
    public function beginNode(string $nodeId): void
    {
        $this->currentNodeId = $nodeId;
    }

    /** Forward a streamed token chunk for the current node, if a sink is set. */
    public function streamChunk(string $chunk): void
    {
        if (null !== $this->chunkSink && null !== $this->currentNodeId && '' !== $chunk) {
            $this->streamedNodeIds[$this->currentNodeId] = true;
            ($this->chunkSink)($this->currentNodeId, $chunk);
        }
    }

    /** Whether the node already emitted text through the live chunk sink. */
    public function hasStreamedChunksFor(string $nodeId): bool
    {
        return isset($this->streamedNodeIds[$nodeId]);
    }

    /**
     * Register a sink for live media-generation progress. The executor wires this
     * to emit `task_progress` SSE events tagged with the node id.
     *
     * @param (callable(string, array<string, mixed>): void)|null $sink
     */
    public function setProgressSink(?callable $sink): void
    {
        $this->progressSink = $sink;
    }

    /**
     * Forward a live progress update for a node (e.g. video render status), if a
     * sink is set.
     *
     * @param array<string, mixed> $progress
     */
    public function emitProgress(string $nodeId, array $progress): void
    {
        if (null !== $this->progressSink && '' !== $nodeId) {
            ($this->progressSink)($nodeId, $progress);
        }
    }

    /**
     * Register the media-generation node ids that must render inline (blocking)
     * instead of detaching to an async job — see {@see $inlineMediaNodeIds}.
     *
     * @param list<string> $nodeIds
     */
    public function setInlineMediaNodeIds(array $nodeIds): void
    {
        $this->inlineMediaNodeIds = array_fill_keys($nodeIds, true);
    }

    /**
     * Whether the given media node has a dependent and therefore must generate
     * synchronously so the produced file is available to it in the same turn.
     */
    public function mustRunMediaInline(string $nodeId): bool
    {
        return isset($this->inlineMediaNodeIds[$nodeId]);
    }

    /** Record that the owner approved this node's tool call (see {@see $approvedNodeIds}). */
    public function markApproved(string $nodeId): void
    {
        $this->approvedNodeIds[$nodeId] = true;
    }

    /**
     * The resumed step may name this approval on its audit row.
     * Other steps in the same run stay unmarked.
     */
    public function grantApproval(string $nodeId, int $approvalId): void
    {
        $this->markApproved($nodeId);
        if ($approvalId > 0) {
            $this->grantedApprovalIds[$nodeId] = $approvalId;
        }
    }

    public function isApproved(string $nodeId): bool
    {
        return isset($this->approvedNodeIds[$nodeId]);
    }

    public function grantedApprovalId(string $nodeId): ?int
    {
        $id = $this->grantedApprovalIds[$nodeId] ?? null;

        return is_int($id) && $id > 0 ? $id : null;
    }

    /** Whether this turn may run one more widened read. */
    public function canSpendRecovery(): bool
    {
        return $this->recoveryAttempts < self::MAX_RECOVERY_PER_TURN;
    }

    public function spendRecovery(): void
    {
        ++$this->recoveryAttempts;
    }

    public function setResult(string $nodeId, NodeResult $result): void
    {
        $this->results[$nodeId] = $result;
    }

    public function clearResult(string $nodeId): void
    {
        unset($this->results[$nodeId]);
    }

    /**
     * The plan this context runs, so a step can look past the steps it names
     * to the ones those build on.
     */
    public function usePlan(TaskPlan $plan): void
    {
        $this->planNodes = [];
        foreach ($plan->nodes as $node) {
            $this->planNodes[$node->id] = $node;
        }
    }

    /** A step of the plan this context runs; null before {@see usePlan()}. */
    public function planNode(string $nodeId): ?TaskNode
    {
        return $this->planNodes[$nodeId] ?? null;
    }

    /**
     * A copy to build a prompt from: wherever a step refers to the text of an
     * attached file, itself or through a step that extracted it, it gets what
     * $quote makes of that text. Run the step on the original.
     *
     * @param \Closure(string): string $quote
     */
    public function quotingFiles(\Closure $quote): self
    {
        $copy = clone $this;
        $copy->fileQuote = $quote;
        foreach ($this->results as $id => $result) {
            if (Capability::ExtractText === $this->planNode($id)?->capability && '' !== trim((string) $result->text)) {
                $copy->results[$id] = new NodeResult($result->status, $quote((string) $result->text), $result->files, $result->metadata, $result->error);
            }
        }

        return $copy;
    }

    public function getResult(string $nodeId): ?NodeResult
    {
        return $this->results[$nodeId] ?? null;
    }

    /**
     * @return array<string, NodeResult>
     */
    public function allResults(): array
    {
        return $this->results;
    }

    /**
     * Resolve every input reference of a node into concrete values.
     *
     * @return array<string, mixed>
     */
    public function resolveInputs(TaskNode $node): array
    {
        $resolved = [];
        foreach ($node->inputs as $key => $value) {
            $resolved[$key] = $this->resolve($value);
        }

        return $resolved;
    }

    /**
     * Resolve a single input value (scalar ref, literal, or list of refs).
     */
    public function resolve(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->resolve($item), $value);
        }

        if (!is_string($value)) {
            return $value; // literal (non-string)
        }

        // Pure reference: entire string is exactly one "$message.xxx" or "$nX.field"
        // token with no surrounding prose — return the typed value as-is (may be null,
        // a string, or a file list). Must match from ^ to $ so that a multi-token prose
        // string like "$n1.text and also $n2.text" falls through to interpolateRefs.
        if (1 === preg_match('/^\$(?:message\.(text|fileText|files)|[A-Za-z0-9_]+\.(?:'.self::TEXT_FIELD_PATTERN.'|file|files))$/', $value)) {
            return match (true) {
                '$message.text' === $value => $this->message->getText(),
                '$message.fileText' === $value => $this->messageFileText(),
                '$message.files' === $value => $this->messageFiles(),
                default => $this->resolveNodeRef($value),
            };
        }

        // Named field of an upstream JSON result (`$n1.page_id`, `$n1.url`).
        // Only when that node ran, so a literal like "$5.00" stays as it is.
        if (1 === preg_match('/^\$(?<id>[A-Za-z0-9_]+)\.(?<field>[A-Za-z_][A-Za-z0-9_]*)$/', $value, $m)
            && isset($this->results[$m['id']])) {
            return StructuredField::from($this->results[$m['id']]->text, $m['field']) ?? $value;
        }

        // Prose interpolation: the planner may embed a reference token inside a
        // larger string (e.g. "Zusammenfassung: $n1.text"). Replace every recognised
        // token in-place so no literal placeholder leaks into the persisted reply.
        if (str_contains($value, '$')) {
            return $this->interpolateRefs($value);
        }

        return $value; // plain literal
    }

    /**
     * Inline-replace every `$nX.text` (or text alias) / `$message.text` /
     * `$message.fileText` token inside a prose string. Unknown or unresolvable
     * references are replaced with an empty string so no placeholder leaks to
     * the user. Also accepts the `${n1.text}` brace spelling some models emit.
     */
    private function interpolateRefs(string $value): string
    {
        return preg_replace_callback(
            '/\$\{?(?:message\.(text|fileText)|([A-Za-z0-9_]+)\.('.self::TEXT_FIELD_PATTERN.'))\}?/',
            function (array $m): string {
                // Group 1 is non-empty when the match is $message.text or $message.fileText.
                if ('' !== $m[1]) {
                    $resolved = 'text' === $m[1]
                        ? $this->message->getText()
                        : $this->messageFileText();
                } else {
                    $resolved = $this->resolveNodeRef('$'.$m[2].'.'.$m[3]);
                }

                return is_string($resolved) ? $resolved : '';
            },
            $value
        ) ?? $value;
    }

    private function resolveNodeRef(string $ref): mixed
    {
        if (1 !== preg_match('/^\$(?<id>[A-Za-z0-9_]+)\.(?<field>'.self::TEXT_FIELD_PATTERN.'|file|files)$/', $ref, $m)) {
            return null; // unknown reference shape → null (runner decides fallback)
        }

        $result = $this->results[$m['id']] ?? null;
        if (null === $result) {
            return null;
        }

        return match ($m['field']) {
            'file' => $result->firstFile(),
            'files' => $result->files,
            default => $result->text, // `text` and its aliases
        };
    }

    /** The text of the attached files; a message of an older channel carries it itself. */
    private function messageFileText(): string
    {
        $text = $this->message->getFileText() ?: AttachedFileText::of($this->message);

        return null !== $this->fileQuote && '' !== $text ? ($this->fileQuote)($text) : $text;
    }

    /**
     * Inbound message file descriptors (legacy single file + M2M attachments).
     *
     * @return list<array<string, mixed>>
     */
    private function messageFiles(): array
    {
        $files = [];
        foreach ($this->message->getFiles() as $file) {
            $files[] = [
                'path' => $file->getFilePath(),
                'type' => $file->getFileType() ?: $file->getFileMime(),
                'text' => $file->getFileText() ?: '',
            ];
        }

        if ([] === $files && $this->message->getFile() > 0 && '' !== (string) $this->message->getFilePath()) {
            $files[] = [
                'path' => $this->message->getFilePath(),
                'type' => $this->message->getFileType(),
                'text' => $this->message->getFileText() ?: '',
            ];
        }

        return $files;
    }
}
