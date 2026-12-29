<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Stream\VisibleAnswer;

/**
 * The last call of a run that worked off its plan: what it asks for, and
 * which text its reply makes the answer. The request stands behind the
 * transcript: several Claude models refuse a call that ends on their own
 * words.
 *
 * Many models write the answer as soon as the plan is done, and the person
 * reads it as it comes. Asked for the complete answer again, they wrote it a
 * second time below the first. So a run that wrote enough after its last
 * tool is asked only for what that text lacks, and an empty result means
 * that nothing does. A short sentence is no answer: then the complete one is
 * asked for, and an empty result is none.
 */
final class ChatRunFinish
{
    public const REQUEST = 'Every item of the plan is done. Call finish now with the complete final answer for the person.';
    public const JSON_REQUEST = 'Reply with only a JSON object {"result": "<the complete final answer>", "outcome": "done" or "partial"} and nothing else.';

    /** Said when the person already reads an answer; %s is how it begins. */
    private const REST_REQUEST = 'Every item of the plan is done. '.self::READ.' Call finish now. result is shown below that answer, so it holds only what the answer still lacks. Leave result empty when nothing is missing. Never repeat, reword or sum up the answer. '.self::OPEN_WORK;
    private const JSON_REST_REQUEST = 'Reply with only a JSON object {"result": "<only what is missing>", "outcome": "done" or "partial"} and nothing else. '.self::READ.' result is shown below that answer: leave it empty ("") when nothing is missing, and never repeat, reword or sum up the answer. '.self::OPEN_WORK;

    private const READ = 'The person already reads your answer: everything you wrote from "%s" on. A text before that which you wrote beside a tool call does not stand in it.';

    private const OPEN_WORK = 'Only when a step the person asked for is not done yet and needs a tool: leave result empty and set outcome to "partial", and you go on with your tools.';

    /** How much of the answer names it to the model. */
    private const BEGINNING_CHARS = 80;

    /** Calls after which the answer above them still stands: they make or send something of it and look nothing up. */
    private const KEEP_THE_ANSWER = [
        ChatLoopTools::UPDATE_PLAN,
        ChatRunDocuments::NAME,
        ChatRunPdfs::EXPORT,
        ChatRunPdfs::COMBINE,
        ChatRunKnowledge::NAME,
        ChatRunMedia::IMAGE,
        ChatRunMedia::VIDEO,
        ChatRunMedia::SPEECH,
        ChatRunMedia::WAIT,
        ...ChatRunSends::NAMES,
    ];

    /** Said once when the model asks for its tools back ({@see goesOn()}). */
    public const GO_ON = 'Go on with the step that is still open and call the tool for it. Do not try an action again that the person declined. When no tool can do the step, say so in one sentence. The person already reads your answer, so never repeat it.';

    /**
     * One reply shorter than this only announces the answer ("I have both
     * numbers and will sum them up now."). Several short ones do not add up
     * to an answer. A real answer below it is asked for again and stands
     * there twice: better than one that is missing.
     */
    private const MIN_WRITTEN_CHARS = 150;

    /** What the finish call says behind the transcript. It is sent once and not kept. */
    public static function request(ChatRunState $state): string
    {
        return self::ask($state, self::REQUEST, self::REST_REQUEST);
    }

    /** The same for a model that takes no required tool call. */
    public static function jsonRequest(ChatRunState $state): string
    {
        return self::ask($state, self::JSON_REQUEST, self::JSON_REST_REQUEST);
    }

    private static function ask(ChatRunState $state, string $complete, string $rest): string
    {
        $written = self::written($state);
        if (null === $written) {
            return $complete;
        }
        $beginning = trim((string) preg_replace('/\s+/u', ' ', mb_substr($written, 0, self::BEGINNING_CHARS)));

        return \sprintf($rest, $beginning);
    }

    /**
     * The answer a finish call or its JSON gives: its result, or the text
     * the person already reads when the result is empty. Null when there is
     * no answer in either.
     *
     * @param array<string, mixed> $args
     */
    public static function answer(ChatRunState $state, array $args): ?string
    {
        $result = ChatLoopTools::finishResult($args);
        if (null !== $result || !\is_string($args['result'] ?? null)) {
            return $result;
        }

        return self::written($state);
    }

