<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\AI\Stream\StreamChunk;
use App\AI\Tool\ToolCallAccumulator;

/**
 * Writes one streamed chat completion to the client as server-sent events and
 * remembers what was sent, for metering and the session chat.
 *
 * Reasoning is never written (#1067). A model that thinks for minutes would
 * then look dead to the client and to every proxy on the way, so the stream
 * carries a comment line every few seconds ({@see keepAlive()}), which every
 * SSE parser skips.
 */
final class OpenAiChatStream
{
    /** Seconds between two comment lines. A quick answer has none. */
    public const KEEP_ALIVE_SECONDS = 10;

    private const KEEP_ALIVE = ": keep-alive\n\n";

    /** PHPUnit captures the output through its own buffer, so the cli never flushes. */
    private readonly bool $flushes;
    private readonly ToolCallAccumulator $toolCalls;

    /** @var array<int, true> */
    private array $announcedToolCalls = [];
    /** @var list<string> */
    private array $toolCallIds = [];
    private string $content = '';
    private string $finishReason = 'stop';
    private bool $roleSent = false;
    private bool $clientGone = false;

    public function __construct(
        private readonly string $id,
        private readonly int $created,
        private readonly string $model,
    ) {
        $this->flushes = 'cli' !== \PHP_SAPI;
        $this->toolCalls = new ToolCallAccumulator();
    }

    /**
     * Drops leftover output buffers, or the events never reach the client, and
     * keeps the request running after the client leaves, so usage and the
     * interrupted turn are still recorded (#2226).
     */
    public function open(): void
    {
        if ($this->flushes) {
            while (ob_get_level()) {
                ob_end_clean();
            }
            ob_implicit_flush(true);
        }
    }

    /**
     * One chunk of the provider's answer.
     *
     * @param mixed $chunk a string, or an array as described by {@see StreamChunk}
     */
    public function chunk(mixed $chunk): void
    {
        $this->noteClient();
        $type = \is_array($chunk) ? ($chunk['type'] ?? '') : '';
        if ('finish' === $type) {
            $reason = $chunk['finish_reason'] ?? null;
            $this->finishReason = \is_string($reason) && '' !== $reason ? $reason : $this->finishReason;

            return;
        }
        if ($this->clientGone) {
            return;
        }
        if ('tool_call_delta' === $type) {
            $this->toolCalls->addDelta($chunk);
            $this->sendRole();
            $event = OpenAiChatCompletionResponder::toolCallDeltaChunk($this->id, $this->created, $this->model, $chunk, $this->announcedToolCalls);
            $callId = $event['choices'][0]['delta']['tool_calls'][0]['id'] ?? null;
            if (\is_string($callId)) {
                $this->toolCallIds[] = $callId;
            }
            $this->send($event);

            return;
        }

        $text = \is_string($chunk) || \is_array($chunk) ? StreamChunk::visibleText($chunk) : '';
        if ('' === $text) {
            return;
        }
        $this->content .= $text;
        $this->sendRole();
        $this->send(OpenAiChatCompletionResponder::contentChunk($this->id, $this->created, $this->model, $text));
    }

    /**
     * Shows the client and the proxies that the request is alive.
     *
     * @return bool false once the client has left
     */
    public function keepAlive(): bool
    {
        $this->noteClient();
        if ($this->clientGone) {
            return false;
        }
        echo self::KEEP_ALIVE;
        $this->flush();
        $this->noteClient();

        return !$this->clientGone;
    }

    /**
     * @param array<string, mixed>|null $usage the token counts, or null when the client did not ask for them
     */
    public function finish(?array $usage): void
    {
        $this->noteClient();
        if ($this->clientGone) {
            return;
        }
        $reason = !$this->toolCalls->isEmpty() && 'stop' === $this->finishReason ? 'tool_calls' : $this->finishReason;
        $this->send(OpenAiChatCompletionResponder::finishChunk($this->id, $this->created, $this->model, $reason));
        if (null !== $usage) {
            $this->send(OpenAiChatCompletionResponder::usageChunk($this->id, $this->created, $this->model, $usage));
        }
        $this->done();
    }

    /** @param array<string, mixed> $error */
    public function fail(array $error): void
    {
        if (connection_aborted()) {
            return;
        }
        $this->send($error);
        $this->done();
    }

    /** What the model said, without its tool calls. */
    public function text(): string
    {
        return $this->content;
    }

    /** What the model answered: its text plus one note for each tool call. */
    public function answer(): string
    {
        return OpenAiChatCompletionResponder::responseTextForMetering(
            $this->content,
            $this->toolCalls->isEmpty() ? [] : $this->toolCalls->complete(),
        );
    }

    /** @return list<string> the tool calls the client was given, by the ids it knows */
    public function toolCallIds(): array
    {
        return $this->toolCallIds;
    }

    /** Whether the client closed the connection before the end. */
    public function interrupted(): bool
    {
        return $this->clientGone;
    }

    private function sendRole(): void
    {
        if ($this->roleSent) {
            return;
        }
        $this->roleSent = true;
        $this->send(OpenAiChatCompletionResponder::roleChunk($this->id, $this->created, $this->model));
    }

    private function done(): void
    {
        echo "data: [DONE]\n\n";
        $this->flush();
    }

    /** @param array<string, mixed> $event */
    private function send(array $event): void
    {
        echo 'data: '.json_encode($event, \JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
        $this->flush();
        $this->noteClient();
    }

    private function noteClient(): void
    {
        if (connection_aborted()) {
            $this->clientGone = true;
        }
    }

    private function flush(): void
    {
        if (!$this->flushes) {
            return;
        }
        if (ob_get_level()) {
            ob_flush();
        }
        flush();
    }
}
