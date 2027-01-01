<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\Translator\GeminiMessagesTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GeminiMessagesTranslatorTest extends TestCase
{
    public function testStripsThinkingAndUsesParametersJsonSchema(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $payload = $t->toGeminiRequest([
            'model' => 'gemini-3.6-flash',
            'max_tokens' => 32,
            'thinking' => ['type' => 'adaptive'],
            'system' => 'Sys',
            'tools' => [[
                'name' => 'mcp__2__memory_search',
                'description' => 'mem',
                'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]],
            ]],
            'messages' => [['role' => 'user', 'content' => 'hello']],
        ]);

        $this->assertArrayNotHasKey('thinking', $payload);
        $this->assertSame('Sys', $payload['systemInstruction']['parts'][0]['text']);
        $this->assertSame(
            'mcp__2__memory_search',
            $payload['tools'][0]['functionDeclarations'][0]['name'],
        );
        $this->assertArrayHasKey('parametersJsonSchema', $payload['tools'][0]['functionDeclarations'][0]);
        $this->assertSame('user', $payload['contents'][0]['role']);
    }

    public function testGemini4DropsIgnoredSampling(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $payload = $t->toGeminiRequest([
            'model' => 'gemini-4-carbon',
            'max_tokens' => 128,
            'temperature' => 0.2,
            'top_p' => 0.9,
            'output_config' => ['effort' => 'xhigh'],
            'messages' => [['role' => 'user', 'content' => 'hello']],
        ]);

        $this->assertSame(128, $payload['generationConfig']['maxOutputTokens']);
        $this->assertSame(['thinkingLevel' => 'high'], $payload['generationConfig']['thinkingConfig']);
        $this->assertArrayNotHasKey('temperature', $payload['generationConfig']);
        $this->assertArrayNotHasKey('topP', $payload['generationConfig']);
        $this->assertArrayNotHasKey('output_config', $payload);
    }

    public function testHydrogenKeepsExtraHighAndDropsSampling(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $payload = $t->toGeminiRequest([
            'model' => 'gemini-4-hydrogen',
            'max_tokens' => 65536,
            'temperature' => 1.5,
            'top_p' => 0.1,
            'top_k' => 1,
            'output_config' => ['effort' => 'xhigh'],
            'messages' => [['role' => 'user', 'content' => 'hello']],
        ]);

        $this->assertSame(65536, $payload['generationConfig']['maxOutputTokens']);
        $this->assertSame(['thinkingLevel' => 'xhigh'], $payload['generationConfig']['thinkingConfig']);
        $this->assertArrayNotHasKey('temperature', $payload['generationConfig']);
        $this->assertArrayNotHasKey('topP', $payload['generationConfig']);
        $this->assertArrayNotHasKey('topK', $payload['generationConfig']);
        $this->assertArrayNotHasKey('thinkingBudget', $payload['generationConfig']['thinkingConfig']);
    }

    public function testGemini4SkipsThoughtPartsAndMapsContinuationStopReason(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $anthropic = $t->fromGeminiResponse([
            'candidates' => [[
                'finishReason' => 'CONTINUATION',
                'content' => ['parts' => [
                    ['text' => 'Hidden thought.', 'thought' => true],
                    ['text' => 'Visible answer.'],
                ]],
            ]],
        ], ['model' => 'gemini-4-carbon']);

        $this->assertSame('max_tokens', $anthropic['stop_reason']);
        $this->assertSame([['type' => 'text', 'text' => 'Visible answer.']], $anthropic['content']);
    }

    public function testOlderGeminiKeepsSampling(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $payload = $t->toGeminiRequest([
            'model' => 'gemini-3.8-flash',
            'max_tokens' => 32,
            'temperature' => 0.2,
            'top_p' => 0.9,
            'messages' => [['role' => 'user', 'content' => 'hello']],
        ]);

        $this->assertSame(0.2, $payload['generationConfig']['temperature']);
        $this->assertSame(0.9, $payload['generationConfig']['topP']);
    }

    public function testImageBlocksSurviveAsInlineAndFileData(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $payload = $t->toGeminiRequest([
            'model' => 'gemini-3.6-flash',
            'max_tokens' => 32,
            'messages' => [['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'What is on this page?'],
                ['type' => 'image', 'source' => [
                    'type' => 'base64',
                    'media_type' => 'image/png',
                    'data' => 'iVBORw0KGgo=',
                ]],
                ['type' => 'image', 'source' => [
                    'type' => 'url',
                    'media_type' => 'image/jpeg',
                    'url' => 'https://example.test/page.jpg',
                ]],
            ]]],
        ]);

        $parts = $payload['contents'][0]['parts'];
        $this->assertSame('What is on this page?', $parts[0]['text']);
        $this->assertSame('image/png', $parts[1]['inlineData']['mimeType']);
        $this->assertSame('iVBORw0KGgo=', $parts[1]['inlineData']['data']);
        $this->assertSame('https://example.test/page.jpg', $parts[2]['fileData']['fileUri']);
    }

    public function testServerToolDeclarationsAreNotMappedToFunctionDeclarations(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $payload = $t->toGeminiRequest([
            'model' => 'gemini-3.6-flash',
            'max_tokens' => 32,
            'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]],
            'messages' => [['role' => 'user', 'content' => 'hello']],
        ]);

        $this->assertArrayNotHasKey('tools', $payload);
    }

    public function testFromGeminiMapsFunctionCall(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $anthropic = $t->fromGeminiResponse([
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => [
                    'parts' => [[
                        'functionCall' => [
                            'name' => 'mcp__2__memory_search',
                            'args' => ['query' => 'x'],
                        ],
                    ]],
                ],
            ]],
            'usageMetadata' => [
                'promptTokenCount' => 7,
                'candidatesTokenCount' => 3,
            ],
        ], ['model' => 'gemini-3.6-flash']);

        $this->assertSame('tool_use', $anthropic['stop_reason']);
        $this->assertSame('mcp__2__memory_search', $anthropic['content'][0]['name']);
        $this->assertSame(7, $anthropic['usage']['input_tokens']);
    }

    public function testThoughtSignatureRoundTripsOnFunctionCall(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $anthropic = $t->fromGeminiResponse([
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => [
                    'parts' => [[
                        'thoughtSignature' => 'sig-from-part',
                        'functionCall' => [
                            'name' => 'web_search',
                            'args' => ['query' => 'x'],
                            'thoughtSignature' => 'sig-abc',
                        ],
                    ]],
                ],
            ]],
        ], ['model' => 'gemini-3-flash']);

        $this->assertSame('sig-abc', $anthropic['content'][0]['thought_signature']);

        $payload = $t->toGeminiRequest([
            'model' => 'gemini-3-flash',
            'max_tokens' => 32,
            'messages' => [
                ['role' => 'user', 'content' => 'hi'],
                ['role' => 'assistant', 'content' => $anthropic['content']],
            ],
        ]);

        $this->assertArrayNotHasKey(
            'thoughtSignature',
            $payload['contents'][1]['parts'][0]['functionCall'],
        );
        $this->assertSame(
            'sig-abc',
            $payload['contents'][1]['parts'][0]['thoughtSignature'],
        );
    }

    /** A tool used without input goes back as `"args": {}`; a list there is a 400 at Gemini. */
    public function testAToolUseWithoutInputAndSignatureIsSentBackAsGeminiTakesIt(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());

        $payload = $t->toGeminiRequest([
            'model' => 'gemini-3-flash',
            'max_tokens' => 32,
            'messages' => [
                ['role' => 'user', 'content' => 'hi'],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'read_outline', 'input' => []]]],
            ],
        ]);

        $this->assertSame('{"name":"read_outline","args":{}}', json_encode($payload['contents'][1]['parts'][0]['functionCall']));
        // Nor does a client keep a signature it does not know. Gemini 3 refuses a call without any.
        $this->assertSame('skip_thought_signature_validator', $payload['contents'][1]['parts'][0]['thoughtSignature'] ?? null);
    }

    public function testThoughtSignatureOnASiblingPartIsAttachedToTheToolUse(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $anthropic = $t->fromGeminiResponse([
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => [
                    'parts' => [
                        ['thoughtSignature' => 'sig-sibling'],
                        [
                            'functionCall' => [
                                'name' => 'write_file',
                                'args' => ['path' => 'hello.md'],
                            ],
                        ],
                    ],
                ],
            ]],
        ], ['model' => 'gemini-3.5-flash']);

        $this->assertSame('sig-sibling', $anthropic['content'][0]['thought_signature']);
    }

    public function testTwoFunctionCallsDoNotShareTheFirstSignature(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $anthropic = $t->fromGeminiResponse([
            'candidates' => [[
                'finishReason' => 'STOP',
                'thoughtSignature' => 'sig-candidate',
                'content' => [
                    'parts' => [
                        ['thoughtSignature' => 'sig-a'],
                        [
                            'functionCall' => [
                                'name' => 'web_search',
                                'args' => ['query' => 'node'],
                            ],
                        ],
                        ['thoughtSignature' => 'sig-b'],
                        [
                            'functionCall' => [
                                'name' => 'write_file',
                                'args' => ['path' => 'hello.md'],
                            ],
                        ],
                    ],
                ],
            ]],
        ], ['model' => 'gemini-3.5-flash']);

        $this->assertSame('sig-a', $anthropic['content'][0]['thought_signature']);
        $this->assertSame('web_search', $anthropic['content'][0]['name']);
        $this->assertSame('sig-b', $anthropic['content'][1]['thought_signature']);
        $this->assertSame('write_file', $anthropic['content'][1]['name']);
    }

    public function testStreamAttachesCandidateThoughtSignatureToFunctionCall(): void
    {
        $sse = 'data: '.json_encode([
            'candidates' => [[
                'thoughtSignature' => 'sig-candidate',
                'content' => [
                    'parts' => [[
                        'functionCall' => [
                            'name' => 'write_file',
                            'args' => ['path' => 'a.md'],
                        ],
                    ]],
                ],
            ]],
        ], \JSON_THROW_ON_ERROR)."\n\n";
        $t = new GeminiMessagesTranslator(new MockHttpClient(new MockResponse($sse)));
        $toolBlock = null;
        $t->stream(
            [
                'model' => 'gemini-3.5-flash',
                'max_tokens' => 32,
                'messages' => [['role' => 'user', 'content' => 'hi']],
            ],
            ['api_key' => 'k', 'upstream_url' => 'https://generativelanguage.googleapis.com'],
            static function (array $event) use (&$toolBlock): void {
                if (
                    'content_block_start' === $event['event']
                    && 'tool_use' === ($event['data']['content_block']['type'] ?? '')
                ) {
                    $toolBlock = $event['data']['content_block'];
                }
            },
        );

        $this->assertIsArray($toolBlock);
        $this->assertSame('sig-candidate', $toolBlock['thought_signature'] ?? null);
    }

    public function testAStreamedCallWithoutArgumentsStreamsAnObject(): void
    {
        $sse = 'data: '.json_encode([
            'candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'read_outline', 'args' => new \stdClass()]]]]]],
        ], \JSON_THROW_ON_ERROR)."\n\n";
        $t = new GeminiMessagesTranslator(new MockHttpClient(new MockResponse($sse)));
        $partial = null;
        $t->stream(
            ['model' => 'gemini-3.5-flash', 'max_tokens' => 32, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'k', 'upstream_url' => 'https://generativelanguage.googleapis.com'],
            static function (array $event) use (&$partial): void {
                if ('input_json_delta' === ($event['data']['delta']['type'] ?? null)) {
                    $partial = $event['data']['delta']['partial_json'];
                }
            },
        );

        $this->assertSame('{}', $partial);
    }

    public function testUsageCountsThinkingTokensAsOutput(): void
    {
        $t = new GeminiMessagesTranslator(new MockHttpClient());
        $anthropic = $t->fromGeminiResponse([
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => 'Done.']]],
            ]],
            'usageMetadata' => [
                'promptTokenCount' => 1000,
                'candidatesTokenCount' => 20,
                'thoughtsTokenCount' => 80,
                'cachedContentTokenCount' => 200,
            ],
        ], ['model' => 'gemini-4-argon']);

        // Google counts the 200 cached tokens inside the 1000; `input_tokens` leaves them out.
        $this->assertSame(800, $anthropic['usage']['input_tokens']);
        $this->assertSame(100, $anthropic['usage']['output_tokens']);
        $this->assertSame(200, $anthropic['usage']['cache_read_input_tokens']);
    }

    public function testCompleteWithoutModelIsRefusedWithoutCallingGemini(): void
    {
        $http = new MockHttpClient(function (): MockResponse {
            $this->fail('A request without a model must not reach Gemini.');
        });
        $t = new GeminiMessagesTranslator($http);

        $result = $t->complete(['max_tokens' => 16, 'messages' => [['role' => 'user', 'content' => 'hi']]], ['api_key' => 'k', 'upstream_url' => 'https://example.test']);

        $this->assertSame(400, $result['status']);
        $this->assertSame('invalid_request_error', $result['body']['error']['type']);
        $this->assertSame(0, $http->getRequestsCount());
    }

    public function testStreamWithoutModelEmitsAnErrorWithoutCallingGemini(): void
    {
        $http = new MockHttpClient(function (): MockResponse {
            $this->fail('A request without a model must not reach Gemini.');
        });
        $t = new GeminiMessagesTranslator($http);
        $events = [];

        $t->stream(['model' => '', 'messages' => [['role' => 'user', 'content' => 'hi']]], ['api_key' => 'k', 'upstream_url' => 'https://example.test'], static function (string|array $event) use (&$events): void {
            $events[] = $event;
        });

        $this->assertCount(1, $events);
        $this->assertSame('error', $events[0]['event']);
        $this->assertSame('invalid_request_error', $events[0]['data']['error']['type']);
        $this->assertSame(0, $http->getRequestsCount());
    }
}
