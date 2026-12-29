<?php

declare(strict_types=1);

namespace App\AI\Provider\OpenAI;

use OpenAI\Responses\Responses\CreateStreamedResponse;

/**
 * One event of a streamed Responses answer: its name and its data as the SDK
 * reads them, with the usage OpenAI sent
 * ({@see OpenAIResponsesFormat::withCacheWrites()}).
 *
 * The SDK's `StreamResponse` reads the lines of the stream and calls
 * {@see from()} for each event.
 */
final readonly class OpenAIStreamEvent
{
    /**
     * @param array<string, mixed> $data
     */
    private function __construct(
        public string $event,
        public array $data,
    ) {
    }

    /**
     * @param array<string, mixed> $sent the event as OpenAI sent it
     */
    public static function from(array $sent): self
    {
        $read = CreateStreamedResponse::from($sent);
        $data = $read->response->toArray();
        if (\is_array($data['response'] ?? null)) {
            $data['response'] = OpenAIResponsesFormat::withCacheWrites($data['response'], $sent['response'] ?? null);
        }

        return new self($read->event, $data);
    }
}
