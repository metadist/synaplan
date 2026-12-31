<?php

declare(strict_types=1);

namespace App\Service\Research\Run;

use App\Service\Research\Run\Lead\LeadConversation;
use App\Service\Research\Run\Ledger\EvidenceLedger;
use App\Service\Run\RunState;

/**
 * One run as it is stored. A finished run always carries an outcome, and a
 * running one does not, so a screen never shows a result that has not ended
 * and never ends without a sentence.
 */
final class ResearchRunState implements RunState
{
    public ?\DateTimeImmutable $expiresAt = null;

    /** The run this one continues, when it is a follow-up. */
    public ?string $parent = null;

    /** question, revise, deeper or refresh. Null when the run was started on its own. */
    public ?string $followUp = null;

    /** What the person asked this follow-up to do. */
    public string $instruction = '';

    /** The parent report, so a revision checks only the sentences that changed. */
    public ?string $priorReport = null;

    /** The parent's check backed what its report says. Otherwise a revision checks every sentence. */
    public bool $priorChecked = false;

    /** The start key, so deleting the run also forgets the retry. */
    public ?string $idempotencyKey = null;

    /** The last round found nothing new, so the next decision must change strategy. */
    public bool $strategyHint = false;

    /** Evidence cards at the start of the current round. Not stored. */
    public int $evidenceBeforeRound = 0;

    /** Tool turns of a lead that calls tools. Empty in round mode. */
    public LeadConversation $conversation;

    /** Every model call of the run, summed per role and model, for the reply's usage lines. */
    public ResearchSpend $spend;

    /** Questions the run is waiting on. Null once they are all answered or skipped. */
    public ?ResearchQuestions $questions = null;

    /** How many questions this run has already asked, counted against the depth's budget. */
    public int $questionsAsked = 0;

    /**
     * Answers already given, kept after the wait ends so the next step can use them.
     *
     * @var list<array{question: string, answer: string}>
     */
    public array $replies = [];

    /** The saved task run that is waiting for this research, when it was started as a step. */
    public ?int $savedTaskRunId = null;

    /** The step in that saved task. */
    public ?string $savedTaskNodeId = null;

    /** web, files, or both. A run started before this field existed searches the web. */
    public string $sourcesOn = 'web';

    /**
     * Knowledge folders the person chose. Empty when files means the library.
     *
     * @var list<string>
     */
    public array $knowledgeKeys = [];

    /** brief or deeper, when the request carried a hint. Only an automatic run reads it. */
    public ?string $hint = null;

    /**
     * The row an automatic run settled on after its plan: quick or standard.
     * Null until the plan stage decided, and always null for a chosen depth.
     */
    public ?ResearchDepth $ceiling = null;

    /**
     * The depth limit that ended the gathering, when one did: one of the
     * `ResearchBudget` LIMIT_ reasons. It travels to the report, so the
     * closing sentence can name the limit instead of a generic depth.
     */
    public ?string $limitHit = null;

    /**
     * A report file already written before this run was handed to a saved
     * task. New runs do not write one. Not stored: the resume reads it from
     * the hand-over message.
     *
     * @var array{path: string, type: string, local_path: string}|null
     */
    public ?array $reportFile = null;

    public function __construct(
        public readonly ResearchRunRef $ref,
        public ResearchStatus $status,
        public EvidenceLedger $ledger,
        public ResearchBudget $budget,
        public int $expectedSeq = 1,
        public int $checkpointSeq = 0,
        public ?ResearchOutcome $outcome = null,
        public ?\DateTimeImmutable $updatedAt = null,
    ) {
        $this->conversation = new LeadConversation();
        $this->spend = new ResearchSpend();
        $this->assertShape();
    }

