<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Stream\VisibleAnswer;
use App\AI\Tool\TextToolProtocol;
use App\Service\Tool\Execution\ToolLimits;

/**
 * Reads one model answer of a chat run and moves the run on: queue its tool
 * calls, nudge a step without a tool while the plan is open, ask for the
 * answer once the plan is done and none stands there, or end the run.
 */
final readonly class ChatRunAnswer
{
    public const MAX_NUDGES = 5;

    /** Model calls that may fail in a row before the run ends. */
    public const MAX_MODEL_FAILURES = 2;

    public const EMPTY_REPLY = 'Your last reply was empty. Go on with the task: call the next tool, or write the answer.';

    /**
     * Said to a run whose first reply called no tool although the message
     * needs the web. Most such replies only announce the search. One that is
     * an answer came from memory: it stands in the step list alone, so the
     * model writes the whole answer.
     */
    public const NOT_SEARCHED = 'Your last reply called no tool, so nothing was looked up, but the person\'s message needs current information from the web. '
        .'The person sees that reply as a step of your work, not as the answer. Call web_search now, then write the complete answer from what you find. '
        .'When the search needs something only the person can say, such as a place, ask them with ask_user first. '
        .'Only when this conversation already holds the current information, write the complete answer from it without a search.';

    /** Replies in a row whose tool call could not be read, before the run answers with what it has. */
    public const MAX_REJECTED = 2;

    public function __construct(
        private ChatRunEvents $events,
        private int $maxToolsPerStep,
    ) {
    }

    /**
     * @return string|null the next unit, or null when the run ended
     */
    public function apply(ChatRunState $state, ChatRunReply $reply): ?string
    {
        ++$state->steps;
        $this->spent($state, $reply);

        if (self::endsBeforeMedia($state, $reply)) {
            $state->modelFailures = 0;

            return self::awaitMedia($state, $reply);
        }
        if (self::saidNothing($state, $reply)) {
            return $this->empty($state);
        }
        $state->modelFailures = 0;

        return match ($state->mode) {
            ChatRunState::MODE_WRAP_UP => $this->wrappedUp($state, self::visible($reply->content)),
            ChatRunState::MODE_FINISH => $this->finished($state, $reply),
            default => [] === $reply->toolCalls ? $this->noTool($state, $reply) : $this->toolCalls($state, $reply),
        };
    }

    /**
     * The provider refused or failed the call. It is tried once more in the
     * next unit; then the run ends, with the reason or, when only its last
     * words were asked for, with what stands there.
     *
     * The unit ends normally either way, so its checkpoint keeps the tool
     * results of this unit: a retry never runs a tool a second time.
     *
     * @return string|null the next unit, or null when the run ended
     */
    public function failed(ChatRunState $state): ?string
    {
        if (ChatRunState::MODE_WRAP_UP === $state->mode) {
            return $this->wrappedUp($state, null);
        }
        ++$state->modelFailures;
        if ($state->modelFailures >= self::MAX_MODEL_FAILURES) {
            ChatRunState::MODE_FINISH === $state->mode
                ? $this->end($state, ChatRunEnd::FinishFallback, ChatRunFinish::written($state) ?? $state->lastAssistantText())
                : $this->end($state, ChatRunEnd::ModelFailed);

            return null;
        }

        return ChatRunStep::UNIT;
    }

    /**
     * The person stopped the run while the model was writing. What it had
     * written stays in the answer, and in the transcript too, so a run that
     * goes on does not write it again.
     */
    public function stopped(ChatRunState $state, string $written, ChatRunStopped $stop): void
    {
        ++$state->steps;
        $state->costMicro += max(0, $stop->costMicro);
        $state->tokens += max(0, $stop->tokens);
        if ('' !== trim($written)) {
            $state->messages[] = ['role' => 'assistant', 'content' => trim($written)];
        }
        $this->end($state, ChatRunEnd::StoppedByUser);
    }

    /** A reply without a thinking block stays exactly as written. */
    public static function visible(string $content): string
    {
        return VisibleAnswer::containsReasoning($content) ? VisibleAnswer::withoutReasoning($content) : $content;
    }

    /**
     * A reply with no text and no tool call is no answer: the run would end
     * with nothing to show. It counts like a failed call: the model is told
     * once, and a second one in a row ends the run with the true reason.
     *
     * A run that already wrote to the person may end on an empty reply, but
     * not straight after a tool brought work back: what it wrote then was
     * about the step, and the results are still unanswered. A run that only
     * made media is done without a word: its files show under the answer.
     */
    private static function saidNothing(ChatRunState $state, ChatRunReply $reply): bool
    {
        if (ChatRunState::MODE_FINISH === $state->mode) {
            return !ChatRunFinish::worksOn($state, $reply) && null === ChatRunFinish::answer($state, $reply);
        }
        if (ChatRunState::MODE_FREE !== $state->mode || [] !== $reply->toolCalls || [] !== $state->plan) {
            return false;
        }

        return '' === trim(self::visible($reply->content))
            && ('' === trim($state->said) || self::workWaits($state))
            && !self::mediaAnswers($state);
    }

    /**
     * Whether the media the run made is its answer: it did nothing else, and
     * each call for a picture, film or speech has its file. A result of
     * another tool, a call that started nothing, and one that failed still
     * need words.
     */
    private static function mediaAnswers(ChatRunState $state): bool
    {
        if (!ChatRunMediaBook::allMade($state)) {
            return false;
        }
        $asked = 0;
        foreach (\array_slice($state->messages, $state->head) as $message) {
            foreach (\is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [] as $call) {
                $name = $call['function']['name'] ?? null;
                if (!\in_array($name, ChatRunMedia::NAMES, true)) {
                    return false;
                }
                $asked += ChatRunMedia::WAIT === $name ? 0 : 1;
            }
        }

        return $asked === \count($state->media);
    }

    /** Whether the transcript ends on the results of a tool other than the plan's own. */
    private static function workWaits(ChatRunState $state): bool
    {
        for ($i = \count($state->messages) - 1; $i >= 0; --$i) {
            $message = $state->messages[$i];
            if ('tool' === ($message['role'] ?? null)) {
                continue;
            }
            $calls = 'assistant' === ($message['role'] ?? null) && \is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];
            foreach ($calls as $call) {
                if (\is_array($call) && ChatLoopTools::UPDATE_PLAN !== ($call['function']['name'] ?? null)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    private function empty(ChatRunState $state): ?string
    {
        $next = $this->failed($state);
        if (null !== $next) {
            $state->messages[] = ['role' => 'user', 'content' => self::EMPTY_REPLY];
        }

        return $next;
    }

    public function end(ChatRunState $state, ChatRunEnd $end, ?string $answer = null): void
    {
        $call = $state->pending[0] ?? null;
        if (null !== $call && $call['id'] === $state->began) {
            // Its worker was lost in it and the run does not go on: the step list and every later turn say so.
            $this->events->append($state->runId, ChatRunEvents::TOOL_RESULT, ChatRunStepDetail::tool($call, ChatToolResult::unknown($state->locale), 0));
        }
        $state->finish($end, $answer);
        $this->events->append($state->runId, ChatRunEvents::ENDED, ['status' => $state->status->value, 'reason' => $end->value]);
    }

    /** The wrap-up call answered or failed: the run ends either way, with what it has. */
    private function wrappedUp(ChatRunState $state, ?string $text): null
    {
        $reason = $state->wrapUp ?? ChatRunEnd::PayerEmpty;
        $this->end($state, $reason, ChatRunWrapUp::answer($state, $reason, $text));

        return null;
    }

    private function spent(ChatRunState $state, ChatRunReply $reply): void
    {
        $cost = max(0, $reply->costMicro);
        $state->costMicro += $cost;
        $state->tokens += max(0, $reply->tokens);
        $state->dearestMicro = max($state->dearestMicro, $cost);
        // Before the reply joins the transcript: the size of what the call sent.
        $state->lastCallMicro = $cost;
        $state->lastCallChars = ChatRunCostEstimate::size($state);
        $state->lastPromptTokens = max(0, $reply->promptTokens);
    }

    private function noTool(ChatRunState $state, ChatRunReply $reply): ?string
    {
        // The stored answer is what was said: thinking in the text stays out, as it did from the stream.
        $answer = self::visible($reply->content);
        if ([] === $state->plan) {
            $this->end($state, ChatRunEnd::Answered, $answer);

            return null;
        }
        if ($state->budgetNudged && '' !== trim($answer)) {
            // Told to finish up: text without a tool call is the answer, not another step.
            $this->end($state, ChatRunEnd::Answered, $answer);

            return null;
        }
        if ('' !== trim($reply->content)) {
            $state->messages[] = ['role' => 'assistant', 'content' => $reply->content];
        }
        if ($state->planDone()) {
            // A model that does not stream said nothing yet: its reply is the answer then.
            $written = ChatRunFinish::written($state) ?? (ChatRunFinish::answersWith($reply) ? $answer : null);
            if (null !== $written) {
                $this->end($state, ChatRunEnd::Finished, $written);

                return null;
            }
            $state->mode = ChatRunState::MODE_FINISH;

            return ChatRunStep::UNIT;
        }
        ++$state->nudges;
        if ($state->nudges >= self::MAX_NUDGES) {
            if (ChatRunSecondTry::left($state)) {
                ChatRunSecondTry::begin($state, ChatRunEnd::NoProgress, $this->events);

                return ChatRunStep::UNIT;
            }
            $this->end($state, ChatRunEnd::NoProgress, $state->lastAssistantText());

            return null;
        }
        $open = $state->openItems();
        $state->messages[] = ['role' => 'user', 'content' => 'Continue with the next open item: '.$open[0].'. Use a tool, or update the plan when it is done.'];

        return ChatRunStep::UNIT;
    }

    /**
     * The first answer, made in the request before the run existed: queue its
     * calls, or, when it has none, ask for the search it owes. The run has no
     * event log yet, so nothing is announced here.
     */
    public function seed(ChatRunState $state, ChatRunReply $reply): void
    {
        ++$state->steps;
        $this->spent($state, $reply);
        $state->streamedMicro = max(0, $reply->costMicro);
        $state->streamedTokens = max(0, $reply->tokens);
        $state->filesFirst = $reply->inProject;
        if ([] === $reply->toolCalls) {
            // It is no part of the answer, so it is not added to what was said: only the step list keeps it.
            $state->messages[] = ['role' => 'assistant', 'content' => $reply->content];
            $state->messages[] = ['role' => 'user', 'content' => self::NOT_SEARCHED];

            return;
        }
        // The request streamed it already; the stored answer starts with it.
        $state->said = ChatRunSpeaker::cap(self::visible($reply->content));
        $this->toolCalls($state, $reply, false);
    }

    private function toolCalls(ChatRunState $state, ChatRunReply $reply, bool $announce = true): string
    {
        if (self::rejectedAgain($state, $reply)) {
            // The rule was said once: no third try, the run answers with what it has.
            if ('' !== trim($reply->content)) {
                $state->messages[] = ['role' => 'assistant', 'content' => $reply->content];
            }
            ChatRunWrapUp::begin($state, ChatRunEnd::Circling, $this->events);

            return ChatRunStep::UNIT;
        }
        $state->nudges = 0;
        $wire = [];
        foreach ($reply->toolCalls as $call) {
            $wire[] = [
                'id' => $call['id'],
                'type' => 'function',
                'function' => ['name' => $call['name'], 'arguments' => json_encode((object) $call['args'], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE)],
            ];
            if (isset($call['signature'])) {
                // Gemini refuses a follow-up whose function call lost its thought signature.
                $wire[\array_key_last($wire)]['thought_signature'] = $call['signature'];
            }
        }
        $state->messages[] = ['role' => 'assistant', 'content' => $reply->content, 'tool_calls' => $wire];
        foreach ($reply->toolCalls as $i => $call) {
            $answer = match (true) {
                $i >= $this->maxToolsPerStep => ToolLimits::SKIPPED_RESULT,
                ChatLoopTools::UPDATE_PLAN === $call['name'] => $this->plan($state, $call['args'], $announce),
                TextToolProtocol::REJECTED === $call['name'] => TextToolProtocol::rule($call['args']),
                default => null,
            };
            if (null === $answer) {
                $state->pending[] = ['id' => $call['id'], 'name' => $call['name'], 'args' => $call['args']];
                if ($announce) {
                    $this->events->append($state->runId, ChatRunEvents::TOOL_CALL, ['tool' => $call['name']]);
                }
                continue;
            }
            $state->messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'name' => $call['name'], 'content' => $answer];
        }
        if (ChatRunFinish::dueAfter($state, $reply)) {
            $state->mode = ChatRunState::MODE_FINISH;
        }

        return ChatRunStep::UNIT;
    }

    /**
     * A reply that would end the run while media it started is not done, or
     * done but not handed to the model: the run waits for it first. The model
     * then answers with the file_ids, and can still send or share the files.
     * A wrap-up never waits; its files still reach the answer.
     */
    private static function endsBeforeMedia(ChatRunState $state, ChatRunReply $reply): bool
    {
        if ([] === ChatRunMediaBook::untold($state)) {
            return false;
        }

        return match ($state->mode) {
            ChatRunState::MODE_FREE, ChatRunState::MODE_FINISH => [] === $reply->toolCalls,
            default => false,
        };
    }

    /**
     * Keeps the reply's text and queues the run's own wait for the media. It
     * is not a call of the model: its result reaches the model as a note.
     */
    private static function awaitMedia(ChatRunState $state, ChatRunReply $reply): string
    {
        if (ChatRunState::MODE_FINISH === $state->mode) {
            $state->mode = ChatRunState::MODE_FREE;
        }
        if ('' !== trim($reply->content)) {
            $state->messages[] = ['role' => 'assistant', 'content' => $reply->content];
        }
        $state->pending[] = ['id' => ChatRunMedia::OWN_WAIT.$state->steps, 'name' => ChatRunMedia::WAIT, 'args' => []];

        return ChatRunStep::UNIT;
    }

    /**
     * A reply with no call that can run, after the rule was already said
     * {@see self::MAX_REJECTED} times in a row. A call that ran in between
     * starts the count again: a long run may slip more than once.
     */
    private static function rejectedAgain(ChatRunState $state, ChatRunReply $reply): bool
    {
        $names = array_column($reply->toolCalls, 'name');
        if (!\in_array(TextToolProtocol::REJECTED, $names, true) || [] !== array_diff($names, [TextToolProtocol::REJECTED])) {
            return false;
        }
        $inARow = 0;
        for ($i = \count($state->messages) - 1; $i >= 0; --$i) {
            if ('tool' !== ($state->messages[$i]['role'] ?? null)) {
                continue;
            }
            if (TextToolProtocol::REJECTED !== ($state->messages[$i]['name'] ?? null)) {
                break;
            }
            ++$inARow;
        }

        return $inARow >= self::MAX_REJECTED;
    }

    /**
     * @param array<string, mixed> $args
     */
    private function plan(ChatRunState $state, array $args, bool $announce): string
    {
        $text = ChatLoopTools::applyPlan($state, $args);
        if ($announce) {
            $this->events->append($state->runId, ChatRunEvents::PLAN, ['items' => $state->plan]);
        }

        return $text;
    }

    /**
     * The reply to the request of {@see ChatRunFinish}: its text ends the run.
     * A tool it calls is a step that was still open: the run works on.
     */
    private function finished(ChatRunState $state, ChatRunReply $reply): ?string
    {
        if (ChatRunFinish::worksOn($state, $reply)) {
            $state->mode = ChatRunState::MODE_FREE;
            if (null !== ChatRunFinish::written($state)) {
                // Above the reply, where the request stood: a tool call has to be followed by its result.
                $state->messages[] = ['role' => 'user', 'content' => ChatRunFinish::GO_ON];
            }

            return $this->toolCalls($state, $reply);
        }
        $this->end($state, ChatRunEnd::Finished, ChatRunFinish::answer($state, $reply));

        return null;
    }
}
