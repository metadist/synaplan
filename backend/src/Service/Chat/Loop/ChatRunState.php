<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Run\ShortLivedRunState;

/**
 * The checkpoint of one chat run: who it belongs to, the transcript the
 * model sees, the tool calls of the last model answer that still have to
 * run, the plan the model keeps, and how the run ended.
 *
 * The system prompt is not stored whole: the project part is resolved again
 * at every unit, so a chat moved out of its project loses it at once.
 *
 * @phpstan-import-type Options from ChatRunThinkingLevel
 */
final class ChatRunState implements ShortLivedRunState
{
    public const MODE_FREE = 'free';

    /** One more call once the plan is done and no clear answer stands there ({@see ChatRunFinish}). */
    public const MODE_FINISH = 'finish';

    /** One last call without tools that writes the result from what the run has (03 §1.3). */
    public const MODE_WRAP_UP = 'wrap_up';
    public const MODES = [self::MODE_FREE, self::MODE_FINISH, self::MODE_WRAP_UP];

    public const PLAN_PENDING = 'pending';
    public const PLAN_ACTIVE = 'in_progress';
    public const PLAN_DONE = 'done';
    public const PLAN_STATES = [self::PLAN_PENDING, self::PLAN_ACTIVE, self::PLAN_DONE];

    public const DECISION_APPROVED = 'approved';
    public const DECISION_REJECTED = 'rejected';

    public const WAIT_APPROVAL = 'approval';
    public const WAIT_QUESTION = 'question';

    /** The run waits for pictures, films or speech it started, or for room to start one. */
    public const WAIT_MEDIA = 'media';

    public ChatRunStatus $status = ChatRunStatus::Running;
    public ?ChatRunEnd $end = null;
    public ?string $waitReason = null;
    public ?string $answer = null;

    /** What the person already saw of this run, the first answer made in the request included. */
    public string $said = '';

    /**
     * The note under the answer, from the check before delivery or because an
     * approved action did not run ({@see ChatRunNotRun}): null until the check
     * ran, empty when there is nothing to note.
     */
    public ?string $note = null;
    public string $mode = self::MODE_FREE;
    public int $steps = 0;
    public int $costMicro = 0;

    /** The model tokens of this run, for the usage under its answer. */
    public int $tokens = 0;

    /**
     * What the streamed first call cost and used: the stream shows it under
     * the answer itself, so the run adds only the rest.
     */
    public int $streamedMicro = 0;
    public int $streamedTokens = 0;
    public int $nudges = 0;

    /** The dearest single model call of this run, in what the person is billed. */
    public int $dearestMicro = 0;

    /** The last model call: what it cost and how many characters it sent, for the cost estimate. */
    public int $lastCallMicro = 0;
    public int $lastCallChars = 0;

    /** The tokens the provider counted for its prompt; 0 when that is not known to stand at the start of the next one ({@see self::promptChanged()}). */
    public int $lastPromptTokens = 0;

    /** The model's price, fixed at the start; null for a model without one. */
    public ?ChatRunRates $rates = null;

    /** Whether the model was told once that the monthly budget is nearly used up. */
    public bool $budgetNudged = false;

    /** Why the run wraps up; set once, when the wrap-up call is asked for. */
    public ?ChatRunEnd $wrapUp = null;

    /**
     * What circle detection counts (03 §1.4): calls by their normalised
     * input, the results seen so far, steps in a row with nothing new, tool
     * errors in a row, whether the model was told once already, and whether
     * the step under way found something.
     *
     * @var array{calls: array<string, array{tool: string, n: int}>, seen: array<string, true>, stale: int, errors: int, nudged: bool, found: bool, ran: bool}
     */
    public array $stall = ChatRunStallDetector::EMPTY;

    /** The run gave itself its one fresh start ({@see ChatRunSecondTry}); the next dead end ends it. */
    public bool $retried = false;

    /** Model calls that failed in a row; a call that answers clears it. */
    public int $modelFailures = 0;

    /** The chat message the answer goes into, written before the run started. */
    public ?int $replyMessageId = null;

    /** Whether the memory step runs once the run has answered, as the turn decided ({@see ChatRunMemory}). */
    public bool $remembers = false;

    /**
     * The SHA-256 of the incognito session that started the run, or null.
     * An incognito run has no chat (chatId 0) and no stored messages: it
     * lives in Redis only, as long as its session keeps it alive.
     */
    public ?string $incognito = null;

