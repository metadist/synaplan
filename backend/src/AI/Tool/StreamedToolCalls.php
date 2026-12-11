<?php

declare(strict_types=1);

namespace App\AI\Tool;

use App\AI\Stream\StreamChunk;

/**
 * The tool calls of one streamed chat call, whatever the provider does
 * with them, so a caller reads `tool_calls` the same way for every model.
 *
 * - Some providers return the calls folded with the stream's result.
 * - The Chat Completions providers only pass them on as `tool_call_delta`
 *   chunks: these are folded here into a result that has none.
 * - A model without tool calling gets the tools as text
 *   ({@see TextToolProtocol}, asked for with its option): the request is
 *   rewritten, the blocks of the reply are held back from the stream and
 *   read into calls.
 */
final class StreamedToolCalls
{
    private readonly ToolCallAccumulator $calls;

    private bool $seen = false;

    /** The reply of a text call as the model wrote it. */
    private string $reply = '';

    /** How much of the reply went on to the caller. */
    private int $shown = 0;

    private ?\Closure $onChunk = null;

    /**
     * @param list<array<string, mixed>> $messages what the provider is sent
     * @param array<string, mixed>       $options  what the provider is sent
     * @param list<array<string, mixed>> $tools    the declared tools
     */
    private function __construct(
        public readonly array $messages,
        public readonly array $options,
        private readonly array $tools,
        private readonly bool $asText,
    ) {
        $this->calls = new ToolCallAccumulator();
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options  the options of the call
     */
    public static function open(array $messages, array $options): self
    {
        $tools = \is_array($options['tools'] ?? null) ? array_values(array_filter($options['tools'], '\is_array')) : [];
        if (true !== ($options[TextToolProtocol::OPTION] ?? null)) {
            unset($options[TextToolProtocol::OPTION]);

            return new self($messages, $options, $tools, false);
        }
        $messages = TextToolProtocol::messages($messages, $tools, $options['tool_choice'] ?? null);
        unset($options[TextToolProtocol::OPTION], $options['tools'], $options['tool_choice'], $options['parallel_tool_calls']);

        return new self($messages, $options, $tools, true);
    }

    /**
     * Makes the call and returns its result with the calls of the reply.
     * A text call that offered tools and came back with neither text nor
     * a call is made once more: an empty reply is no answer.
     *
     * @param callable(list<array<string, mixed>>, callable, array<string, mixed>): mixed $call the provider's stream call
     */
    public function run(callable $call, callable $onChunk): mixed
    {
        $result = $this->into($call($this->messages, $this->watch($onChunk), $this->options));
        if (!$this->asText || [] === $this->tools || '' !== trim($this->reply) || !\is_array($result) || [] !== $result['tool_calls']) {
            return $result;
        }
        $this->reply = '';
        $this->shown = 0;
        $again = $this->into($call(TextToolProtocol::askedAgain($this->messages), $this->watch($onChunk), $this->options));

        return self::withUsageOf($again, $result);
    }

    /** The stream callback to hand to the provider. */
    public function watch(callable $onChunk): callable
    {
        if ($this->asText) {
            $this->onChunk = $onChunk(...);

            return function (mixed $chunk): void {
                $text = \is_string($chunk) || \is_array($chunk) || $chunk instanceof StreamChunk ? StreamChunk::visibleText($chunk) : '';
                if ('' === $text) {
                    // Thinking, usage and the like: not part of the reply's text.
                    if (!\is_string($chunk)) {
                        ($this->onChunk)($chunk);
                    }

                    return;
                }
                $this->reply .= $text;
                $this->show(false);
            };
        }
        if ([] === $this->tools) {
            return $onChunk;
        }

        return function (mixed $chunk) use ($onChunk): void {
            if (\is_array($chunk) && 'tool_call_delta' === ($chunk['type'] ?? null)) {
                $this->seen = true;
                $this->calls->addDelta($chunk);
            }
            $onChunk($chunk);
        };
    }

    /**
     * The provider's result with the calls of the reply. Calls a provider
     * returned itself always win.
     */
    public function into(mixed $result): mixed
    {
        if ($this->asText) {
            $this->show(true);
            $result = \is_array($result) ? $result : [];
            // A call that offered no tools has none to run: the block is only kept from view.
            $result['tool_calls'] = [] === $this->tools ? [] : TextToolProtocol::read($this->reply, $this->tools)['calls'];

            return $result;
        }
        if (!$this->seen || !\is_array($result) || (\is_array($result['tool_calls'] ?? null) && [] !== $result['tool_calls'])) {
            return $result;
        }
        $result['tool_calls'] = $this->calls->complete();

        return $result;
    }

    /**
     * The second attempt's result, billed for both attempts.
     *
     * @param array<string, mixed> $first
     */
    private static function withUsageOf(mixed $result, array $first): mixed
    {
        if (!\is_array($result) || !\is_array($first['usage'] ?? null)) {
            return $result;
        }
        $usage = \is_array($result['usage'] ?? null) ? $result['usage'] : [];
        foreach ($first['usage'] as $key => $value) {
            if (\is_int($value) || \is_float($value)) {
                $usage[$key] = $value + (\is_int($usage[$key] ?? null) || \is_float($usage[$key] ?? null) ? $usage[$key] : 0);
            }
        }
        $result['usage'] = $usage;

        return $result;
    }

    /**
     * Passes on the reply's text up to the first block. While the stream
     * runs, an end that may be the start of a block waits for more.
     */
    private function show(bool $ended): void
    {
        $at = strpos($this->reply, TextToolProtocol::OPEN);
        if (false !== $at) {
            $until = \strlen(rtrim(substr($this->reply, 0, $at)));
        } elseif ($ended) {
            $until = \strlen($this->reply);
        } else {
            $until = \strlen(rtrim($this->reply));
            for ($keep = min(\strlen(TextToolProtocol::OPEN) - 1, \strlen($this->reply)); $keep > 0; --$keep) {
                if (str_ends_with($this->reply, substr(TextToolProtocol::OPEN, 0, $keep))) {
                    $until = \strlen(rtrim(substr($this->reply, 0, -$keep)));
                    break;
                }
            }
        }
        if ($until > $this->shown && null !== $this->onChunk) {
            ($this->onChunk)(substr($this->reply, $this->shown, $until - $this->shown));
            $this->shown = $until;
        }
    }
}
