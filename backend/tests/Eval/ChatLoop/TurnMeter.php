<?php

declare(strict_types=1);

namespace App\Tests\Eval\ChatLoop;

/**
 * Reads the events of one turn as the web client gets them and measures it.
 *
 * A turn the planner split into steps streams its text as `task_chunk`
 * events into cards; the card of the plan's reply step is then the answer.
 *
 * A turn on the loop hands over to a chat run: its steps come as `chat_run`
 * frames, and its end is the run's own `run.ended`, read from the stream or,
 * when the stream stopped following it, from the run's status.
 *
 * Terminal means the server said how the turn ended: a `complete` event, an
 * error event, or the end of the research run or chat run the turn handed
 * over to. A stream that just closes is not terminal.
 */
final class TurnMeter
{
    private const FAILED_STATUSES = ['error', 'cancelled', 'guest_limit_reached'];
    private const RESEARCH_ENDED = ['complete', 'stopped', 'failed'];
    /** Run statuses whose answer the person reads: done, or ended at the budget with its text kept. */
    private const CHAT_RUN_ANSWERED = ['completed', 'budget_used'];
    private const CHAT_RUN_ENDED = ['completed', 'budget_used', 'stopped', 'interrupted', 'failed'];

    private string $state = TurnOutcome::STATE_NONE;
    private ?string $reason = null;
    private ?float $firstTokenAt = null;
    private string $text = '';
    private ?string $replyNode = null;
    /** @var array<string, string> step id => the text of its card */
    private array $cards = [];
    private float $cost = 0.0;
    private bool $priceKnown = true;
    private int $tokens = 0;
    private ?string $researchRunId = null;
    private ?string $chatRunId = null;

    /** Whether the text is the answer the chat kept, not what the stream carried. */
    private bool $stored = false;
    /** The run's status and reason once it ended, else null. */
    private ?string $chatRunStatus = null;
    private ?string $chatRunReason = null;
    private bool $streamCompleted = false;
    /** The last log entry of the chat run this meter has read. */
    private int $chatRunSeq = 0;
    /** What the account was charged for the whole turn, when the runner read it; it replaces the stream's usage. */
    private ?float $charged = null;
    private int $statements = 0;
    private int $supported = 0;
    /** @var list<string> */
    private array $stages = [];

    public function __construct(
        private readonly CorpusTurn $turn,
        private readonly float $startedAt,
    ) {
    }

    /**
     * @param array<mixed> $event one decoded `data:` frame
     */
    public function event(array $event, float $now): void
    {
        $status = \is_string($event['status'] ?? null) ? $event['status'] : '';
        if ('data' === $status) {
            $chunk = \is_string($event['chunk'] ?? null) ? $event['chunk'] : '';
            if ('' !== $chunk) {
                $this->firstTokenAt ??= $now;
                $this->text .= $chunk;
            }

            return;
        }
        if ('complete' === $status) {
            $this->complete($event);

            return;
        }
        if ('chat_run' === $status) {
            $this->chatRunEvent(\is_array($event['metadata'] ?? null) ? $event['metadata'] : []);

            return;
        }
        if (\in_array($status, ['plan', 'plan_discarded', 'task_chunk', 'task_update'], true)) {
            $this->planEvent($status, \is_array($event['metadata'] ?? null) ? $event['metadata'] : [], $now);
        }
        if (\in_array($status, self::FAILED_STATUSES, true)) {
            $this->state = TurnOutcome::STATE_FAILED;
            $this->reason = self::firstText($event, ['error', 'message']) ?? $status;

            return;
        }
        if ('' !== $status && 'perf' !== $status && !\in_array($status, $this->stages, true)) {
            $this->stages[] = $status;
        }
    }

    /**
     * The research run this turn handed over to, while it is still open.
     */
    public function openResearchRun(): ?string
    {
        return TurnOutcome::STATE_NONE === $this->state ? $this->researchRunId : null;
    }

    /**
     * The chat run this turn handed over to, while it has not ended.
     */
    public function openChatRun(): ?string
    {
        return TurnOutcome::STATE_NONE === $this->state ? $this->chatRunId : null;
    }

    /**
     * The run as GET /api/v1/runs/{id} describes it, after the stream stopped
     * following it.
     *
     * @param array<mixed> $run
     *
     * @return bool true once the run has ended
     */
    public function chatRun(array $run): bool
    {
        $status = \is_string($run['status'] ?? null) ? $run['status'] : '';
        if (!\in_array($status, self::CHAT_RUN_ENDED, true)) {
            return false;
        }
        $this->endChatRun($status, \is_string($run['reason'] ?? null) ? $run['reason'] : null);

        return true;
    }