    /**
     * An incognito run's "Use saved memories and knowledge", as its turn sent
     * it: every unit searches knowledge and the mailbox only while it is on
     * ({@see ChatRunScope::readsSaved()}).
     */
    public bool $savedContext = false;

    /** Whether several people wrote in the chat when the run began: a run that began before them does not go on there. */
    public bool $shared = false;

    /**
     * The run worked in a project chat, from its first call on: its files come
     * before the web until it ends, also when the chat leaves the project
     * meanwhile. What the run read there is still in it ({@see ChatRunFilesFirst}).
     */
    public bool $filesFirst = false;

    /** When the run started, Unix seconds; an incognito run has no row to keep it. */
    public int $startedAt = 0;

    /**
     * What the person typed for this run with a web address in it and no
     * message holds: on a card, or in an incognito chat ({@see \App\Service\Message\TypedAddresses}).
     *
     * @var list<string>
     */
    public array $typed = [];

    /** @var list<int> the files an incognito run shows under its answer; the tab reads them from the run */
    public array $shown = [];

    /** @var list<array<string, mixed>> the transcript after the system prompt */
    public array $messages = [];

    /**
     * @var list<array{id: string, name: string, args: array<string, mixed>, approval?: int, decision?: string, note?: string,
     *     questions?: list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}>,
     *     answers?: list<array{id: string, option: ?int, text: ?string, skipped: bool, options?: list<int>}>}>
     */
    public array $pending = [];

    /**
     * The id of the call that acts and has no result yet, stored before it
     * runs. A unit that finds it there took over from a lost worker: nobody
     * knows whether that call was carried out. It stays when the run ends.
     */
    public ?string $began = null;

    /** The last approval the run waited for: a newer one was asked for by a worker that was lost before it could say so. */
    public int $lastApproval = 0;

    /** @var list<array{text: string, state: string}> */
    public array $plan = [];

    /** @var array<string, int> a repeated read, by call hash, answered from the transcript */
    public array $reads = [];

    /** @var list<string> connected tools the model opened, whose schemas every later call declares */
    public array $opened = [];

    /** @var list<int> files whose picture the vision model already looked at in this run */
    public array $analyzed = [];

    /** @var list<int> files this run wrote itself; only these may be replaced by a corrected copy */
    public array $made = [];

    /**
     * The pictures, films and speech this run started, in order: the job, its
     * kind, a short label, and once it ended the file it made or why it did
     * not, and whether the model was told.
     *
     * @var list<array{job: string, kind: string, label: string, file?: int, error?: string, told?: bool}>
     */
    public array $media = [];

    /** @var array<int, array{to: int, step: int}> a file this run changed: the copy the change was written to, and the step that asked for it */
    public array $changed = [];

    /** @var array<int, string> copies this run had to build anew, with the name of the file each was made from ({@see ChatRunRebuilt}) */
    public array $builtAnew = [];

    /** @var list<string> files the run this one goes on from had built anew ({@see ChatRunRebuilt}) */
    public array $rebuilt = [];

    /**
     * How many messages at the start of the transcript are the conversation
     * the run started from (the chat history and the person's question). A
     * compaction keeps them word for word.
     */
    public int $head = 0;

    /** The model's context window in tokens, fixed at the start; null when the catalog has none. */
    public ?int $window = null;

    /** The most tokens one call of this run may write, thinking included; null leaves it to the provider. */
    public ?int $maxOutput = null;

    /** @var Options how much the model thinks in this run, as the turn's first call was sent; {@see ChatRunThinkingLevel::onCall()} */
    public array $thinking = [];

    /** The notes the older, folded part of the transcript became (03 §1.5); null before the first compaction. */
    public ?ChatRunNotes $notes = null;

    public int $compactions = 0;

    private int $expected = 1;
    private int $checkpoint = 0;
    private ?int $expiresAt = null;

    /**
     * @param list<array<string, mixed>> $messages
     */
    public function __construct(
        public readonly string $runId,
        public readonly int $userId,
        public readonly int $chatId,
        public readonly ?int $incomingMessageId,
        public readonly ?string $provider,
        public readonly ?string $model,
        public readonly string $locale,
        public readonly string $basePrompt,
        array $messages,
        private int $updated,
    ) {
        $this->messages = $messages;
    }

    public function runId(): string
    {
        return $this->runId;
    }

    public function expectedSeq(): int
    {
        return $this->expected;
    }

