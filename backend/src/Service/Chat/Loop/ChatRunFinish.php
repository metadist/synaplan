<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Stream\VisibleAnswer;

/**
 * How a run with a plan ends once every item of it is done.
 *
 * Most models write the answer then and stop: the person read it as it came,
 * and the run ends with it, like a run without a plan. Only when that is not
 * clear is the model asked once more. A short sentence ("I will sum this up
 * now.") is no answer, so the complete one is asked for. A long text beside
 * the last plan update is the answer or a remark on the work, so the model is
 * asked for what it still lacks, and says when that is nothing.
 *
 * That call is one like all before it, with the same tools and no forced
 * choice: other tools or a forced one would have the provider read the whole
 * transcript again at the full price instead of from its cache. The request
 * stands behind the transcript, is sent once and not kept.
 */
final class ChatRunFinish
{
    public const REQUEST = 'Every item of the plan is done. Write the complete final answer for the person now.';

    /** The one word that says nothing is missing. It is not shown. */
    public const COMPLETE = 'COMPLETE';

    /** Said when the person already reads an answer; %s is how it begins. */
    private const REST_REQUEST = 'Every item of the plan is done. The person already reads your answer: everything you wrote from "%s" on. A text before that which you wrote beside a tool call does not stand in it. '
        .'When the answer lacks nothing, reply with only the word '.self::COMPLETE.'. When it lacks something, write only that: it is shown below the answer. Never repeat, reword or sum up the answer. '
        .'Only when a step the person asked for is not done yet, go on with it and call the tool for it. Do not try an action again that the person declined.';

    /**
     * Stands in the transcript once the model works on after an answer: it
     * goes on from there and does not write that answer again.
     */
    public const GO_ON = 'A step was still open: go on with it. The person already reads the answer you wrote, so write only what is new and never repeat that answer.';

    /** Up to here a reply that names the one word somewhere says only that, and is no text for the person. */
    private const REMARK_CHARS = 100;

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

    /**
     * One reply shorter than this only announces the answer ("I have both
     * numbers and will sum them up now."). Several short ones do not add up
     * to an answer. A real answer below it is asked for again and stands
     * there twice: better than one that is missing.
     */
    private const MIN_WRITTEN_CHARS = 150;

    /** What the call says behind the transcript. */
    public static function request(ChatRunState $state): string
    {
        $written = self::written($state);
        if (null === $written) {
            return self::REQUEST;
        }
        $beginning = trim((string) preg_replace('/\s+/u', ' ', mb_substr($written, 0, self::BEGINNING_CHARS)));

        return \sprintf(self::REST_REQUEST, $beginning);
    }

    /**
     * Whether the reply to the request works on instead of ending the run: it
     * calls a tool, or opens an item of the plan again. The second counts only
     * once: circle detection does not see a plan that is opened and ticked.
     */
    public static function worksOn(ChatRunState $state, ChatRunReply $reply): bool
    {
        $calls = self::callsOfReply($reply);
        if ([] !== array_diff(array_column($calls, 'name'), [ChatLoopTools::UPDATE_PLAN])) {
            return true;
        }
        if ([] === $calls || null === self::written($state) || \in_array(self::GO_ON, array_column($state->messages, 'content'), true)) {
            return false;
        }
        $after = clone $state;
        foreach ($reply->toolCalls as $call) {
            ChatLoopTools::applyPlan($after, $call['args']);
        }

        return [] !== $after->openItems();
    }

    /**
     * The answer the run ends with after the reply to the request: its text,
     * or the one that stands there when that lacks nothing. Null when there
     * is none in either.
     */
    public static function answer(ChatRunState $state, ChatRunReply $reply): ?string
    {
        $text = VisibleAnswer::withoutReasoning($reply->content);
        $written = self::written($state);

        return null !== $written && self::addsNothing($text) ? $written : ('' === $text ? null : $text);
    }

    /** Whether the reply says that nothing is missing, in the one word asked for or around it. */
    private static function addsNothing(string $text): bool
    {
        return '' === $text
            || 1 === preg_match('/^\W*complete\W*$/i', $text)
            || 1 === preg_match('/^\W*'.self::COMPLETE.'\W*\n/', $text)
            || (mb_strlen($text) <= self::REMARK_CHARS && 1 === preg_match('/\b'.self::COMPLETE.'\b/', $text));
    }

    /**
     * Whether this reply writes the answer and ticks the last item. Its text
     * is the answer then, and no sentence between two steps: the chat takes
     * those out of the answer and shows them in the step list.
     */
    public static function answersWith(ChatRunReply $reply): bool
    {
        return self::isAnswer($reply->content, self::callsOfReply($reply));
    }

    /**
     * Whether the run asks for the rest right after this reply: it only
     * updated the plan, every item is done, the answer stands there and no
     * media is on its way. Left to go on by themselves, models wrote the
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
     * leaves it standing, and so does work that the model went on with when it
     * was asked what the answer lacks ({@see GO_ON}). What an earlier run
     * wrote before the person asked to keep going is not this run's answer, nor
     * is a first reply that owed a search.
     */
    public static function written(ChatRunState $state): ?string
    {
        $first = null;
        $stands = true;
        for ($i = \count($state->messages) - 1; $i >= $state->head; --$i) {
            $message = $state->messages[$i];
            $content = \is_string($message['content'] ?? null) ? $message['content'] : '';
            if ('user' === ($message['role'] ?? null) && (ChatRunAnswer::NOT_SEARCHED === $content || str_starts_with($content, ChatRunContinuation::INSTRUCTION))) {
                break;
            }
            if ('assistant' !== ($message['role'] ?? null)) {
                $stands = $stands || self::GO_ON === $content;
                continue;
            }
            $calls = self::callsOf($message);
            $stands = $stands && [] === array_diff(array_column($calls, 'name'), self::KEEP_THE_ANSWER);
            $first = $stands && self::isAnswer($content, $calls) ? VisibleAnswer::withoutReasoning($content) : $first;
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

        return [] === array_diff(array_column($calls, 'name'), [ChatRunMedia::WAIT]) || self::ticksEveryItem($calls);
    }

    /**
     * Whether the calls only update the plan, and the last one leaves every item done.
     *
     * @param list<array{name: string, args: mixed}> $calls
     */
    private static function ticksEveryItem(array $calls): bool
    {
        $last = [] === $calls ? null : $calls[\count($calls) - 1]['args'];
        $items = \is_array($last) ? ($last['items'] ?? null) : null;

        return [ChatLoopTools::UPDATE_PLAN] === array_values(array_unique(array_column($calls, 'name')))
            && \is_array($items) && [] !== $items
            && array_all($items, static fn (mixed $item): bool => \is_array($item) && ChatRunState::PLAN_DONE === ($item['state'] ?? null));
    }

    /** @return list<array{name: string, args: mixed}> */
    private static function callsOfReply(ChatRunReply $reply): array
    {
        return array_map(static fn (array $call): array => ['name' => $call['name'], 'args' => $call['args']], $reply->toolCalls);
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
