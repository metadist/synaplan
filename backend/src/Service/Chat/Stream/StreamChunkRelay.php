<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Service\Exception\StreamCancelledException;
use App\Service\Media\MediaCancellationStore;
use App\Service\Realtime\SseWriter;

/**
 * Relays a model's streamed answer to the client while collecting it.
 *
 * Reasoning streams live and is also buffered into one `<think>` block that
 * goes out with the first answer token: that block is what gets stored, and
 * the client reconciles the live part against it. An answer whose first
 * chunk starts with `{` is buffered as JSON — a legacy {"BTEXT": …} envelope
 * is unwrapped, and a document envelope announces "writing" (with its file
 * name) instead of leaking the raw payload.
 *
 * A disconnect does not end the turn: it keeps generating so the finished
 * answer is stored for the person's return (#1142, #1223, #1225). Only an
 * explicit Stop, flagged through /stop-stream, aborts the stream.
 */
final class StreamChunkRelay
{
    /** Everything the answer said, including a buffered JSON envelope. */
    public string $responseText = '';

    public int $chunkCount = 0;

    /** The provider's finish signal ("length" = the token limit was hit). */
    public mixed $finishReason = null;

    /** What the client actually received as `data` before the stream ended. */
    public string $streamedVisibleText = '';

    private string $reasoningBuffer = '';
    private bool $hasReasoningStarted = false;

    /** Nanoseconds (hrtime) when reasoning opened and when the first answer token arrived. */
    private ?int $reasoningOpenedNs = null;
    private ?int $reasoningClosedNs = null;
    private bool $answerStarted = false;
    private bool $insideInlineThink = false;
    private string $inlineCarry = '';

    /** @var \Closure(): int|null */
    private ?\Closure $clock;
    private string $jsonBuffer = '';
    private bool $isBufferingJson = false;
    private bool $fileGenAnnounced = false;
    private bool $seamSent = false;
    private bool $seamInsideThink = false;
    private string $seamCarry = '';
    private ?string $fileGenFilename = null;

    /**
     * @param \Closure(): int|null  $clock monotonic nanoseconds; tests pass their own
     * @param ContinuationSeam|null $seam  set when the turn goes on with a cut-off answer
     */
    public function __construct(
        private readonly SseWriter $sse,
        private readonly MediaCancellationStore $cancellationStore,
        private readonly int $personId,
        private readonly string $trackId,
        ?\Closure $clock = null,
        private readonly ?ContinuationSeam $seam = null,
    ) {
        $this->clock = $clock;
    }

    /**
     * Seconds from the first reasoning chunk to the first answer token
     * (or to finish(), when the answer never started). Null when this turn
     * streamed no reasoning. Reasoning that arrives after the answer has
     * started is not counted: the header says how long was thought before
     * the answer.
     */
    public function reasoningSeconds(): ?int
    {
        if (null === $this->reasoningOpenedNs || null === $this->reasoningClosedNs) {
            return null;
        }

        $elapsed = ($this->reasoningClosedNs - $this->reasoningOpenedNs) / 1_000_000_000;

        return max(1, (int) round($elapsed));
    }

    /**
     * @param string|array<string, mixed> $chunk plain text from older providers, typed chunks from newer ones
     */
    public function onChunk(mixed $chunk): void
    {
        if ('' !== $this->trackId && $this->cancellationStore->isCancelled($this->personId, $this->trackId)) {
            throw new StreamCancelledException('Stream cancelled by user');
        }

        if (is_array($chunk)) {
            if (!$this->relayTypedChunk($chunk)) {
                return;
            }
        } elseif (!$this->relayText($chunk)) {
            return;
        }

        if (0 === $this->chunkCount) {
            error_log('🔵 StreamController: Started streaming');
        }
        ++$this->chunkCount;
    }

    /**
     * Closes an open reasoning block and keeps a JSON envelope the stream
     * never completed. Gemini follows the officemaker "respond with ONLY
     * JSON" contract literally, so a whole document can sit in the buffer;
     * the file-generation parse after the stream needs it.
     */
    public function finish(): void
    {
        $this->stopReasoningClock();
        $this->closeReasoning();
        if (null !== $this->seam) {
            // A held "<" that never became a tag is answer text.
            $this->relayAnswer($this->seam->feed($this->seamInsideThink ? '' : $this->seamCarry).$this->seam->flush());
            $this->seamCarry = '';
        }

        $this->streamedVisibleText = $this->responseText;
        if ($this->isBufferingJson && '' !== trim($this->jsonBuffer)) {
            $this->responseText .= $this->jsonBuffer;
            $this->jsonBuffer = '';
            $this->isBufferingJson = false;
        }
    }