    public function checkpointSeq(): int
    {
        return $this->checkpoint;
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    public function updatedAt(): int
    {
        return $this->updated;
    }

    public function lifetimeSeconds(): ?int
    {
        return null === $this->incognito ? null : IncognitoSessions::LIFETIME_SECONDS;
    }

    public function expiresAt(): ?int
    {
        return $this->expiresAt;
    }

    public function stored(int $expectedSeq, int $checkpointSeq, int $now, ?int $expiresAt): string
    {
        return ChatRunCodec::encode($this, $expectedSeq, $checkpointSeq, $now, $expiresAt);
    }

    public function checkpointed(int $expectedSeq, int $checkpointSeq, int $now, ?int $expiresAt): void
    {
        $this->restore($expectedSeq, $checkpointSeq, $now, $expiresAt);
    }

    /** Used by the codec only: put the stored counters back. */
    public function restore(int $expectedSeq, int $checkpointSeq, int $updated, ?int $expiresAt): void
    {
        $this->expected = $expectedSeq;
        $this->checkpoint = $checkpointSeq;
        $this->updated = $updated;
        $this->expiresAt = $expiresAt;
    }

    public function finish(ChatRunEnd $end, ?string $answer = null): void
    {
        $this->status = $end->status();
        $this->end = $end;
        $this->waitReason = null;
        $this->pending = [];
        if (null !== $answer && '' !== trim($answer)) {
            $this->answer = $answer;
        }
    }

    public function waitForApproval(): void
    {
        $this->status = ChatRunStatus::Waiting;
        $this->waitReason = self::WAIT_APPROVAL;
    }

    /** The run asked the person something and does nothing until they answer. */
    public function waitForQuestion(): void
    {
        $this->status = ChatRunStatus::Waiting;
        $this->waitReason = self::WAIT_QUESTION;
    }

    /** The run waits for media it started; the job that ends wakes it, no person is asked. */
    public function waitForMedia(): void
    {
        $this->status = ChatRunStatus::Waiting;
        $this->waitReason = self::WAIT_MEDIA;
    }

    public function resume(): void
    {
        $this->status = ChatRunStatus::Running;
        $this->waitReason = null;
        // The wait may have been hours: what the provider still has cached is no longer known.
        $this->promptChanged();
    }

    /**
     * The next call no longer starts with the prompt of the last one, or
     * nobody knows whether the provider still has that cached. Asked only
     * for the bill of a stopped call ({@see ChatRunCostEstimate::promptSoFar()}).
     */
    public function promptChanged(): void
    {
        $this->lastPromptTokens = 0;
    }

    /** The approval the run waits for, or null. */
    public function awaitedApproval(): ?int
    {
        foreach ($this->pending as $call) {
            if (isset($call['approval']) && !isset($call['decision'])) {
                return $call['approval'];
            }
        }

        return null;
    }

    /** The approval of a call its person approved and that has not come back yet, or null. */
    public function approvedCall(): ?int
    {
        foreach ($this->pending as $call) {
            if (self::DECISION_APPROVED === ($call['decision'] ?? null)) {
                return $call['approval'] ?? null;
            }
        }

        return null;
    }

    /** Record the person's decision on the approval the run waits for. False when it waits for another one. */
    public function decide(int $approvalId, string $decision): bool
    {
        foreach ($this->pending as $i => $call) {
            if (($call['approval'] ?? null) === $approvalId && !isset($call['decision'])) {
                $this->pending[$i]['decision'] = $decision;

                return true;
            }
        }

        return false;
    }

    /** Keep the person's note on the call that waits for this approval. False when no call waits for it. */
    public function rejectNote(int $approvalId, string $note): bool
    {
        foreach ($this->pending as $i => $call) {
            if (($call['approval'] ?? null) === $approvalId && !isset($call['decision'])) {
                $this->pending[$i]['note'] = $note;

                return true;
            }
        }

        return false;
    }

    /** @return list<string> the plan items that are not done */
    public function openItems(): array
    {
        $open = [];
        foreach ($this->plan as $item) {
            if (self::PLAN_DONE !== $item['state']) {
                $open[] = $item['text'];
            }
        }

        return $open;
    }

    /** The run has a work list and every item on it is done. */
    public function planDone(): bool
    {
        return [] !== $this->plan && [] === $this->openItems();
    }

    /** The last text the model wrote, used when a run ends without a clean answer. */
    public function lastAssistantText(): ?string
    {
        for ($i = \count($this->messages) - 1; $i >= 0; --$i) {
            $message = $this->messages[$i];
            if ('assistant' === ($message['role'] ?? null) && \is_string($message['content'] ?? null) && '' !== trim($message['content'])) {
                return $message['content'];
            }
        }

        return null;
    }
}
