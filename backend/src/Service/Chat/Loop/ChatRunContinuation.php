<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\Run;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Service\Chat\Shared\ChatWriters;
use App\Service\Chat\Shared\SharedChatTurns;
use App\Service\Run\RunCheckpointStore;
use App\Service\Run\RunNotFound;
use App\Service\Run\RunStart;

/**
 * "Keep going": a new run that goes on where an ended one stopped. It starts
 * from the old run's transcript, notes and plan, writes into the same chat
 * message below what is already there, and is paid from the monthly budget
 * like any other run.
 *
 * Only the person who started the old run may ask, and only while they may
 * write in the chat; only for a run that was stopped, was interrupted, or gave
 * up without finishing, and that did not begin before others came into the
 * chat; only while that answer is still the end of the chat and nobody else is
 * being answered in it, and only once per run. Nothing is charged before the
 * button is pressed.
 */
final readonly class ChatRunContinuation
{
    /** @var list<ChatRunEnd> the ends after which the person may ask for more */
    public const ENDS = [
        ChatRunEnd::StoppedByUser,
        ChatRunEnd::WorkerLost,
        ChatRunEnd::ModelFailed,
        ChatRunEnd::Circling,
        ChatRunEnd::NoProgress,
        ChatRunEnd::ContextFull,
    ];

    public const INSTRUCTION = 'The person asked you to keep going. Continue this work from where it stopped. '
        .'Do not start over and do not repeat what you already wrote: write only what comes next.';

    public const DIFFERENTLY = ' Earlier you went in circles or made no progress, so take a different approach this time.';

    /** The result of a call the old run had not come to when it ended. */
    public const NOT_CARRIED_OUT = 'Not carried out: the run ended before this call. Make it again only if the work still needs it.';

    /** The result of a call a lost worker may have made without a trace. */
    public const MAY_HAVE_RUN = 'No result: the run broke off, and nobody knows whether this call was carried out. '
        .'If it sends, creates or changes something, do not simply make it again: find out whether it happened, or ask the person.';

    public const KEY = 'chat-continue-';

    /** The checkpoint is read a little before it expires, never in its last minutes. */
    private const MARGIN_SECONDS = 600;

    public function __construct(
        private ChatRunStore $store,
        private ChatRunRecords $records,
        private ChatRunStarter $starter,
        private RunRepository $runs,
        private MessageRepository $messages,
        private ChatWriters $writers,
        private SharedChatTurns $turns,
    ) {
    }

    /**
     * Whether the run's card offers "Keep going", read from the row alone.
     */
    public static function offered(?string $reason, ?int $finishedAt, bool $hasReply, int $now): bool
    {
        $end = null === $reason ? null : ChatRunEnd::tryFrom($reason);

        return $hasReply && null !== $finishedAt && \in_array($end, self::ENDS, true)
            && $now - $finishedAt < RunCheckpointStore::DEFAULT_RETENTION_HOURS * 3600 - self::MARGIN_SECONDS;
    }

    /**
     * @return string the id of the run that goes on
     *
     * @throws RunNotFound           when the run is not the caller's or does not exist
     * @throws ChatRunNotContinuable when it cannot go on
     * @throws ChatLoopOff           when the loop is switched off
     */
    public function open(string $runId, int $callerId): string
    {
        return $this->start($runId, $callerId)->runId;
    }

    /**
     * {@see open()}, and whether this call started the run or a repeated
     * call found the run an earlier one started.
     *
     * @throws RunNotFound           when the run is not the caller's or does not exist
     * @throws ChatRunNotContinuable when it cannot go on
     * @throws ChatLoopOff           when the loop is switched off
     */
    public function start(string $runId, int $callerId): RunStart
    {
        $run = $this->records->forCaller($runId, $callerId) ?? throw new RunNotFound($runId);
        $old = $this->store->load($runId);
        if (null === $old || !$old->isTerminal() || !\in_array($old->end, self::ENDS, true) || $old->userId !== $run->getUserId()) {
            throw new ChatRunNotContinuable($runId);
        }
        $reply = $this->reply($old) ?? throw new ChatRunNotContinuable($runId);
        if (!$this->writers->mayGoOn($reply->getChat(), $old->userId, $old->shared)) {
            throw new ChatRunNotContinuable($runId);
        }
        if ($this->busy($callerId, $old->chatId) || $this->messages->hasInboundAfter($old->chatId, (int) $reply->getId()) || !$this->turns->mayGoOn($reply->getChat())) {
            throw new ChatRunNotContinuable($runId);
        }

        $start = $this->starter->start(new ChatRunRequest(
            $old->userId,
            $callerId,
            $old->chatId,
            $old->incomingMessageId,
            new ChatRunPrompt($old->provider, $old->model, $old->locale, $old->basePrompt, self::transcript($old, $this->store->brokeOff($old)), $old->rates, new ChatRunTokenLimits($old->window, $old->maxOutput, $old->thinking), shared: $old->shared),
            $run->getJob(),
            self::KEY.$runId,
            null,
            $old->replyMessageId,
            $old,
        ));
        if ($start->opened) {
            // The message names the run that works on it now; the old run's card is gone with that.
            $reply->setStatus('processing')->setMeta(ChatRunDelivery::META, $start->runId);
            if ($old->shared) {
                $reply->setMeta(MessageMeta::KEY_STOOD_BEFORE, '1');
            }
            $this->messages->flush();
        }

        return $start;
    }

    /**
     * What the new run takes over besides the transcript: the notes, the plan,
     * the opened tools, the media the transcript names (m1, m2, …), and what
     * the person already reads. The memory step
     * goes over only when the old run did not complete, so the person's
     * message is learned from once.
     */
    public static function carry(ChatRunState $state, ChatRunState $old): void
    {
        $state->remembers = $old->remembers && ChatRunStatus::Completed !== $old->status;
        $state->head = min($old->head, \count($state->messages));
        $state->notes = $old->notes;
        $state->plan = $old->plan;
        $state->opened = $old->opened;
        $state->media = $old->media;
        $state->analyzed = $old->analyzed;
        $state->compactions = $old->compactions;
        $state->said = ChatRunSpeaker::cap(ChatRunDelivery::kept($old));
        // An incognito answer shows its files from the run: the new run shows the old one's too.
        $state->shown = null === $state->incognito ? [] : $old->shown;
    }

    /**
     * The old transcript as the new run starts from it. The note that the
     * budget runs out is left out: the new run reads the budget as it is now.
     * The answer the old run delivered is added, and the request to keep
     * going closes it.
     *
     * @param bool $brokeOff the unit that ended the run was lost before ({@see ChatRunStore::brokeOff()})
     *
     * @return list<array<string, mixed>>
     */
    public static function transcript(ChatRunState $old, bool $brokeOff): array
    {
        $unanswered = $brokeOff || ChatRunEnd::WorkerLost === $old->end ? self::MAY_HAVE_RUN : self::NOT_CARRIED_OUT;
        $messages = self::answered(ChatRunCostGuard::withoutNote($old->messages), $old->head, $unanswered);
        if (null !== $old->answer && '' !== trim($old->answer)) {
            $messages[] = ['role' => 'assistant', 'content' => $old->answer];
        }
        $stuck = \in_array($old->end, [ChatRunEnd::Circling, ChatRunEnd::NoProgress], true);
        $messages[] = ['role' => 'user', 'content' => self::INSTRUCTION.($stuck ? self::DIFFERENTLY : '')];

        return $messages;
    }

    /**
     * The transcript with a result for every call of its last step. A call
     * the run did not come to gets $unanswered: a provider refuses a call
     * without its result, and without the step the new run would not know
     * what its other calls did, and send the same mail again.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array<string, mixed>>
     */
    private static function answered(array $messages, int $head, string $unanswered): array
    {
        for ($step = \count($messages) - 1; $step >= $head; --$step) {
            if ('assistant' === ($messages[$step]['role'] ?? null)) {
                break;
            }
        }
        if ($step < $head) {
            return $messages;
        }
        $end = $step + 1;
        $results = [];
        while ('tool' === ($messages[$end]['role'] ?? null)) {
            $results[] = $messages[$end]['tool_call_id'] ?? null;
            ++$end;
        }
        $open = [];
        foreach (\is_array($messages[$step]['tool_calls'] ?? null) ? $messages[$step]['tool_calls'] : [] as $call) {
            if (!\in_array($call['id'], $results, true)) {
                $open[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'name' => $call['function']['name'], 'content' => $unanswered];
            }
        }

        return [...\array_slice($messages, 0, $end), ...$open, ...\array_slice($messages, $end)];
    }

    /** The message the old run wrote into, while it is still that run's answer. */
    private function reply(ChatRunState $old): ?Message
    {
        $row = null === $old->replyMessageId ? null : $this->messages->find($old->replyMessageId);
        if (!$row instanceof Message || $row->getChatId() !== $old->chatId || Message::personOf($row) !== $old->userId
            || 'OUT' !== $row->getDirection() || $row->getMeta(ChatRunDelivery::META) !== $old->runId) {
            return null;
        }

        return $row;
    }

    /** Another run of the caller already works or waits in this chat. */
    private function busy(int $callerId, int $chatId): bool
    {
        foreach ($this->runs->chatsWithChatRunsIn($callerId, [Run::STATUS_QUEUED, Run::STATUS_RUNNING, Run::STATUS_WAITING]) as $row) {
            if ($row['chatId'] === $chatId) {
                return true;
            }
        }

        return false;
    }
}