    /**
     * Events of the run's log the stream did not carry. Their text is not
     * added: the answer is read from the chat once the run has ended.
     *
     * @param list<array<mixed>> $events entries of GET /api/v1/runs/{id}/events
     */
    public function chatRunLog(array $events): void
    {
        foreach ($events as $entry) {
            $name = $entry['event'] ?? null;
            $data = \is_array($entry['data'] ?? null) ? $entry['data'] : [];
            if (\is_string($name) && 'text.delta' !== $name) {
                $this->chatRunEvent([...$data, 'run_id' => $this->chatRunId, 'event' => $name, 'seq' => $entry['seq'] ?? null]);
            }
        }
    }

    /**
     * The last entry of the run's log this meter has read, so a later read
     * counts nothing twice.
     */
    public function chatRunSeq(): int
    {
        return $this->chatRunSeq;
    }

    /**
     * The answer as the chat keeps it, which wins over what the stream carried.
     */
    public function storedAnswer(string $text): void
    {
        if ('' !== trim($text)) {
            $this->text = $text;
            $this->stored = true;
        }
    }

    public function charged(float $amount): void
    {
        $this->charged = max(0.0, $amount);
    }

    /** The run that took the turn over, ended or not. */
    public function chatRunId(): ?string
    {
        return $this->chatRunId;
    }

    /** Whether the text still has to be read from the chat: a run that answered, and its stored text not taken yet. */
    public function needsStoredAnswer(): bool
    {
        return !$this->stored && \in_array($this->chatRunStatus, self::CHAT_RUN_ANSWERED, true);
    }

    public function handedToChatRun(): bool
    {
        return null !== $this->chatRunId;
    }

    /**
     * @param array<mixed> $run the body of GET /api/v1/research/{id}
     *
     * @return bool true once the run has ended
     */
    public function research(array $run): bool
    {
        $status = \is_string($run['status'] ?? null) ? $run['status'] : '';
        if (!\in_array($status, self::RESEARCH_ENDED, true)) {
            return false;
        }

        $report = \is_array($run['report'] ?? null) ? $run['report'] : [];
        if (\is_string($report['markdown'] ?? null) && '' !== trim($report['markdown'])) {
            $this->text = $report['markdown'];
        }
        $cost = \is_array($run['cost'] ?? null) ? $run['cost'] : [];
        if (is_numeric($cost['spent'] ?? null)) {
            $this->cost += (float) $cost['spent'];
        }
        $check = \is_array($run['check'] ?? null) ? $run['check'] : [];
        $this->statements = \is_int($check['statements'] ?? null) ? $check['statements'] : 0;
        $this->supported = \is_int($check['supported'] ?? null) ? $check['supported'] : 0;
        $outcome = \is_array($run['outcome'] ?? null) ? $run['outcome'] : [];
        $this->state = 'complete' === $status ? TurnOutcome::STATE_ANSWERED : TurnOutcome::STATE_FAILED;
        $this->reason = 'complete' === $status ? null : (self::firstText($outcome, ['code', 'text']) ?? $status);

        return true;
    }

    public function outcome(float $endedAt): TurnOutcome
    {
        $text = $this->answer();

        return new TurnOutcome(
            $this->turn->id,
            $this->turn->group,
            $this->state,
            TurnOutcome::STATE_NONE === $this->state ? ($this->reason ?? 'The stream ended without saying how the turn ended.') : $this->reason,
            null === $this->firstTokenAt ? null : $this->firstTokenAt - $this->startedAt,
            $endedAt - $this->startedAt,
            $this->charged ?? $this->cost,
            $this->priceKnown,
            $this->tokens,
            TurnOutcome::STATE_ANSWERED === $this->state ? $this->recall($text) : null,
            $text,
            $this->stages,
            $this->researchRunId ?? $this->chatRunId,
            $this->statements,
            $this->supported,
        );
    }

    /**
     * A request that never produced an event stream: the reason is kept and
     * the turn stays without a terminal result.
     */
    public function unreachable(string $reason): void
    {
        $this->reason = $reason;
    }

    /**
     * @param array<mixed> $event
     */
    private function complete(array $event): void
    {
        $this->addUsage($event['usage'] ?? null);
        foreach (\is_array($event['usage_extra'] ?? null) ? $event['usage_extra'] : [] as $extra) {
            $this->addUsage($extra);
        }

        $failure = self::firstText($event, ['errorReason']);
        if (null !== $failure) {
            $this->state = TurnOutcome::STATE_FAILED;
            $this->reason = $failure;

            return;
        }
        $runId = self::firstText($event, ['researchRunId']);
        if (null !== $runId) {
            $this->researchRunId = $runId;

            return;
        }
        $this->streamCompleted = true;
        // A chat run that has not ended yet is followed by the runner.
        if (null === $this->chatRunId || null !== $this->chatRunStatus) {
            $this->settle();
        }
    }

