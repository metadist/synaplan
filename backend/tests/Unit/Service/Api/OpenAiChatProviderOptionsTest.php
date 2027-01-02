<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\AI\Messages\ApiSessionClient;
use App\AI\Pipeline\AiCallSource;
use App\AI\Service\ProviderRegistry;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Entity\Model;
use App\Service\Api\OpenAiChatCompletionRequest;
use App\Service\Api\OpenAiChatCompletionRequestException;
use App\Service\Api\OpenAiChatProviderOptions;
use App\Service\Api\OpenAiToolCallingGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpenAiChatProviderOptionsTest extends TestCase
{
    private const HI = [['role' => 'user', 'content' => 'Hi']];

    public function testSamplingFieldsTravelUnderTheNeutralKeys(): void
    {
        $options = $this->build(['stop' => 'END', 'seed' => 7, 'presence_penalty' => 0.5, 'frequency_penalty' => -1, 'temperature' => 0.2]);

        self::assertSame([['END'], 7, 0.5, -1.0, 0.2], [$options['stop'], $options['seed'], $options['presence_penalty'], $options['frequency_penalty'], $options['temperature']]);
        self::assertSame(['gpt-test', 'openai'], [$options['model'], $options['provider']]);
    }

    public function testNothingExtraIsSetWhenTheClientSentNothing(): void
    {
        $options = $this->build([]);

        foreach (['stop', 'seed', 'presence_penalty', 'frequency_penalty', 'end_user', 'structured_output'] as $key) {
            self::assertArrayNotHasKey($key, $options);
        }
    }

    public function testTheUsageOfTheOfficeEditorHasAChannelOfItsOwn(): void
    {
        self::assertSame('OPENAI_API', $this->build([])['usage_source']);
        self::assertSame('OPENAI_API', $this->build([], client: ApiSessionClient::KILO_CODE)['usage_source']);
        self::assertSame('COLLABORA', $this->build([], client: ApiSessionClient::COLLABORA)['usage_source']);
        self::assertSame(AiCallSource::OpenAiApi, AiCallSource::fromChannel('COLLABORA'));
    }

    public function testTheUserIdIsHashedPerAccountAndNeverSentRaw(): void
    {
        $first = $this->build(['user' => 'alice@example.test'])['end_user'];
        $again = $this->build(['user' => 'alice@example.test'])['end_user'];
        $otherAccount = $this->build(['user' => 'alice@example.test'], userId: 8)['end_user'];

        self::assertMatchesRegularExpression('/^syn-[0-9a-f]{32}$/', $first);
        self::assertSame($first, $again);
        self::assertNotSame($first, $otherAccount);
        self::assertStringNotContainsString('alice', $first);
    }

    public function testAJsonSchemaBecomesAStructuredOutputSchema(): void
    {
        $schema = ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']];
        $options = $this->build(['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'weather', 'schema' => $schema, 'strict' => true]]]);

        $out = $options['structured_output'];
        self::assertInstanceOf(StructuredOutputSchema::class, $out);
        self::assertSame(['weather', $schema, true], [$out->name, $out->schema, $out->strict]);
    }

    public function testJsonObjectAsksForAnyObject(): void
    {
        $out = $this->build(['response_format' => ['type' => 'json_object']])['structured_output'];

        self::assertInstanceOf(StructuredOutputSchema::class, $out);
        self::assertSame(['type' => 'object'], $out->schema);
        self::assertFalse($out->strict);
    }

    public function testTextFormatChangesNothing(): void
    {
        self::assertArrayNotHasKey('structured_output', $this->build(['response_format' => ['type' => 'text']]));
    }

    public function testAProviderWithoutSchemaModeRefusesResponseFormat(): void
    {
        $e = $this->refusal(['response_format' => ['type' => 'json_object']], 'perplexity');

        self::assertSame(['unsupported_parameter', 'response_format'], [$e->errorCode, $e->param]);
        self::assertStringContainsString('choose another model', $e->getMessage());
    }

    public function testAProviderThatCannotStreamASchemaSaysSo(): void
    {
        $e = $this->refusal(['stream' => true, 'response_format' => ['type' => 'json_object']], 'groq');

        self::assertSame('unsupported_parameter', $e->errorCode);
        self::assertStringContainsString('while streaming', $e->getMessage());
        self::assertStringContainsString('stream to false', $e->getMessage());
    }

    public function testToolsNextToASchemaAreRefusedWhereTheProviderTakesOnlyOne(): void
    {
        $tools = [['type' => 'function', 'function' => ['name' => 'lookup', 'parameters' => ['type' => 'object']]]];
        $e = $this->refusal(['tools' => $tools, 'response_format' => ['type' => 'json_object']], 'anthropic');

        self::assertSame(['unsupported_parameter', 'response_format'], [$e->errorCode, $e->param]);
    }

    public function testServerToolsNextToASchemaAreRefusedToo(): void
    {
        $this->expectException(OpenAiChatCompletionRequestException::class);

        $this->build(['response_format' => ['type' => 'json_object']], provider: 'anthropic', serverTools: true);
    }

    public function testToolsAndASchemaTravelTogetherWhereTheProviderTakesBoth(): void
    {
        $tools = [['type' => 'function', 'function' => ['name' => 'lookup', 'parameters' => ['type' => 'object']]]];
        $options = $this->build(['tools' => $tools, 'response_format' => ['type' => 'json_object']]);

        self::assertInstanceOf(StructuredOutputSchema::class, $options['structured_output']);
        self::assertSame($tools, $options['tools']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providersWithoutLinks(): iterable
    {
        yield 'google' => ['google'];
        yield 'ollama' => ['ollama'];
        yield 'cerebras' => ['cerebras'];
    }

    #[DataProvider('providersWithoutLinks')]
    public function testAnImageLinkIsRefusedWhereTheProviderCannotFetchIt(string $provider): void
    {
        $messages = [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'What is this?'], ['type' => 'image_url', 'image_url' => ['url' => 'https://example.test/cat.png']]]]];

        $e = $this->refusal(['messages' => $messages], $provider);

        self::assertSame(['invalid_image_url', 'messages[0].content[1].image_url'], [$e->errorCode, $e->param]);
    }

    public function testAnInlineImageIsFineEverywhere(): void
    {
        $messages = [['role' => 'user', 'content' => [['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,iVBORw0KGgo=']]]]];

        self::assertSame('google', $this->build(['messages' => $messages], provider: 'google')['provider']);
    }

    public function testAnImageLinkIsFineWhereTheProviderFetchesIt(): void
    {
        $messages = [['role' => 'user', 'content' => [['type' => 'image_url', 'image_url' => ['url' => 'https://example.test/cat.png']]]]];

        self::assertSame('openai', $this->build(['messages' => $messages])['provider']);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function build(array $body, string $provider = 'openai', int $userId = 7, bool $serverTools = false, string $client = ApiSessionClient::OPENAI_API): array
    {
        $parsed = OpenAiChatCompletionRequest::fromBody($body + ['messages' => self::HI]);
        $model = $this->createStub(Model::class);
        $model->method('getMaxOutputTokens')->willReturn(null);
        $resolved = ['provider' => $provider, 'providerModelId' => 'gpt-test', 'displayModel' => 'gpt-test', 'model_id' => 1, 'entity' => $model];

        return $this->options()->build($parsed, $resolved, $parsed->messages, $userId, $serverTools, $client);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function refusal(array $body, string $provider): OpenAiChatCompletionRequestException
    {
        try {
            $this->build($body, provider: $provider);
        } catch (OpenAiChatCompletionRequestException $e) {
            return $e;
        }
        self::fail('Expected a 400 refusal.');
    }

    private function options(): OpenAiChatProviderOptions
    {
        return new OpenAiChatProviderOptions(new OpenAiToolCallingGate($this->createStub(ProviderRegistry::class)), 'test-secret');
    }
}
