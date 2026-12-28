<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Google;

use App\AI\Provider\Google\GoogleChat;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\AI\StructuredOutput\StructuredOutputTranslator;
use App\AI\Tool\ToolCallAccumulator;
use App\Service\Exception\StreamCancelledException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GoogleChatTest extends TestCase
{
    use GoogleApiDouble;

    public function testABufferedAnswerKeepsTextAndToolCallsApartFromThoughts(): void
    {
        $chat = $this->chat([self::json([
            'candidates' => [['content' => ['parts' => [['text' => 'Hidden.', 'thought' => true], ['text' => 'Visible.'], ['functionCall' => ['name' => 'get_weather', 'args' => ['city' => 'Rome']]]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 3, 'candidatesTokenCount' => 2],
        ])]);

        $result = $chat->chat([['role' => 'user', 'content' => 'Weather in Rome?']], ['model' => 'gemini-2.5-flash', 'max_tokens' => 128]);

        self::assertSame(['Visible.', 'get_weather', '{"city":"Rome"}', 'tool_calls', 5], [$result['content'], $result['tool_calls'][0]['function']['name'], $result['tool_calls'][0]['function']['arguments'], $result['finish_reason'], $result['usage']['total_tokens']]);
        $request = $this->requests()[0];
        self::assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent', $request['url']);
        self::assertSame(128, $request['body']['generationConfig']['maxOutputTokens']);
    }

    public function testAStreamSendsReasoningTextAndTheFinishInOrder(): void
    {
        $chunk = static fn (array $data): string => 'data: '.json_encode($data)."\r\n\r\n";
        $chat = $this->chat([new MockResponse([
            $chunk(['candidates' => [['content' => ['parts' => [['text' => 'Pondering.', 'thought' => true]]]]]]),
            $chunk(['candidates' => [['content' => ['parts' => [['text' => 'Hello.']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 4, 'candidatesTokenCount' => 1]]),
        ])]);
        $events = [];

        $result = $chat->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $event) use (&$events): void {
            $events[] = $event;
        }, ['model' => 'gemini-2.5-flash', 'reasoning_effort' => 'low']);

        self::assertSame([['type' => 'reasoning', 'content' => 'Pondering.'], 'Hello.', ['type' => 'finish', 'finish_reason' => 'stop']], $events);
        self::assertSame(5, $result['usage']['total_tokens']);
        self::assertSame(['thinkingBudget' => 512], $this->requests()[0]['body']['generationConfig']['thinkingConfig']);
    }

    public function testAGemini4AnswerCountsTheTokensItWroteToTheCache(): void
    {
        $answer = [
            'candidates' => [['content' => ['parts' => [['text' => 'Ok.']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 9000, 'candidatesTokenCount' => 2, 'cachedContentTokenCount' => 5000],
        ];
        $chat = $this->chat([self::json($answer), new MockResponse(['data: '.json_encode($answer)."\r\n\r\n"]), self::json($answer)]);

        $buffered = $chat->chat([['role' => 'user', 'content' => 'Hi']], ['model' => 'gemini-4-neon']);
        $streamed = $chat->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $event): void {
        }, ['model' => 'gemini-4-neon']);
        $older = $chat->chat([['role' => 'user', 'content' => 'Hi']], ['model' => 'gemini-3.8-flash']);

        self::assertSame([9000, 5000, 4000], [$buffered['usage']['prompt_tokens'], $buffered['usage']['cached_tokens'], $buffered['usage']['cache_creation_tokens']]);
        self::assertSame([9000, 5000, 4000], [$streamed['usage']['prompt_tokens'], $streamed['usage']['cached_tokens'], $streamed['usage']['cache_creation_tokens']]);
        self::assertSame(0, $older['usage']['cache_creation_tokens'], 'Google does not charge the writes of Gemini 3.');
    }

    /**
     * Gemini 4 names the tokens it read from the cache with every chunk, from
     * the first on (seen in a stream of 2026-12-28).
     */
    public function testAStoppedStreamCarriesTheCountsOfTheLastChunkItRead(): void
    {
        $chunk = static fn (string $text, int $answer): string => 'data: '.json_encode([
            'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            'usageMetadata' => ['promptTokenCount' => 11_681, 'candidatesTokenCount' => $answer, 'cachedContentTokenCount' => 9_624, 'thoughtsTokenCount' => 1_155],
        ])."\r\n\r\n";
        $chat = $this->chat([new MockResponse([$chunk('One.', 19), $chunk('Two.', 43), $chunk('Three.', 67)])]);

        try {
            $chat->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $event): void {
                if ('Two.' === $event) {
                    throw new StreamCancelledException('Stream cancelled by user');
                }
            }, ['model' => 'gemini-4-neon']);
            self::fail('The Stop must leave the stream.');
        } catch (\Exception $e) {
            self::assertSame([
                'prompt_tokens' => 11_681,
                'completion_tokens' => 1_198,
                'total_tokens' => 12_879,
                'cached_tokens' => 9_624,
                'cache_creation_tokens' => 2_057,
            ], StreamCancelledException::within($e)?->carriedUsage());
        }
    }

    public function testStopAndSeedReachTheGenerationConfigButPenaltiesDoNot(): void
    {
        $chat = $this->chat([self::json(['candidates' => [['content' => ['parts' => [['text' => 'Ok.']]], 'finishReason' => 'STOP']]])]);

        $chat->chat([['role' => 'user', 'content' => 'Hi']], ['model' => 'gemini-2.5-flash', 'stop' => ['END'], 'seed' => 7, 'presence_penalty' => 0.5, 'frequency_penalty' => 0.5]);

        $config = $this->requests()[0]['body']['generationConfig'];
        self::assertSame([['END'], 7], [$config['stopSequences'], $config['seed']]);
        self::assertArrayNotHasKey('presencePenalty', $config);
        self::assertArrayNotHasKey('frequencyPenalty', $config);
    }

    public function testArgonKeepsStopSequencesButDropsTheSeed(): void
    {
        $chat = $this->chat([self::json(['candidates' => [['content' => ['parts' => [['text' => 'Ok.']]], 'finishReason' => 'STOP']]])]);

        $chat->chat([['role' => 'user', 'content' => 'Hi']], ['model' => 'gemini-4-argon', 'stop' => ['END'], 'seed' => 7]);

        $config = $this->requests()[0]['body']['generationConfig'];
        self::assertSame(['END'], $config['stopSequences']);
        self::assertArrayNotHasKey('seed', $config);
    }

    public function testArgonDropsSamplingAndBillsThinkingTokens(): void
    {
        $chat = $this->chat([self::json([
            'candidates' => [['content' => ['parts' => [['text' => 'Visible.']]], 'finishReason' => 'STOP']],
            'usageMetadata' => [
                'promptTokenCount' => 10,
                'candidatesTokenCount' => 4,
                'thoughtsTokenCount' => 6,
                'cachedContentTokenCount' => 3,
            ],
        ])]);

        $result = $chat->chat([['role' => 'user', 'content' => 'Hi']], [
            'model' => 'gemini-4-argon',
            'temperature' => 0.1,
            'thinking_budget' => 2048,
        ]);

        $request = $this->requests()[0];
        $config = $request['body']['generationConfig'];
        self::assertArrayNotHasKey('thinkingConfig', $config);
        self::assertArrayNotHasKey('temperature', $config);
        self::assertArrayNotHasKey('topP', $config);
        self::assertArrayNotHasKey('topK', $config);
        self::assertEqualsWithDelta(900, (float) $request['timeout'], 0.001);
        self::assertArrayNotHasKey('max_duration', $request);
        self::assertSame([10, 3, 20], [$result['usage']['completion_tokens'], $result['usage']['cached_tokens'], $result['usage']['total_tokens']]);
    }

    public function testArgonMapsEffortOffToTheLowestThinkingLevel(): void
    {
        $chunk = static fn (array $data): string => 'data: '.json_encode($data)."\r\n\r\n";
        $chat = $this->chat([new MockResponse([
            $chunk([
                'candidates' => [['content' => ['parts' => [['text' => 'Done.']]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 20, 'thoughtsTokenCount' => 80, 'cachedContentTokenCount' => 200],
            ]),
        ])]);

        $result = $chat->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $event): void {
        }, ['model' => 'gemini-4-argon', 'reasoning_effort' => 'off', 'temperature' => 0.2, 'thinking_budget' => 0]);

        $config = $this->requests()[0]['body']['generationConfig'];
        self::assertSame(['thinkingLevel' => 'low'], $config['thinkingConfig']);
        self::assertArrayNotHasKey('temperature', $config);
        self::assertEqualsWithDelta(900, (float) $this->requests()[0]['timeout'], 0.001);
        self::assertArrayNotHasKey('max_duration', $this->requests()[0]);
        self::assertSame([100, 200, 1100], [$result['usage']['completion_tokens'], $result['usage']['cached_tokens'], $result['usage']['total_tokens']]);
    }

    public function testANamedDeadlineCapsArgonForTheWholeRequest(): void
    {
        $chat = $this->chat([self::json([
            'candidates' => [['content' => ['parts' => [['text' => 'Visible.']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
        ])]);

        $chat->chat([['role' => 'user', 'content' => 'Hi']], ['model' => 'gemini-4-argon', 'timeout' => 225]);

        $request = $this->requests()[0];
        self::assertEqualsWithDelta(225, (float) $request['timeout'], 0.001);
        self::assertEqualsWithDelta(225, (float) $request['max_duration'], 0.001);
    }

    public function testCarbonDropsSamplingAndMapsEffortOffToLow(): void
    {
        $chat = $this->chat([self::json([
            'candidates' => [['content' => ['parts' => [['text' => 'Visible.']]], 'finishReason' => 'STOP']],
            'usageMetadata' => [
                'promptTokenCount' => 10,
                'candidatesTokenCount' => 4,
                'thoughtsTokenCount' => 6,
                'cachedContentTokenCount' => 3,
            ],
        ])]);

        $result = $chat->chat([['role' => 'user', 'content' => 'Hi']], [
            'model' => 'gemini-4-carbon',
            'temperature' => 0.1,
            'top_p' => 0.2,
            'top_k' => 10,
            'thinking_budget' => 2048,
            'reasoning_effort' => 'off',
        ]);

        $request = $this->requests()[0];
        $config = $request['body']['generationConfig'];
        self::assertSame(['thinkingLevel' => 'low'], $config['thinkingConfig']);
        self::assertArrayNotHasKey('temperature', $config);
        self::assertArrayNotHasKey('topP', $config);
        self::assertArrayNotHasKey('topK', $config);
        self::assertArrayNotHasKey('thinkingBudget', $config['thinkingConfig']);
        self::assertStringEndsWith('/models/gemini-4-carbon:generateContent', $request['url']);
        self::assertEqualsWithDelta(900, (float) $request['timeout'], 0.001);
        self::assertSame([10, 3, 20], [$result['usage']['completion_tokens'], $result['usage']['cached_tokens'], $result['usage']['total_tokens']]);
    }

    public function testAPermissiveCyberIdDoesNotTakeTheGemini4Path(): void
    {
        $chunk = static fn (array $data): string => 'data: '.json_encode($data)."\r\n\r\n";
        $chat = $this->chat([new MockResponse([
            $chunk(['candidates' => [['content' => ['parts' => [['text' => 'Done.']]], 'finishReason' => 'STOP']]]),
        ])]);

        $chat->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $event): void {
        }, [
            'model' => 'gemini-4-carbon-cyber',
            'temperature' => 0.2,
            'reasoning_effort' => 'off',
        ]);

        $config = $this->requests()[0]['body']['generationConfig'];
        self::assertSame(['thinkingBudget' => 0], $config['thinkingConfig']);
        self::assertArrayNotHasKey('thinkingLevel', $config['thinkingConfig']);
        self::assertSame(0.2, $config['temperature']);
        self::assertEqualsWithDelta(120, (float) $this->requests()[0]['timeout'], 0.001);
    }

    public function testAShorterModelTimeoutStaysShorterThanTheNamedDeadline(): void
    {
        $chat = $this->chat([self::json([
            'candidates' => [['content' => ['parts' => [['text' => 'Visible.']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
        ])]);

        $chat->chat([['role' => 'user', 'content' => 'Hi']], ['model' => 'gemini-2.5-flash', 'timeout' => 225]);

        $request = $this->requests()[0];
        self::assertEqualsWithDelta(60, (float) $request['timeout'], 0.001);
        self::assertEqualsWithDelta(60, (float) $request['max_duration'], 0.001);
    }

    public function testCarbonClampsExtraHighEffortAndTreatsContinuationAsLength(): void
    {
        $chat = $this->chat([self::json([
            'candidates' => [['content' => ['parts' => [['text' => 'Partial segment.']]], 'finishReason' => 'CONTINUATION']],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 100, 'thoughtsTokenCount' => 32668],
        ])]);

        $result = $chat->chat([['role' => 'user', 'content' => 'Prove it.']], [
            'model' => 'models/gemini-4-carbon',
            'reasoning_effort' => 'xhigh',
        ]);

        $request = $this->requests()[0];
        self::assertStringEndsWith('/models/gemini-4-carbon:generateContent', $request['url']);
        self::assertSame(['thinkingLevel' => 'high'], $request['body']['generationConfig']['thinkingConfig']);
        self::assertSame('length', $result['finish_reason']);
        self::assertSame('Partial segment.', $result['content']);
    }

    /**
     * The routing hand-off reads the calls off the stream's result, not off
     * the chunks the caller was sent.
     */
    public function testAStreamHandsItsToolCallsBackFolded(): void
    {
        $chat = $this->chat([
            new MockResponse(['data: '.json_encode([
                'candidates' => [[
                    'content' => ['parts' => [['functionCall' => ['name' => 'handoff_mediamaker', 'args' => ['reason' => 'a picture']]]]],
                    'finishReason' => 'STOP',
                ]],
            ])."\r\n\r\n"]),
        ]);

        $result = $chat->chatStream([['role' => 'user', 'content' => 'Draw a fox']], static function (mixed $event): void {
        }, ['model' => 'gemini-2.5-flash']);

        self::assertSame('handoff_mediamaker', $result['tool_calls'][0]['function']['name']);
        self::assertSame(['reason' => 'a picture'], json_decode($result['tool_calls'][0]['function']['arguments'], true));
    }

    public function testAStreamWithoutAToolCallHandsNoneBack(): void
    {
        $chat = $this->chat([
            new MockResponse(['data: '.json_encode([
                'candidates' => [['content' => ['parts' => [['text' => 'Hello.']]], 'finishReason' => 'STOP']],
            ])."\r\n\r\n"]),
        ]);

        $result = $chat->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $event): void {
        }, ['model' => 'gemini-2.5-flash']);

        self::assertArrayNotHasKey('tool_calls', $result);
    }

    public function testCarbonRoundTripsThoughtSignaturesAcrossToolTurns(): void
    {
        $chunk = static fn (array $data): string => 'data: '.json_encode($data)."\r\n\r\n";
        $chat = $this->chat([
            new MockResponse([
                $chunk([
                    'candidates' => [[
                        'content' => ['parts' => [
                            ['thoughtSignature' => 'sig-round-1'],
                            ['functionCall' => ['name' => 'lookup_doc', 'args' => ['id' => '42']]],
                        ]],
                        'finishReason' => 'STOP',
                    ]],
                ]),
            ]),
            self::json([
                'candidates' => [['content' => ['parts' => [['text' => 'Found it.']]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 15, 'candidatesTokenCount' => 5],
            ]),
        ]);

        $acc = new ToolCallAccumulator();
        $chat->chatStream([['role' => 'user', 'content' => 'Check doc 42']], static function (mixed $event) use ($acc): void {
            if (\is_array($event)) {
                $acc->addDelta($event);
            }
        }, ['model' => 'gemini-4-carbon']);

        $toolCalls = $acc->complete();
        self::assertSame('sig-round-1', $toolCalls[0]['thought_signature'] ?? null);

        $followUp = $chat->chat([
            ['role' => 'user', 'content' => 'Check doc 42'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls],
            ['role' => 'tool', 'tool_call_id' => $toolCalls[0]['id'], 'content' => 'Doc body'],
        ], ['model' => 'gemini-4-carbon']);

        self::assertSame('Found it.', $followUp['content']);
        $replayedPart = $this->requests()[1]['body']['contents'][1]['parts'][0];
        self::assertSame('sig-round-1', $replayedPart['thoughtSignature'] ?? null);
        self::assertArrayNotHasKey('thoughtSignature', $replayedPart['functionCall']);
    }

    public function testHydrogenSendsExtraHighAndDropsSampling(): void
    {
        $chat = $this->chat([self::json([
            'candidates' => [['content' => ['parts' => [['text' => 'Visible.']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 4, 'thoughtsTokenCount' => 6],
        ])]);

        $chat->chat([['role' => 'user', 'content' => 'Hi']], [
            'model' => 'gemini-4-hydrogen',
            'temperature' => 1.8,
            'top_p' => 1.5,
            'top_k' => 100,
            'thinking_budget' => 0,
            'reasoning_effort' => 'xhigh',
        ]);

        $request = $this->requests()[0];
        $config = $request['body']['generationConfig'];
        self::assertSame(65536, $config['maxOutputTokens']);
        self::assertSame(['thinkingLevel' => 'xhigh'], $config['thinkingConfig']);
        self::assertArrayNotHasKey('temperature', $config);
        self::assertArrayNotHasKey('topP', $config);
        self::assertArrayNotHasKey('topK', $config);
        self::assertArrayNotHasKey('thinkingBudget', $config['thinkingConfig']);
        self::assertStringEndsWith('/models/gemini-4-hydrogen:generateContent', $request['url']);
        self::assertEqualsWithDelta(900, (float) $request['timeout'], 0.001);
    }

    public function testNeonSendsExtraHighAndDropsSampling(): void
    {
        $chat = $this->chat([self::json([
            'candidates' => [['content' => ['parts' => [['text' => 'Visible.']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 4, 'thoughtsTokenCount' => 6],
        ])]);

        $chat->chat([['role' => 'user', 'content' => 'Hi']], [
            'model' => 'gemini-4-neon',
            'temperature' => 2.5,
            'top_p' => 1.5,
            'top_k' => 100,
            'thinking_budget' => 0,
            'reasoning_effort' => 'max',
        ]);

        $request = $this->requests()[0];
        $config = $request['body']['generationConfig'];
        self::assertSame(65536, $config['maxOutputTokens']);
        self::assertSame(['thinkingLevel' => 'xhigh'], $config['thinkingConfig']);
        self::assertArrayNotHasKey('temperature', $config);
        self::assertArrayNotHasKey('topP', $config);
        self::assertArrayNotHasKey('topK', $config);
        self::assertStringEndsWith('/models/gemini-4-neon:generateContent', $request['url']);
        self::assertEqualsWithDelta(900, (float) $request['timeout'], 0.001);
    }

    public function testHydrogenClampsMaxEffortAndLeavesMinimalUnsent(): void
    {
        $chat = $this->chat([
            self::json([
                'candidates' => [['content' => ['parts' => [['text' => 'Visible.']]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
            ]),
            self::json([
                'candidates' => [['content' => ['parts' => [['text' => 'Visible.']]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
            ]),
        ]);

        $chat->chat([['role' => 'user', 'content' => 'Hi']], [
            'model' => 'models/gemini-4-hydrogen',
            'reasoning_effort' => 'max',
        ]);
        $chat->chat([['role' => 'user', 'content' => 'Hi']], [
            'model' => 'gemini-4-hydrogen',
            'reasoning_effort' => 'minimal',
        ]);

        $requests = $this->requests();
        self::assertSame(['thinkingLevel' => 'xhigh'], $requests[0]['body']['generationConfig']['thinkingConfig']);
        self::assertArrayNotHasKey('thinkingConfig', $requests[1]['body']['generationConfig']);
    }

    public function testAPermissiveHydrogenCyberIdDoesNotTakeTheGemini4Path(): void
    {
        $chunk = static fn (array $data): string => 'data: '.json_encode($data)."\r\n\r\n";
        $chat = $this->chat([new MockResponse([
            $chunk(['candidates' => [['content' => ['parts' => [['text' => 'Done.']]], 'finishReason' => 'STOP']]]),
        ])]);

        $chat->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $event): void {
        }, [
            'model' => 'gemini-4-hydrogen-cyber',
            'temperature' => 0.2,
            'reasoning_effort' => 'xhigh',
        ]);

        $config = $this->requests()[0]['body']['generationConfig'];
        self::assertArrayNotHasKey('thinkingLevel', $config['thinkingConfig'] ?? []);
        self::assertSame(0.2, $config['temperature']);
        self::assertEqualsWithDelta(120, (float) $this->requests()[0]['timeout'], 0.001);
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function chat(array $responses): GoogleChat
    {
        return new GoogleChat($this->api($responses), new NullLogger(), new StructuredOutputTranslator(new StructuredOutputCapability()));
    }
}
