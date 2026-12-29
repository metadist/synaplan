<?php

declare(strict_types=1);

namespace App\AI\Stream;

/**
 * Collects the user-visible answer while a stream is forwarded.
 *
 * Whoever opens the stream says what a plain string in it is, because the
 * string does not tell: an answer may hold a line that begins with "data:".
 * The facade's chunks are text or {@see StreamChunk} arrays ({@see wrap()}).
 * The Messages API emits its text deltas as event arrays, or as raw SSE bytes
 * that can split mid-line ({@see wrapEvents()}). All of them land in
 * {@see text()}, so a usage row can estimate tokens when the provider sent
 * none. Streamed reasoning is kept apart in {@see reasoning()}: it is never
 * part of the answer, but the provider bills it as output.
 */
final class StreamTextCapture
{
    private string $text = '';

    private string $reasoning = '';

    /** The start of an SSE line whose end has not come yet. */
    private string $pending = '';

    private function __construct(private readonly \Closure $inner, private readonly bool $stringsAreEvents)
    {
    }

    /** For a stream whose plain strings are the answer's text. */
    public static function wrap(callable $inner): self
    {
        return new self($inner(...), false);
    }

    /** For a stream whose plain strings are raw SSE bytes. */
    public static function wrapEvents(callable $inner): self
    {
        return new self($inner(...), true);
    }

    public function __invoke(mixed $chunk): void
    {
        $this->absorb($chunk);
        ($this->inner)($chunk);
    }

    public function text(): string
    {
        $this->text .= self::textFromSseLine(rtrim($this->pending, "\r"));
        $this->pending = '';

        return $this->text;
    }

    public function reasoning(): string
    {
        return $this->reasoning;
    }

    private function absorb(mixed $chunk): void
    {
        if (is_string($chunk)) {
            $this->stringsAreEvents ? $this->absorbEvents($chunk) : $this->text .= $chunk;

            return;
        }
        if (!is_array($chunk)) {
            return;
        }
        $data = $chunk['data'] ?? null;
        $delta = is_array($data) ? ($data['delta'] ?? null) : ($chunk['delta'] ?? null);
        if (is_array($delta) && 'text_delta' === ($delta['type'] ?? null) && is_string($delta['text'] ?? null)) {
            $this->text .= $delta['text'];

            return;
        }
        if ('reasoning' === ($chunk['type'] ?? null) && is_string($chunk['content'] ?? null)) {
            $this->reasoning .= $chunk['content'];

            return;
        }
        if (is_string($chunk['type'] ?? null) || array_key_exists('content', $chunk)) {
            $this->text .= StreamChunk::visibleText($chunk);
        }
    }

    private function absorbEvents(string $bytes): void
    {
        $this->pending .= $bytes;
        while (false !== ($pos = strpos($this->pending, "\n"))) {
            $line = rtrim(substr($this->pending, 0, $pos), "\r");
            $this->pending = substr($this->pending, $pos + 1);
            $this->text .= self::textFromSseLine($line);
        }
    }

    private static function textFromSseLine(string $line): string
    {
        if (!str_starts_with($line, 'data:')) {
            return '';
        }
        $payload = trim(substr($line, 5));
        if ('' === $payload || '[DONE]' === $payload) {
            return '';
        }
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return '';
        }
        $delta = $decoded['delta'] ?? null;
        if (is_array($delta) && 'text_delta' === ($delta['type'] ?? null) && is_string($delta['text'] ?? null)) {
            return $delta['text'];
        }

        return '';
    }
}
