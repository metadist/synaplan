<?php

declare(strict_types=1);

namespace App\AI\Tool;

/**
 * The tool calls of one streamed chat call, whatever the provider does
 * with them. Some providers return the calls folded with the stream's
 * result; the Chat Completions providers only pass them on as
 * `tool_call_delta` chunks. This keeps the chunks of a call that declared
 * tools and puts the folded calls into a result that has none, so a caller
 * reads `tool_calls` the same way for every provider.
 */
final class StreamedToolCalls
{
    private readonly ToolCallAccumulator $calls;

    private readonly bool $declared;

    private bool $seen = false;

    /**
     * @param array<string, mixed> $options the options of the call
     */
    public function __construct(array $options)
    {
        $this->calls = new ToolCallAccumulator();
        $this->declared = \is_array($options['tools'] ?? null) && [] !== $options['tools'];
    }

    /**
     * The stream callback to hand to the provider: every chunk goes on
     * unchanged.
     */
    public function watch(callable $onChunk): callable
    {
        if (!$this->declared) {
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
     * The provider's result, with the folded calls when it returned none.
     * A provider's own calls always win.
     */
    public function into(mixed $result): mixed
    {
        if (!$this->seen || !\is_array($result) || (\is_array($result['tool_calls'] ?? null) && [] !== $result['tool_calls'])) {
            return $result;
        }
        $result['tool_calls'] = $this->calls->complete();

        return $result;
    }
}