    /**
     * @param array<string, mixed> $chunk
     *
     * @return bool whether the chunk counts as a streamed chunk
     */
    private function relayTypedChunk(array $chunk): bool
    {
        $type = $chunk['type'] ?? 'content';
        $content = $chunk['content'] ?? '';

        if ('finish' === $type) {
            $this->finishReason = $chunk['finish_reason'] ?? null;

            return false;
        }

        if ('reasoning' !== $type) {
            // An empty delta or a tool-call delta is not an answer token: it may
            // flush the reasoning buffer, but the clock runs until real text.
            if ('tool_call_delta' !== $type && '' !== $content) {
                $this->noteAnswer();
            }
            $this->closeReasoning();
            $this->relayAnswer('tool_call_delta' === $type ? (string) $content : $this->afterSeam((string) $content));

            return true;
        }

        if (null !== $this->seam) {
            // The rest of a cut-off answer keeps no thinking: the block would
            // stand in the middle of the answer, and before the seam.
            return false;
        }

        if (!$this->hasReasoningStarted) {
            $this->reasoningBuffer = '<think>';
            $this->hasReasoningStarted = true;
            $this->beginReasoningClock();
            // A status the moment the model starts reasoning, so the bubble
            // does not sit empty for the whole reasoning window. No message:
            // the client localizes the label itself.
            $this->sse->send('thinking', [
                'metadata' => [],
                'timestamp' => microtime(true),
            ]);
        }
        $this->reasoningBuffer .= $content;
        if ('' !== $content) {
            $this->sse->send('reasoning', ['chunk' => $content]);
        }

        return true;
    }

    /**
     * @return bool whether the chunk counts as a streamed chunk
     */
    private function relayText(mixed $chunk): bool
    {
        $this->closeReasoning();
        if (is_string($chunk)) {
            $this->observeInline($chunk);
        }

        // `'' !== trim()`, not empty(): PHP calls "0" empty.
        if (is_string($chunk) && '' !== trim($chunk)
            && !$this->isBufferingJson && 0 === $this->chunkCount && str_starts_with(trim($chunk), '{')) {
            $this->isBufferingJson = true;
            $this->jsonBuffer = $chunk;
            ++$this->chunkCount;

            return false;
        }

        if ($this->isBufferingJson) {
            $this->bufferJson((string) $chunk);

            return false;
        }

        if (false !== strpos((string) $chunk, '<think>') || false !== strpos((string) $chunk, '</think>')) {
            error_log('🧠 StreamController: <think> tag detected in chunk: '.substr((string) $chunk, 0, 100));
        }

        $this->relayAnswer($this->afterSeam(null === $this->seam ? (string) $chunk : $this->withoutInlineThinking((string) $chunk)));

        return true;
    }

    /**
     * The chunk without the `<think>` blocks a plain-text provider writes
     * into it, also when a tag is split across chunks. Only a continuation
     * drops them; see {@see relayTypedChunk()}.
     */
    private function withoutInlineThinking(string $chunk): string
    {
        $text = $this->seamCarry.$chunk;
        $this->seamCarry = '';
        $held = self::danglingTag($text);
        if ('' !== $held) {
            $text = substr($text, 0, -strlen($held));
            $this->seamCarry = $held;
        }

        $kept = '';
        while ('' !== $text) {
            $tag = $this->seamInsideThink ? '</think>' : '<think>';
            $at = strpos($text, $tag);
            if (false === $at) {
                return $this->seamInsideThink ? $kept : $kept.$text;
            }
            if (!$this->seamInsideThink) {
                $kept .= substr($text, 0, $at);
            }
            $this->seamInsideThink = !$this->seamInsideThink;
            $text = substr($text, $at + strlen($tag));
        }

        return $kept;
    }

    /** The chunk without what a continuation repeats of the answer it goes on with. */
    private function afterSeam(string $text): string
    {
        return null === $this->seam ? $text : $this->seam->feed($text);
    }

    private function relayAnswer(string $text): void
    {
        $this->responseText .= $text;
        // A standalone "0" is a real character, not an empty chunk.
        if ('' === $text) {
            return;
        }

        $event = ['chunk' => $text];
        if (null !== $this->seam && !$this->seamSent) {
            // The first text of the rest says how it joins the answer on the page.
            $event['seam'] = ['dropped' => $this->seam->dropped, 'space' => $this->seam->space];
            $this->seamSent = true;
        }
        $this->sse->send('data', $event);
    }

