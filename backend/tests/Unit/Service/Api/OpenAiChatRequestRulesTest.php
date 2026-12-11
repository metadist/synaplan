<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Service\Api\OpenAiChatCompletionRequest;
use App\Service\Api\OpenAiChatCompletionRequestException;
use App\Service\Api\RequestFields;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Decision D7: an unknown key is ignored, a known key with a value OpenAI
 * would refuse is refused with the parameter named.
 */
final class OpenAiChatRequestRulesTest extends TestCase
{
    private const USER = ['role' => 'user', 'content' => 'hi'];

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedFields(): iterable
    {
        yield 'temperature above 2' => [['temperature' => 2.5], 'temperature'];
        yield 'temperature below 0' => [['temperature' => -0.1], 'temperature'];
        yield 'temperature as a string' => [['temperature' => '0.7'], 'temperature'];
        yield 'top_p above 1' => [['top_p' => 1.5], 'top_p'];
        yield 'top_k zero' => [['top_k' => 0], 'top_k'];
        yield 'max_tokens zero' => [['max_tokens' => 0], 'max_tokens'];
        yield 'max_tokens as text' => [['max_tokens' => 'abc'], 'max_tokens'];
        yield 'max_tokens fractional' => [['max_tokens' => 10.5], 'max_tokens'];
        yield 'max_completion_tokens negative' => [['max_completion_tokens' => -1], 'max_completion_tokens'];
        yield 'max_tokens bad beside a valid max_completion_tokens' => [['max_completion_tokens' => 100, 'max_tokens' => 'abc'], 'max_tokens'];
        yield 'model as a number' => [['model' => 5], 'model'];
        yield 'incognito as a string' => [['incognito' => 'true'], 'incognito'];
        yield 'reasoning_effort as a number' => [['reasoning_effort' => 1], 'reasoning_effort'];
        yield 'stream as the string false' => [['stream' => 'false'], 'stream'];
        yield 'stream as 1' => [['stream' => 1], 'stream'];
        yield 'n above 1' => [['n' => 2], 'n'];
        yield 'presence_penalty out of range' => [['presence_penalty' => 3], 'presence_penalty'];
        yield 'seed as text' => [['seed' => 'x'], 'seed'];
        yield 'stop with five entries' => [['stop' => ['a', 'b', 'c', 'd', 'e']], 'stop'];
        yield 'stop with a number' => [['stop' => [1]], 'stop'];
        yield 'response_format unknown type' => [['response_format' => ['type' => 'xml']], 'response_format'];
        yield 'json_schema without its spec' => [['response_format' => ['type' => 'json_schema']], 'response_format.json_schema'];
        yield 'json_schema without a name' => [['response_format' => ['type' => 'json_schema', 'json_schema' => ['schema' => ['type' => 'object']]]], 'response_format.json_schema.name'];
        yield 'json_schema name with spaces' => [['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'my schema']]], 'response_format.json_schema.name'];
        yield 'json_schema name with a trailing newline' => [['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => "weather\n"]]], 'response_format.json_schema.name'];
        yield 'json_schema schema as a list' => [['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'w', 'schema' => ['object']]]], 'response_format.json_schema.schema'];
        yield 'json_schema strict as a string' => [['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'w', 'strict' => 'yes']]], 'response_format.json_schema.strict'];
        yield 'user too long' => [['user' => str_repeat('u', 257)], 'user'];
        yield 'stream_options not an object' => [['stream_options' => 'yes'], 'stream_options'];
        yield 'include_usage as a string' => [['stream_options' => ['include_usage' => 'true']], 'stream_options.include_usage'];
        yield 'unknown role' => [['messages' => [['role' => 'robot', 'content' => 'x']]], 'messages[0].role'];
        yield 'user without content' => [['messages' => [['role' => 'user']]], 'messages[0].content'];
        yield 'content part without type' => [['messages' => [['role' => 'user', 'content' => [['text' => 'x']]]]], 'messages[0].content'];
        yield 'message not an object' => [['messages' => [self::USER, 'hi']], 'messages[1]'];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('refusedFields')]
    public function testAKnownFieldWithABadValueIsRefusedByName(array $fields, string $param): void
    {
        try {
            OpenAiChatCompletionRequest::fromBody($fields + ['messages' => [self::USER]]);
            self::fail('accepted '.json_encode($fields));
        } catch (OpenAiChatCompletionRequestException $e) {
            self::assertSame($param, $e->param);
        }
    }

    public function testUnknownFieldsAreIgnored(): void
    {
        $parsed = OpenAiChatCompletionRequest::fromBody([
            'messages' => [self::USER],
            'some_vendor_extension' => ['anything' => true],
            'metadata' => 'free form',
        ]);

        self::assertSame([self::USER], $parsed->messages);
    }

    public function testValidValuesPassAndExplicitNullMeansUnset(): void
    {
        $parsed = OpenAiChatCompletionRequest::fromBody([
            'messages' => [
                ['role' => 'developer', 'content' => 'be brief'],
                self::USER,
                ['role' => 'assistant', 'content' => null, 'tool_calls' => []],
                ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => [['type' => 'text', 'text' => 'ok']]],
            ],
            'temperature' => 0,
            'top_p' => 1,
            'top_k' => 40,
            'max_tokens' => null,
            'stream' => false,
            'n' => 1,
            'stop' => 'END',
            'seed' => 42,
            'response_format' => ['type' => 'json_object'],
        ]);

        self::assertSame(0.0, $parsed->temperature);
        self::assertSame([['END'], 42, ['type' => 'json_object']], [$parsed->flags->passThrough->stop, $parsed->flags->passThrough->seed, $parsed->flags->passThrough->responseFormat]);
        self::assertNull($parsed->maxTokens);
        self::assertFalse($parsed->stream);
        self::assertSame(1.0, $parsed->flags->topP);
        self::assertSame(40, $parsed->flags->topK);
    }

    public function testTheNewerTokenFieldWinsAndAWholeFloatCounts(): void
    {
        $parsed = OpenAiChatCompletionRequest::fromBody([
            'messages' => [self::USER],
            'max_tokens' => 100,
            'max_completion_tokens' => 2000.0,
        ]);

        self::assertSame(2000, $parsed->maxTokens);
    }

    public function testTheModelCeilingLowersTheRequestedLimit(): void
    {
        $parsed = OpenAiChatCompletionRequest::fromBody(['messages' => [self::USER], 'max_tokens' => 64000]);

        self::assertSame(8192, $parsed->maxTokensWithin(8192));
        self::assertSame(64000, $parsed->maxTokensWithin(null));
        self::assertSame(64000, $parsed->maxTokensWithin(0));
        self::assertSame(64000, $parsed->maxTokensWithin(128000));
    }

    public function testTooManyMessagesAreRefused(): void
    {
        $this->expectException(OpenAiChatCompletionRequestException::class);

        OpenAiChatCompletionRequest::fromBody(['messages' => array_fill(0, 2049, self::USER)]);
    }

    public function testFromJsonRefusesAnOversizedBodyBeforeDecoding(): void
    {
        try {
            OpenAiChatCompletionRequest::fromJson(str_repeat(' ', RequestFields::MAX_BODY_BYTES + 1));
            self::fail('accepted an oversized body');
        } catch (OpenAiChatCompletionRequestException $e) {
            self::assertSame('request_too_large', $e->errorCode);
        }
    }

    public function testFromJsonRefusesATopLevelArray(): void
    {
        $this->expectException(OpenAiChatCompletionRequestException::class);
        $this->expectExceptionMessage('Invalid JSON body');

        OpenAiChatCompletionRequest::fromJson('[{"role":"user","content":"hi"}]');
    }
}