    /**
     * @param array<mixed> $metadata one `chat_run` frame: the run's id, the event name and its data
     */
    private function chatRunEvent(array $metadata): void
    {
        if (\is_string($metadata['run_id'] ?? null) && '' !== $metadata['run_id']) {
            $this->chatRunId ??= $metadata['run_id'];
        }
        if (\is_int($metadata['seq'] ?? null)) {
            if ($metadata['seq'] <= $this->chatRunSeq) {
                return;
            }
            $this->chatRunSeq = $metadata['seq'];
        }
        $name = \is_string($metadata['event'] ?? null) ? $metadata['event'] : '';
        if ('run.checked' === $name) {
            $statements = \is_int($metadata['statements'] ?? null) ? $metadata['statements'] : 0;
            $flagged = \is_int($metadata['flagged'] ?? null) ? $metadata['flagged'] : 0;
            $this->statements += $statements;
            $this->supported += max(0, $statements - $flagged);

            return;
        }
        if ('tool.call' === $name && \is_string($metadata['tool'] ?? null)) {
            $stage = 'tool:'.$metadata['tool'];
            if (!\in_array($stage, $this->stages, true)) {
                $this->stages[] = $stage;
            }

            return;
        }
        if ('run.ended' === $name) {
            $this->endChatRun(
                \is_string($metadata['status'] ?? null) ? $metadata['status'] : 'failed',
                \is_string($metadata['reason'] ?? null) ? $metadata['reason'] : null,
            );
        }
    }

    private function endChatRun(string $status, ?string $reason): void
    {
        $this->chatRunStatus = $status;
        $this->chatRunReason = $reason;
        if ($this->streamCompleted || TurnOutcome::STATE_NONE !== $this->state) {
            $this->settle();
        }
    }

    /**
     * The turn's result once nothing of it is still working.
     */
    private function settle(): void
    {
        if (TurnOutcome::STATE_FAILED === $this->state) {
            return;
        }
        if (null === $this->chatRunStatus || \in_array($this->chatRunStatus, self::CHAT_RUN_ANSWERED, true)) {
            $this->state = TurnOutcome::STATE_ANSWERED;
            $this->reason = null === $this->chatRunStatus || 'completed' === $this->chatRunStatus ? null : $this->chatRunStatus.': '.($this->chatRunReason ?? '');

            return;
        }
        $this->state = TurnOutcome::STATE_FAILED;
        $this->reason = $this->chatRunStatus.': '.($this->chatRunReason ?? 'no reason');
    }

    /**
     * @param array<mixed> $metadata
     */
    private function planEvent(string $status, array $metadata, float $now): void
    {
        if ('plan' === $status) {
            $this->replyNode = \is_string($metadata['reply_node'] ?? null) && '' !== $metadata['reply_node'] ? $metadata['reply_node'] : null;
            $this->cards = [];

            return;
        }
        if ('plan_discarded' === $status) {
            // The plan failed as a whole; the answer follows as `data`.
            $this->replyNode = null;
            $this->cards = [];

            return;
        }
        $node = $metadata['node_id'] ?? null;
        if (!\is_string($node) || '' === $node) {
            return;
        }
        $chunk = $metadata['chunk'] ?? null;
        if ('task_chunk' === $status && \is_string($chunk) && '' !== $chunk) {
            $this->firstTokenAt ??= $now;
            $this->cards[$node] = ($this->cards[$node] ?? '').$chunk;

            return;
        }
        // A settled step carries the whole body of its card.
        $settled = $metadata['text'] ?? null;
        if ('task_update' === $status && \is_string($settled) && '' !== trim($settled)) {
            $this->cards[$node] = $settled;
        }
    }

    /**
     * What the person reads as the answer: the bubble, else the card of the
     * plan's reply step, else every card.
     */
    private function answer(): string
    {
        if ('' !== trim($this->text) || [] === $this->cards) {
            return $this->text;
        }
        if (null !== $this->replyNode && '' !== trim($this->cards[$this->replyNode] ?? '')) {
            return $this->cards[$this->replyNode];
        }

        return implode("\n\n", $this->cards);
    }

    private function addUsage(mixed $usage): void
    {
        if (!\is_array($usage)) {
            return;
        }
        if (is_numeric($usage['cost'] ?? null)) {
            $this->cost += (float) $usage['cost'];
        }
        if (is_numeric($usage['totalTokens'] ?? null)) {
            $this->tokens += (int) $usage['totalTokens'];
        }
        if (false === ($usage['priceKnown'] ?? true)) {
            $this->priceKnown = false;
        }
    }

    private function recall(string $text): ?float
    {
        if ([] === $this->turn->expect) {
            return null;
        }
        $met = 0;
        foreach ($this->turn->expect as $assertion) {
            foreach ($assertion as $needle) {
                if (false === mb_stripos($text, $needle)) {
                    continue 2;
                }
            }
            ++$met;
        }

        return $met / \count($this->turn->expect);
    }

    /**
     * @param array<mixed> $row
     * @param list<string> $keys
     */
    private static function firstText(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (\is_string($row[$key] ?? null) && '' !== trim($row[$key])) {
                return $row[$key];
            }
        }

        return null;
    }
}