    private function bufferJson(string $chunk): void
    {
        $this->jsonBuffer .= $chunk;
        $this->announceDocument();

        if (!str_contains($this->jsonBuffer, '}')) {
            return;
        }

        $trimmed = trim($this->jsonBuffer);
        $lastBrace = strrpos($trimmed, '}');
        if (false === $lastBrace) {
            return;
        }

        // Models sometimes write `"BFILE": \n}` instead of `"BFILE": 0`.
        $potentialJson = substr($trimmed, 0, $lastBrace + 1);
        $potentialJson = preg_replace('/"BFILE":\s*\n/', '"BFILE": 0'."\n", $potentialJson);
        $potentialJson = preg_replace('/"BFILE":\s*\r\n/', '"BFILE": 0'."\r\n", (string) $potentialJson);
        $potentialJson = preg_replace('/"BFILE":\s*}/', '"BFILE": 0}', (string) $potentialJson);

        try {
            $jsonData = json_decode((string) $potentialJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }

        if (is_array($jsonData) && isset($jsonData['BTEXT'])) {
            $extractedText = $jsonData['BTEXT'];
            $this->responseText .= $extractedText;
            $this->sse->send('data', ['chunk' => $extractedText]);

            $this->isBufferingJson = false;
            $this->jsonBuffer = '';
        }
    }

    /**
     * While a document envelope is written, no data chunk reaches the client:
     * announce the phase, and the file name as soon as it is readable, so the
     * bubble shows "writing document" instead of staying empty.
     */
    private function announceDocument(): void
    {
        if (!$this->fileGenAnnounced && str_contains($this->jsonBuffer, 'BFILEPATH')) {
            $this->fileGenAnnounced = true;
            $this->sse->send('generating_file', [
                'metadata' => ['stage' => 'writing'],
            ]);
        }

        if ($this->fileGenAnnounced && null === $this->fileGenFilename
            && preg_match('/"BFILEPATH"\s*:\s*"([^"]+)"/', $this->jsonBuffer, $fileGenMatch)) {
            $this->fileGenFilename = $fileGenMatch[1];
            $this->sse->send('generating_file', [
                'metadata' => [
                    'stage' => 'writing',
                    'filename' => $this->fileGenFilename,
                ],
            ]);
        }
    }

    private function beginReasoningClock(): void
    {
        if ($this->answerStarted) {
            return;
        }
        $this->reasoningOpenedNs ??= $this->now();
    }

    private function stopReasoningClock(): void
    {
        if (null === $this->reasoningOpenedNs) {
            return;
        }
        $this->reasoningClosedNs ??= $this->now();
    }

    private function noteAnswer(): void
    {
        $this->answerStarted = true;
        $this->stopReasoningClock();
    }

    /**
     * Plain-text providers (Groq with Qwen) send `<think>` inside the content
     * string, sometimes split across chunks. Only the text after the closing
     * tag is the answer the clock stops on.
     */
    private function observeInline(string $chunk): void
    {
        $text = $this->inlineCarry.$chunk;
        $this->inlineCarry = '';
        $held = self::danglingTag($text);
        if ('' !== $held) {
            $text = substr($text, 0, -strlen($held));
            $this->inlineCarry = $held;
        }

        while ('' !== $text) {
            $tag = $this->insideInlineThink ? '</think>' : '<think>';
            $at = strpos($text, $tag);
            if (false === $at) {
                $this->seeInline($text);

                return;
            }
            if ($at > 0) {
                $this->seeInline(substr($text, 0, $at));
            }
            if ($this->insideInlineThink) {
                $this->insideInlineThink = false;
            } else {
                $this->beginReasoningClock();
                $this->insideInlineThink = true;
            }
            $text = substr($text, $at + strlen($tag));
        }
    }

    private function seeInline(string $text): void
    {
        if ($this->insideInlineThink || '' === $text) {
            return;
        }
        $this->noteAnswer();
    }

    private static function danglingTag(string $text): string
    {
        foreach (['</think>', '<think>'] as $tag) {
            $limit = min(strlen($tag) - 1, strlen($text));
            for ($length = $limit; $length > 0; --$length) {
                if (str_ends_with($text, substr($tag, 0, $length))) {
                    return substr($text, -$length);
                }
            }
        }

        return '';
    }

    private function now(): int
    {
        $clock = $this->clock ?? static fn (): int => hrtime(true);

        return $clock();
    }

    private function closeReasoning(): void
    {
        if (!$this->hasReasoningStarted) {
            return;
        }

        // A model that only signals reasoning sends no reasoning text: an
        // empty block is not written into the answer.
        if ('' !== trim(substr($this->reasoningBuffer, \strlen('<think>')))) {
            $this->reasoningBuffer .= '</think>';
            $this->sse->send('data', ['chunk' => $this->reasoningBuffer]);
            $this->responseText .= $this->reasoningBuffer;
        }
        $this->reasoningBuffer = '';
        $this->hasReasoningStarted = false;
    }
}
