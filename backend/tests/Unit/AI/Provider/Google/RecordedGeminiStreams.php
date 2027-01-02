<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Google;

/**
 * The Gemini streams recorded on 2027-01-02
 * (tests/Fixtures/ai/usage/google/): the `usageMetadata` of every chunk as
 * Google sent it, and whether the chunk held thinking or the answer.
 */
trait RecordedGeminiStreams
{
    private const RECORDED_STREAMS = ['stream_thinking_gemini-2.5-flash', 'stream_thinking_gemini-3.5-flash'];

    /**
     * @return array{model: string, chunks: list<array{part: string, finishReason?: string, usageMetadata: array<string, int>}>}
     */
    private static function recorded(string $name): array
    {
        $path = \dirname(__DIR__, 4).'/Fixtures/ai/usage/google/'.$name.'.json';

        return json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * Every recorded stream, cut after each of its chunks: a stream can end
     * anywhere, when the person stops it or the connection is lost.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function recordedStreamsCutAfterEachChunk(): iterable
    {
        foreach (self::RECORDED_STREAMS as $name) {
            foreach (array_keys(self::recorded($name)['chunks']) as $index) {
                yield $name.', ends after chunk '.($index + 1) => [$name, $index + 1];
            }
        }
    }

    /**
     * The first chunks of a recorded stream as the SSE body Google sends.
     */
    private static function sse(string $name, int $chunks): string
    {
        $body = '';
        foreach (\array_slice(self::recorded($name)['chunks'], 0, $chunks) as $chunk) {
            $part = ['text' => isset($chunk['finishReason']) ? '' : 'Words.'];
            if ('thought' === $chunk['part']) {
                $part['thought'] = true;
            }
            $candidate = ['content' => ['role' => 'model', 'parts' => [$part]]];
            if (isset($chunk['finishReason'])) {
                $candidate['finishReason'] = $chunk['finishReason'];
            }
            $body .= 'data: '.json_encode(['candidates' => [$candidate], 'usageMetadata' => $chunk['usageMetadata']], \JSON_THROW_ON_ERROR)."\r\n\r\n";
        }

        return $body;
    }
}
