<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Service\Project\Board\ProjectBoardDispatcher;
use App\Service\Run\RunClaim;
use App\Service\Run\RunClaimLost;
use App\Service\Run\RunStoreUnavailable;
use App\Service\Tool\Execution\ToolLimits;

/**
 * One unit of a chat run: re-check who and what the run may use, run the
 * tool calls of the last model answer, then make one model call.
 *
 * Before the paid call it reads the stop flag, the cost limit and circle
 * detection; a limit turns the call into the wrap-up, and so does a circle
 * the run could not leave after its one fresh start ({@see ChatRunSecondTry}).
 * A stop also ends the call while the model writes ({@see ChatRunStopped}).
 * A transcript near the model's window is folded into notes first, in a
 * unit of its own ({@see TranscriptCompactor}).
 * A write that needs approval parks the run; nothing here approves it.
 * A call that acts is stored as begun before it runs and with its result
 * after it, so a unit that takes over from a lost worker never repeats it.
 */
final readonly class ChatRunStep
{
    /**
     * The note after the run's own wait. What the model wrote before it was
     * streamed and stays in the answer, so the answer after it only adds.
     */
    public const MEDIA_ENDED = "The pictures, films and speech you started have ended. Use them for the person's request if it needs them, then answer. The person already read what you wrote before this: add only what is new, never repeat it, and no line that the files are ready now or where they show.";

    public const UNIT = 'step';

    /** Said for a declined and for an expired approval alike, so it claims neither. */
    public const DECLINED = 'The person did not approve this action, and its approval card is closed: nothing is waiting for them now. Do not try it again in this run, and never tell the person to confirm or approve something. If they still want the action, they ask for it again in the chat. Do not state a rule about when approval is needed, such as "every time": the card itself shows the person their choices, and some cards offer "Always allow".';

    /** Text of a reply that counts as a written answer at the cost limit. */
    private const MIN_ANSWER_CHARS = 500;

    private ChatRunAnswer $answers;
    private ChatRunCostGuard $cost;
    private ChatRunStallDetector $stall;
    private TranscriptCompactor $compactor;
    private ChatRunQuestionStep $questions;

    public function __construct(
        private ChatRunWorld $world,
        private ChatRunModel $model,
        ChatRunBudget $budget,
        private ChatRunToolbox $tools,
        private ChatRunEvents $events,
        ChatRunLoopLimits $limits,
        ?ProjectBoardDispatcher $projectBoard = null,
    ) {
        $this->answers = new ChatRunAnswer($events, ChatRunProfile::limits()->maxToolsPerTurn);
        $this->cost = new ChatRunCostGuard($budget, $limits);
        $this->stall = new ChatRunStallDetector($limits);
        $this->compactor = new TranscriptCompactor($model, $events, $limits);
        $this->questions = new ChatRunQuestionStep($events, $projectBoard);
    }

    /**
     * @return string|null the next unit, or null when the run ended or waits
     *
     * @throws RunClaimLost when another worker took the unit over
     */
    public function run(ChatRunState $state, RunClaim $claim): ?string
    {
        $said = mb_strlen($state->said);
        $this->takeOver($state);
        try {
            return $this->work($state, $claim);
        } catch (ChatRunStopped $stop) {
            // A unit that is no longer ours is not ours to end.
            $claim->keep();
            $this->answers->stopped($state, mb_substr($state->said, $said), $stop);

            return null;
        }
    }

    /**
     * @throws ChatRunStopped when the person stopped the run during a model call
     * @throws RunClaimLost
     */
    private function work(ChatRunState $state, RunClaim $claim): ?string
    {
        $scope = $this->world->resolve($state);
        if ($scope instanceof ChatRunEnd) {
            $this->answers->end($state, $scope);

            return null;
        }
        $state->filesFirst = $state->filesFirst || null !== $scope->project;
        if (!$this->runPending($state, $scope, $claim)) {
            return null;
        }
        if ($claim->cancelled()) {
            $this->answers->end($state, ChatRunEnd::StoppedByUser);

            return null;
        }
        if (ChatRunState::MODE_WRAP_UP !== $state->mode) {
            if (!$this->guard($state, $scope)) {
                return null;
            }
            if (ChatRunState::MODE_FREE === $state->mode && $this->compactor->due($state, self::fixed($state, $scope))) {
                $claim->keep();

                return $this->compact($state, $scope);
            }
        }
        $claim->keep();

        return $this->call($state, $scope, $claim);
    }

    /**
     * A worker that was lost right after it asked for an approval ran
     * nothing: the call waits for the card that is already there, and a
     * person who answered it meanwhile is not asked again.
     */
    private function takeOver(ChatRunState $state): void
    {
        $asked = null === $state->began || isset($state->pending[0]['approval']) ? null : $this->tools->asked($state);
        if (null !== $asked && [] !== $state->pending) {
            $state->pending[0]['approval'] = $state->lastApproval = $asked;
            $state->began = null;
        }
    }

    /** The run was asked to stop before this unit began. */
    public function stop(ChatRunState $state): void
    {
        $this->takeOver($state);
        $this->answers->end($state, ChatRunEnd::StoppedByUser);
    }

    /** The unit was lost twice: end the run as interrupted, keeping what it has. */
    public function interrupt(ChatRunState $state): void
    {
        $this->takeOver($state);
        $this->answers->end($state, ChatRunEnd::WorkerLost);
    }

    /**
     * The cost limit first, then circle detection, which only watches working steps.
     *
     * @return bool false when the run ended here without another call
     */
    private function guard(ChatRunState $state, ChatRunScope $scope): bool
    {
        $check = $this->cost->check($state, $scope->user);
        $reason = $check->end;
        if (ChatRunEnd::BudgetUsed === $reason) {
            $this->answers->end($state, ChatRunEnd::BudgetUsed);

            return false;
        }
        if (null === $reason && $check->nearlyUsed && !$state->budgetNudged) {
            $state->budgetNudged = true;
            $state->messages[] = ['role' => 'user', 'content' => ChatRunCostGuard::note($state->shared)];
        }
        if (null === $reason && ChatRunState::MODE_FREE === $state->mode && $this->stall->check($state, $this->events)) {
            if (ChatRunSecondTry::left($state)) {
                ChatRunSecondTry::begin($state, ChatRunEnd::Circling, $this->events);
            } else {
                $reason = ChatRunEnd::Circling;
            }
        }
        if (null !== $reason) {
            // Only the question what the answer lacks was left: it stands in the chat, so the run is done.
            $answer = ChatRunState::MODE_FINISH === $state->mode ? ChatRunFinish::written($state) : null;
            if (null !== $answer) {
                $this->answers->end($state, ChatRunEnd::Finished, $answer);

                return false;
            }
            ChatRunWrapUp::begin($state, $reason, $this->events);
            // The last reply was already a written answer: deliver it, not a wrap-up call that repeats it.
            $written = ChatRunEnd::Circling !== $reason ? self::writtenAnswer($state) : null;
            $answer = null === $written ? null : ChatRunWrapUp::answer($state, $reason, $written);
            if (null !== $answer) {
                $this->answers->end($state, $reason, $answer);

                return false;
            }
        }

        return true;
    }

    /**
     * The transcript is near the window: fold the older steps into notes in
     * this unit, and make the next call in the next one, after the guards ran
     * again on the cost the compaction added. When the notes cannot be
     * written the older steps are dropped instead and the run goes on; it
     * wraps up only when there is nothing older left to drop.
     */
    private function compact(ChatRunState $state, ChatRunScope $scope): string
    {
        $system = self::fixed($state, $scope);
        if (!$this->compactor->compact($state, $system) && !$this->compactor->drop($state, $system)) {
            ChatRunWrapUp::begin($state, ChatRunEnd::ContextFull, $this->events);
        }
        // The request to finish up may be among the folded steps: the guard says it again if it still holds.
        $state->budgetNudged = false;

        return self::UNIT;
    }

    /** What every call of the run sends besides its transcript, for the room it takes: the system prompt and the project as it is now. */
    private static function fixed(ChatRunState $state, ChatRunScope $scope): string
    {
        return ChatLoopPrompt::system($state, $scope).(ChatLoopPrompt::projectNow($state, $scope) ?? '');
    }

    private function call(ChatRunState $state, ChatRunScope $scope, RunClaim $claim): ?string
    {
        // The wrap-up opens with its own reason, so the note that asks for one stays out of that call.
        $transcript = ChatRunState::MODE_WRAP_UP === $state->mode ? ChatRunCostGuard::withoutNote($state->messages) : $state->messages;
        $messages = [['role' => 'system', 'content' => ChatLoopPrompt::system($state, $scope)], ...$transcript];
        $project = ChatLoopPrompt::projectNow($state, $scope);
        if (null !== $project) {
            // Read for this call and never stored: the system prompt keeps the bytes of the turn's first call.
            $messages[] = ['role' => 'user', 'content' => $project];
            // The next call has its new messages where this note stands.
            $state->promptChanged();
        }
        // The same tools on every call but the wrap-up: others would lose the cached transcript.
        [$tools, $choice] = ChatRunState::MODE_WRAP_UP === $state->mode
            ? [[], null]
            : [[...$this->tools->declarations($scope, $state->opened), ChatLoopTools::updatePlan(), ChatRunQuestions::declaration()], 'auto'];
        $request = match ($state->mode) {
            ChatRunState::MODE_FINISH => ChatRunFinish::request($state),
            ChatRunState::MODE_WRAP_UP => ChatRunWrapUp::instruction($state->wrapUp ?? ChatRunEnd::PayerEmpty, $state->shared),
            default => null,
        };
        if (null !== $request) {
            $messages[] = ['role' => 'user', 'content' => $request];
        }
        $began = $this->events->append($state->runId, ChatRunEvents::STEP, ['step' => $state->steps + 1]);
        // A reply that may only say that nothing is missing is not shown as it comes, and neither is the wrap-up.
        $shown = ChatRunState::MODE_FREE === $state->mode
            || (ChatRunState::MODE_FINISH === $state->mode && null === ChatRunFinish::written($state));
        $speaker = $shown ? new ChatRunSpeaker($this->events, $state, $claim, $began) : null;
        $reply = null;
        try {
            $reply = $this->model->call($state, $messages, $tools, $choice, $speaker);
        } catch (ChatRunModelFailed) {
            // Told below, unless the unit is no longer ours to end.
        } finally {
            // Asked first: the speaker of a lost unit keeps its last words to itself.
            $held = $claim->held();
            $speaker?->close();
        }
        if (!$held) {
            throw new RunClaimLost($state->runId);
        }
        if (null === $reply) {
            return $this->answers->failed($state);
        }
        $this->narrate($state, $reply, $shown);

        return $this->answers->apply($state, $reply);
    }

    /**
     * What the step list keeps of a model answer: the thought, and a sentence
     * written before a tool call. Text written while the run only waits for
     * its media is answer, not a sentence between steps: what it wrote while
     * a film renders (a story, a plan) stays in the answer. So does the answer
     * written in the reply that ticks the last item of the plan, and every
     * text that ends the run: the chat takes the sentences of the list out of
     * the answer.
     */
    private function narrate(ChatRunState $state, ChatRunReply $reply, bool $shown): void
    {
        $step = $state->steps + 1;
        if ($reply->thoughtMs > 0 || '' !== trim($reply->thought)) {
            $this->events->append($state->runId, ChatRunEvents::THOUGHT, ChatRunStepDetail::thought($step, $reply->thoughtMs, $reply->thought));
        }
        $onlyWaits = [] === array_diff(array_column($reply->toolCalls, 'name'), [ChatRunMedia::WAIT]);
        $isAnswer = ChatRunState::MODE_FINISH === $state->mode ? !ChatRunFinish::worksOn($state, $reply) : ChatRunFinish::answersWith($reply);
        if ($shown && [] !== $reply->toolCalls && !$onlyWaits && '' !== trim($reply->content) && !$isAnswer) {
            $this->events->append($state->runId, ChatRunEvents::SAID, ChatRunStepDetail::said($step, $reply->content));
        }
    }

    /**
     * Runs the calls the last model answer left, in order.
     *
     * @return bool false when the run now waits for an approval or media, or ended
     *
     * @throws RunClaimLost        when another worker took the unit over
     * @throws RunStoreUnavailable when a call that acts cannot be stored as begun: it does not run
     */
    private function runPending(ChatRunState $state, ChatRunScope $scope, RunClaim $claim): bool
    {
        while ([] !== $state->pending) {
            if ($claim->cancelled()) {
                $this->answers->end($state, ChatRunEnd::StoppedByUser);

                return false;
            }
            $call = $state->pending[0];
            if (ChatRunQuestions::NAME === $call['name']) {
                if (!$this->questions->settle($state)) {
                    return false;
                }
                continue;
            }
            $began = hrtime(true);
            $decision = $call['decision'] ?? null;
            if (null === $decision && isset($call['approval'])) {
                return $this->awaitApproval($state, $call['name']);
            }
            if (null === $decision) {
                // Kept with the call: it may wait for its card, and the step list says what was sent.
                $call['args'] = $state->pending[0]['args'] = $this->tools->sentArgs($scope, $state, $call);
            }
            $lost = $state->began === $call['id'];
            $acts = !$lost && ChatRunState::DECISION_REJECTED !== $decision && $this->tools->acts($scope, $call['name']);
            if (!$lost && ChatRunState::DECISION_APPROVED === $decision) {
                // The call was named before it waited; its list cleared then. Name it again while it runs.
                $this->events->append($state->runId, ChatRunEvents::TOOL_CALL, ['tool' => $call['name']]);
            }
            if ($acts) {
                self::storeBegun($state, $call['id'], $claim);
            }
            $result = match (true) {
                $lost => $this->tools->lost($scope, $state, $call['name'], $call['approval'] ?? null),
                ChatRunState::DECISION_REJECTED === $decision => $this->tools->declined($scope, $call['name'], ChatRunRejectNote::told($call['note'] ?? null)),
                ChatRunState::DECISION_APPROVED === $decision => $this->tools->run($scope, $state, $call, $call['approval'] ?? null),
                default => $this->fresh($state, $scope, $call),
            };
            $state->began = null;
            if ($result->waitsOnMedia()) {
                $state->waitForMedia();
                $this->events->append($state->runId, ChatRunEvents::WAITING, ['reason' => ChatRunState::WAIT_MEDIA, 'tool' => $call['name']]);

                return false;
            }
            if ($result->waits()) {
                $state->pending[0]['approval'] = $state->lastApproval = (int) $result->approvalId;

                return $this->awaitApproval($state, $call['name']);
            }
            $this->record($state, $call, $result);
            $this->stall->record($state, $call, $result);
            array_shift($state->pending);
            if (!$this->tools->isRead($call['name'])) {
                self::storeDone($state, $claim);
            }
            $this->events->append($state->runId, ChatRunEvents::TOOL_RESULT, ChatRunStepDetail::tool($call, $result, intdiv(hrtime(true) - $began, 1_000_000)));
            $claim->keep();
        }
        $this->stall->endStep($state);

        return true;
    }

    /** @return false the unit ends here */
    private function awaitApproval(ChatRunState $state, string $tool): false
    {
        $state->waitForApproval();
        $this->events->append($state->runId, ChatRunEvents::WAITING, ['reason' => ChatRunState::WAIT_APPROVAL, 'tool' => $tool]);

        return false;
    }

    /**
     * Nothing may run between this and the call.
     *
     * @throws RunClaimLost        when another worker took the unit over
     * @throws RunStoreUnavailable when the store does not confirm it: the call must not run
     */
    private static function storeBegun(ChatRunState $state, string $callId, RunClaim $claim): void
    {
        $state->began = $callId;
        self::store($state, $claim);
    }

    /**
     * What a call did is stored at once. A store that stays away gets it with
     * the next write; until then the call stands there as begun.
     *
     * @throws RunClaimLost when another worker took the unit over
     */
    private static function storeDone(ChatRunState $state, RunClaim $claim): void
    {
        try {
            self::store($state, $claim);
        } catch (RunStoreUnavailable) {
        }
    }

    /**
     * A store that answered late may have written it all the same, so it is
     * asked once more: a short stall costs neither an action nor its result.
     *
     * @throws RunClaimLost
     * @throws RunStoreUnavailable
     */
    private static function store(ChatRunState $state, RunClaim $claim): void
    {
        try {
            $claim->save($state);
        } catch (RunStoreUnavailable) {
            $claim->save($state);
        }
    }

    /**
     * @param array{id: string, name: string, args: array<string, mixed>} $call
     */
    private function fresh(ChatRunState $state, ChatRunScope $scope, array $call): ChatToolResult
    {
        if ($this->tools->isRead($call['name'])) {
            $seen = $state->reads[self::hash($call)] ?? null;
            $content = null === $seen ? null : ($state->messages[$seen]['content'] ?? null);
            if (\is_string($content)) {
                // Already cut at its room when it was first recorded.
                return ChatToolResult::text($content)->within(mb_strlen($content));
            }
        }

        return $this->tools->run($scope, $state, $call);
    }

    /**
     * @param array{id: string, name: string, args: array<string, mixed>} $call
     */
    private function record(ChatRunState $state, array $call, ChatToolResult $result): void
    {
        $text = $result->text;
        $state->messages[] = ChatRunMedia::ownWait($call)
            ? ['role' => 'user', 'content' => self::MEDIA_ENDED."\n".ToolLimits::clamp($text)]
            : ['role' => 'tool', 'tool_call_id' => $call['id'], 'name' => $call['name'], 'content' => ToolLimits::clampTo($text, $result->room)];
        // A read that did not work or was declined is not kept: repeated, it would come back from here as one that worked.
        if ($this->tools->isRead($call['name']) && !$result->failed && !$result->declined) {
            $state->reads[self::hash($call)] = \count($state->messages) - 1;
        }
    }

    /**
     * The answer the model already wrote in its last reply: text of some
     * length with no tool call but a plan update. A short note before a
     * tool call is not one.
     */
    private static function writtenAnswer(ChatRunState $state): ?string
    {
        for ($i = \count($state->messages) - 1; $i >= 0; --$i) {
            $message = $state->messages[$i];
            if ('assistant' !== ($message['role'] ?? null)) {
                continue;
            }
            $text = \is_string($message['content'] ?? null) ? trim($message['content']) : '';
            foreach (\is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [] as $call) {
                if (!\is_array($call) || ChatLoopTools::UPDATE_PLAN !== ($call['function']['name'] ?? null)) {
                    return null;
                }
            }

            return mb_strlen($text) >= self::MIN_ANSWER_CHARS ? $text : null;
        }

        return null;
    }

    /**
     * @param array{id: string, name: string, args: array<string, mixed>} $call
     */
    private static function hash(array $call): string
    {
        $args = $call['args'];
        ksort($args);

        return 'r:'.sha1($call['name']."\n".json_encode($args, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