    /**
     * Whether the model asks for its tools back: it ticked every item and
     * wrote a long text, but a step is still open. Not again while the
     * transcript holds the note, so a model that says so every time ends.
     *
     * @param array<string, mixed> $args
     */
    public static function goesOn(ChatRunState $state, array $args): bool
    {
        return 'partial' === ($args['outcome'] ?? null)
            && null === ChatLoopTools::finishResult($args)
            && null !== self::written($state)
            && !\in_array(self::GO_ON, array_column($state->messages, 'content'), true);
    }

    /**
     * Whether this reply writes the answer and ticks the last item. Its text
     * is the answer then, and no sentence between two steps: the chat takes
     * those out of the answer and shows them in the step list.
     */
    public static function answersWith(ChatRunReply $reply): bool
    {
        return self::isAnswer($reply->content, array_map(
            static fn (array $call): array => ['name' => $call['name'], 'args' => $call['args']],
            $reply->toolCalls,
        ));
    }

    /**
     * Whether the run can go straight to its finish call after this reply:
     * it only updated the plan, every item is done, the answer stands there
     * and no media is on its way. Asked freely once more, models wrote the
     * answer a second time.
     */
    public static function dueAfter(ChatRunState $state, ChatRunReply $reply): bool
    {
        return [ChatLoopTools::UPDATE_PLAN] === array_values(array_unique(array_column($reply->toolCalls, 'name')))
            && $state->planDone()
            && [] === ChatRunMediaBook::untold($state)
            && null !== self::written($state);
    }

    /**
     * The answer the person already reads: what the run said from its first
     * long reply after the last tool result on, or null without one. Only a
     * reply that is answer counts, by the same rule as for the step list
     * ({@see answersWith()}). Making a file of the answer or sending it
     * leaves it standing. What an earlier run wrote before the person asked to keep
     * going is not this run's answer.
     */
    public static function written(ChatRunState $state): ?string
    {
        $first = null;
        for ($i = \count($state->messages) - 1; $i >= $state->head; --$i) {
            $message = $state->messages[$i];
            $content = \is_string($message['content'] ?? null) ? $message['content'] : '';
            if ('user' === ($message['role'] ?? null) && str_starts_with($content, ChatRunContinuation::INSTRUCTION)) {
                break;
            }
            if ('assistant' !== ($message['role'] ?? null)) {
                continue;
            }
            $calls = self::callsOf($message);
            if ([] !== array_diff(array_column($calls, 'name'), self::KEEP_THE_ANSWER)) {
                break;
            }
            $first = self::isAnswer($content, $calls) ? VisibleAnswer::withoutReasoning($content) : $first;
        }
        // Read from what was said: a text that never reached the person cannot stand for the answer.
        $at = null === $first ? false : strrpos($state->said, $first);

        return false === $at ? null : rtrim(substr($state->said, $at));
    }

    /**
     * A long text with no call beside it, with one that only waits for
     * media, or with one that ticks every item of the plan.
     *
     * @param list<array{name: string, args: mixed}> $calls
     */
    private static function isAnswer(string $content, array $calls): bool
    {
        if (mb_strlen(VisibleAnswer::withoutReasoning($content)) < self::MIN_WRITTEN_CHARS) {
            return false;
        }
        $names = array_values(array_unique(array_column($calls, 'name')));
        if ([] === array_diff($names, [ChatRunMedia::WAIT])) {
            return true;
        }
        $last = $calls[\count($calls) - 1]['args'];
        $items = \is_array($last) ? ($last['items'] ?? null) : null;

        return [ChatLoopTools::UPDATE_PLAN] === $names
            && \is_array($items) && [] !== $items
            && array_all($items, static fn (mixed $item): bool => \is_array($item) && ChatRunState::PLAN_DONE === ($item['state'] ?? null));
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return list<array{name: string, args: mixed}>
     */
    private static function callsOf(array $message): array
    {
        $calls = [];
        foreach (\is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [] as $call) {
            $function = \is_array($call) && \is_array($call['function'] ?? null) ? $call['function'] : [];
            $calls[] = ['name' => (string) ($function['name'] ?? ''), 'args' => json_decode((string) ($function['arguments'] ?? ''), true)];
        }

        return $calls;
    }
}
