<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Run\RunKeys;
use App\Service\Run\RunService;
use App\Service\Run\RunStart;
use App\Service\Run\RunStoreUnavailable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Opens a chat run: the checkpoint, its `BRUNS` row, and the first unit on
 * the worker queue. A retry with the same idempotency key returns the run
 * the first call opened and pays nothing. Nothing starts while the loop is
 * off.
 */
final readonly class ChatRunStarter
{
    private RunService $runs;
    private ChatRunAnswer $answers;

    public function __construct(
        ChatRunStore $store,
        MessengerChatRunUnitBus $bus,
        private ChatRunRecords $records,
        private ChatRunEvents $events,
        private ChatLoopConfig $config,
        private ClockInterface $clock,
        RunKeys $keys,
        LoggerInterface $logger,
    ) {
        $this->runs = new RunService($keys, $store->runs(), $bus, $clock, $logger);
        $this->answers = new ChatRunAnswer($events, ChatRunProfile::limits()->maxToolsPerTurn);
    }

    /**
     * @throws ChatLoopOff when the loop is switched off
     */
    public function start(ChatRunRequest $request): RunStart
    {
        if (!$this->config->allows($request->userId)) {
            throw new ChatLoopOff();
        }
        $row = null;
        $seeded = null;
        try {
            $start = $this->open($request, $row, $seeded);
        } catch (\Throwable $e) {
            // The run was not opened: its row must not stay "running".
            if (null !== $row) {
                $this->records->abandon($row);
            }

            throw $e;
        }
        if ($start->opened) {
            try {
                $this->events->append($start->runId, ChatRunEvents::STARTED, ['chat_id' => $request->chatId]);
                $this->announce($start->runId, $seeded, $request->first, null !== $request->continues);
            } catch (RunStoreUnavailable) {
                // The run exists and will answer: only the first lines of its step list are missing.
            }
        }

        return $start;
    }

    public function stop(string $runId): void
    {
        $this->runs->stop($runId);
    }

    /**
     * @param-out string|null       $row    the run whose row this call wrote
     * @param-out ChatRunState|null $seeded the new run, when it took over a first answer or an ended run
     */
    private function open(ChatRunRequest $request, ?string &$row, ?ChatRunState &$seeded): RunStart
    {
        // An incognito start key lives no longer than its session.
        $keySeconds = null !== $request->prompt->incognito ? IncognitoSessions::LIFETIME_SECONDS : RunService::IDEMPOTENCY_SECONDS;

        return $this->runs->start($request->userId, $request->idempotencyKey, ChatRunStep::UNIT, function (string $runId) use ($request, &$row, &$seeded): ChatRunState {
            $state = new ChatRunState(
                $runId,
                $request->userId,
                $request->chatId,
                $request->incomingMessageId,
                $request->prompt->provider,
                $request->prompt->model,
                $request->prompt->locale,
                $request->prompt->basePrompt,
                $request->prompt->messages,
                $this->clock->now()->getTimestamp(),
            );
            $state->replyMessageId = $request->replyMessageId;
            $state->remembers = $request->prompt->remembers;
            $state->incognito = $request->prompt->incognito?->session;
            $state->savedContext = $request->prompt->incognito->savedContext ?? false;
            $state->typed = $request->prompt->incognito->typed ?? [];
            $state->shared = $request->prompt->shared;
            $state->startedAt = $this->clock->now()->getTimestamp();
            $state->rates = $request->prompt->rates;
            $state->window = $request->prompt->limits->window;
            $state->maxOutput = $request->prompt->limits->maxOutput;
            $state->thinking = $request->prompt->limits->thinking;
            $state->head = \count($request->prompt->messages);
            if (null !== $request->first) {
                $this->answers->seed($state, $request->first);
                $seeded = $state;
            }
            if (null !== $request->continues) {
                ChatRunContinuation::carry($state, $request->continues);
                $seeded = $state;
            }
            $this->records->open($state, $request->startedBy, $request->job, $request->idempotencyKey);
            $row = $runId;

            return $state;
        }, $keySeconds);
    }

    /** The thought, calls and plan of a first answer, or the plan a continued run took over, now that the run has its log. */
    private function announce(string $runId, ?ChatRunState $seeded, ?ChatRunReply $first, bool $continued): void
    {
        if (null === $seeded) {
            return;
        }
        if (null !== $first && ($first->thoughtMs > 0 || '' !== trim($first->thought))) {
            $this->events->append($runId, ChatRunEvents::THOUGHT, ChatRunStepDetail::thought(1, $first->thoughtMs, $first->thought));
        }
        // What a continued run took over is the answer so far, not a step of its own. So is a first text the run only has to finish.
        $said = null === $first ? '' : ChatRunAnswer::visible($first->content);
        if ('' !== trim($said) && !$continued && ChatRunState::MODE_FINISH !== $seeded->mode) {
            $this->events->append($runId, ChatRunEvents::SAID, ChatRunStepDetail::said(1, $said));
        }
        if ([] !== $seeded->plan) {
            $this->events->append($runId, ChatRunEvents::PLAN, ['items' => $seeded->plan]);
        }
        foreach ($seeded->pending as $call) {
            $this->events->append($runId, ChatRunEvents::TOOL_CALL, ['tool' => $call['name']]);
        }
    }
}