    public static function open(ResearchRunRef $ref, ResearchBudget $budget, ?EvidenceLedger $ledger = null): self
    {
        return new self(
            $ref,
            ResearchStatus::Briefing,
            $ledger ?? new EvidenceLedger(),
            $budget,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toStorage(
        ?int $expectedSeq = null,
        ?int $checkpointSeq = null,
        ?\DateTimeImmutable $updatedAt = null,
        ?\DateTimeImmutable $expiresAt = null,
    ): array {
        $updated = $updatedAt ?? $this->updatedAt ?? $this->ref->createdAt;
        $expires = $expiresAt ?? $this->expiresAt;

        return [
            'id' => $this->ref->id,
            'user_id' => $this->ref->userId,
            'depth' => $this->ref->depth->value,
            'question' => $this->ref->question,
            'chat_id' => $this->ref->chatId,
            'created_at' => self::stamp($this->ref->createdAt),
            'updated_at' => self::stamp($updated),
            'expires_at' => null === $expires ? null : self::stamp($expires),
            'status' => $this->status->value,
            'expected_seq' => $expectedSeq ?? $this->expectedSeq,
            'checkpoint_seq' => $checkpointSeq ?? $this->checkpointSeq,
            'outcome' => $this->outcome?->toArray(),
            'ledger' => $this->ledger->toArray(),
            'budget' => $this->budget->export(),
            'parent' => $this->parent,
            'follow_up' => $this->followUp,
            'instruction' => $this->instruction,
            'prior_report' => $this->priorReport,
            'prior_checked' => $this->priorChecked,
            'idempotency_key' => $this->idempotencyKey,
            'strategy_hint' => $this->strategyHint,
            'conversation' => $this->conversation->toArray(),
            'questions' => $this->questions?->toArray(),
            'questions_asked' => $this->questionsAsked,
            'replies' => $this->replies,
            'saved_task_run_id' => $this->savedTaskRunId,
            'saved_task_node_id' => $this->savedTaskNodeId,
            'sources_on' => $this->sourcesOn,
            'knowledge_keys' => $this->knowledgeKeys,
            'hint' => $this->hint,
            'ceiling' => $this->ceiling?->value,
            'limit_hit' => $this->limitHit,
            'spend' => $this->spend->toArray(),
        ];
    }

    /**
     * The depth the mode and stop rules use: the ceiling once an automatic
     * run has one, standard while it has none, the chosen depth otherwise.
     */
    public function effectiveDepth(): ResearchDepth
    {
        if (ResearchDepth::Auto !== $this->ref->depth) {
            return $this->ref->depth;
        }

        return $this->ceiling ?? ResearchDepth::Standard;
    }

    public function encode(
        ?int $expectedSeq = null,
        ?int $checkpointSeq = null,
        ?\DateTimeImmutable $updatedAt = null,
        ?\DateTimeImmutable $expiresAt = null,
    ): string {
        return json_encode(
            $this->toStorage($expectedSeq, $checkpointSeq, $updatedAt, $expiresAt),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    public static function decode(string $json): ?self
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }

        try {
            return self::fromStorage($data);
        } catch (\InvalidArgumentException|\ValueError|\DateMalformedStringException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromStorage(array $data): self
    {
        $depth = ResearchDepth::from((string) ($data['depth'] ?? ''));
        $ledger = EvidenceLedger::fromArray(is_array($data['ledger'] ?? null) ? $data['ledger'] : []);
        $budgetData = $data['budget'] ?? null;
        if (!is_array($budgetData)) {
            throw new \InvalidArgumentException('A research budget is incomplete.');
        }
        $outcome = null;
        if (isset($data['outcome']) && is_array($data['outcome'])) {
            $outcome = ResearchOutcome::fromArray($data['outcome']);
        }
        $chatId = $data['chat_id'] ?? null;
        $state = new self(
            new ResearchRunRef(
                (string) ($data['id'] ?? ''),
                (int) ($data['user_id'] ?? 0),
                $depth,
                (string) ($data['question'] ?? ''),
                is_numeric($chatId) ? (int) $chatId : null,
                new \DateTimeImmutable((string) ($data['created_at'] ?? '')),
            ),
            ResearchStatus::from((string) ($data['status'] ?? '')),
            $ledger,
            ResearchBudget::fromExport($depth, $budgetData),
            (int) ($data['expected_seq'] ?? 0),
            (int) ($data['checkpoint_seq'] ?? -1),
            $outcome,
            new \DateTimeImmutable((string) ($data['updated_at'] ?? '')),
        );
        $expiresAt = $data['expires_at'] ?? null;
        if (is_string($expiresAt) && '' !== $expiresAt) {
            $state->expiresAt = new \DateTimeImmutable($expiresAt);
        }
        $parent = $data['parent'] ?? null;
        $state->parent = is_string($parent) && ResearchIds::isValid($parent) ? $parent : null;
        $followUp = $data['follow_up'] ?? null;
        $state->followUp = is_string($followUp) && in_array($followUp, ResearchFollowUp::KINDS, true) ? $followUp : null;
        $instruction = $data['instruction'] ?? '';
        $state->instruction = is_string($instruction) ? $instruction : '';
        $prior = $data['prior_report'] ?? null;
        $state->priorReport = is_string($prior) && '' !== trim($prior) ? $prior : null;
        $state->priorChecked = true === ($data['prior_checked'] ?? false);
        $idempotency = $data['idempotency_key'] ?? null;
        $state->idempotencyKey = is_string($idempotency) && '' !== $idempotency ? $idempotency : null;
        $state->strategyHint = true === ($data['strategy_hint'] ?? false);
        $conversation = $data['conversation'] ?? null;
        if (is_array($conversation)) {
            $state->conversation = LeadConversation::fromArray($conversation);
        }
        $questions = $data['questions'] ?? null;
        if (is_array($questions)) {
            $state->questions = ResearchQuestions::fromArray($questions);
        }
        $asked = $data['questions_asked'] ?? 0;
        $state->questionsAsked = is_numeric($asked) ? max(0, (int) $asked) : 0;
        $state->replies = self::replies($data['replies'] ?? null);
        $taskRun = $data['saved_task_run_id'] ?? null;
        $state->savedTaskRunId = is_numeric($taskRun) && (int) $taskRun > 0 ? (int) $taskRun : null;
        $taskNode = $data['saved_task_node_id'] ?? null;
        $state->savedTaskNodeId = is_string($taskNode) && '' !== $taskNode ? $taskNode : null;
        $sourcesOn = $data['sources_on'] ?? 'web';
        $state->sourcesOn = is_string($sourcesOn) && '' !== $sourcesOn ? $sourcesOn : 'web';
        $state->knowledgeKeys = self::knowledgeKeys($data['knowledge_keys'] ?? null);
        $hint = $data['hint'] ?? null;
        $state->hint = is_string($hint) && in_array($hint, [ResearchRequest::HINT_BRIEF, ResearchRequest::HINT_DEEPER], true) ? $hint : null;
        $ceiling = $data['ceiling'] ?? null;
        $state->ceiling = is_string($ceiling) ? ResearchDepth::tryFrom($ceiling) : null;
        $limitHit = $data['limit_hit'] ?? null;
        $state->limitHit = is_string($limitHit) && in_array($limitHit, ResearchBudget::LIMIT_REASONS, true) ? $limitHit : null;
        $state->spend = ResearchSpend::fromArray($data['spend'] ?? null);

        return $state;
    }

    /**
     * Remembers the first limit that ended the gathering. Without a named
     * reason the budget says which one is spent; a reserve the stages keep
     * for the writer names its own before it is fully spent.
     */
    public function noteLimitHit(?string $reason = null): void
    {
        if (null !== $reason && !in_array($reason, ResearchBudget::LIMIT_REASONS, true)) {
            return;
        }
        $this->limitHit ??= $reason ?? $this->budget->exhaustedReason();
    }

    public function advance(ResearchStatus $status): void
    {
        if ($status->isTerminal()) {
            throw new \InvalidArgumentException('A running research step cannot finish the run.');
        }
        $this->status = $status;
        $this->assertShape();
    }

    public function finish(ResearchStatus $status, ResearchOutcome $outcome): void
    {
        if (!$status->isTerminal()) {
            throw new \InvalidArgumentException('A finished research run needs an outcome, and a running one does not.');
        }
        $this->status = $status;
        $this->outcome = $outcome;
        $this->assertShape();
    }

    public function runId(): string
    {
        return $this->ref->id;
    }

    public function expectedSeq(): int
    {
        return $this->expectedSeq;
    }

    public function checkpointSeq(): int
    {
        return $this->checkpointSeq;
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    public function updatedAt(): int
    {
        return ($this->updatedAt ?? $this->ref->createdAt)->getTimestamp();
    }

    public function stored(int $expectedSeq, int $checkpointSeq, int $now, ?int $expiresAt): string
    {
        $this->assertShape();

        return $this->encode($expectedSeq, $checkpointSeq, self::utc($now), null === $expiresAt ? null : self::utc($expiresAt));
    }

    public function checkpointed(int $expectedSeq, int $checkpointSeq, int $now, ?int $expiresAt): void
    {
        $this->checkpointSeq = $checkpointSeq;
        $this->expectedSeq = $expectedSeq;
        $this->updatedAt = self::utc($now);
        $this->expiresAt = null === $expiresAt ? null : self::utc($expiresAt);
        $this->assertShape();
    }

    public function assertShape(): void
    {
        $finished = $this->status->isTerminal();
        if ($finished !== (null !== $this->outcome)) {
            throw new \InvalidArgumentException('A finished research run needs an outcome, and a running one does not.');
        }
        if ($this->expectedSeq < 1 || $this->checkpointSeq !== $this->expectedSeq - 1) {
            throw new \InvalidArgumentException('Research progress is inconsistent.');
        }
    }

    /**
     * @return list<array{question: string, answer: string}>
     */
    private static function replies(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $replies = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['question'] ?? null) || !is_string($row['answer'] ?? null)) {
                continue;
            }
            $replies[] = ['question' => $row['question'], 'answer' => $row['answer']];
        }

        return $replies;
    }

    /**
     * @return list<string>
     */
    private static function knowledgeKeys(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $keys = [];
        foreach ($rows as $row) {
            if (is_string($row) && '' !== $row) {
                $keys[] = $row;
            }
        }

        return $keys;
    }

    private static function utc(int $unix): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@'.$unix))->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function stamp(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }
}
