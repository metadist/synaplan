<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Translator\GeminiMessagesTranslator;
use App\AI\Messages\Translator\OpenAiMessagesTranslator;
use App\Entity\Model;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Usage\CostCalculationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * OpenAI and Google count the tokens a request read from the cache inside
 * its prompt count. Anthropic's `input_tokens` leaves them out, and billing
 * adds the cache fields to it. The gateway handed the whole prompt count on
 * as `input_tokens`, so a cached token was billed at the input rate and at
 * the cache rate.
 */
final class GatewayCachedTokensTest extends TestCase
{
    public function testAPromptCountThatIncludesTheCacheIsSplit(): void
    {
        $usage = MessagesUsage::fromInclusivePrompt(10_000, 50, 8_000, 'end_turn');

        self::assertSame(2_000, $usage->inputTokens);
        self::assertSame(8_000, $usage->cacheReadTokens);
        self::assertSame(0, $usage->cacheCreationTokens);
        self::assertSame('end_turn', $usage->stopReason);

        $billed = $usage->toRateLimitUsage();
        self::assertSame(10_000, $billed['prompt_tokens'], 'The prompt is what the upstream counted, once.');
        self::assertSame(8_000, $billed['cached_tokens']);
        self::assertSame(10_050, $billed['total_tokens']);
    }

    public function testWrittenTokensLeaveTheInputCountToo(): void
    {
        $usage = MessagesUsage::fromInclusivePrompt(10_000, 50, 6_000, null, 3_000);

        self::assertSame(1_000, $usage->inputTokens);
        self::assertSame(6_000, $usage->cacheReadTokens);
        self::assertSame(3_000, $usage->cacheCreationTokens);
        self::assertSame(10_000, $usage->toRateLimitUsage()['prompt_tokens']);
    }

    /** @return iterable<string, array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}> */
    public static function countsThatDoNotAddUp(): iterable
    {
        yield 'more read than the prompt holds' => [100, 150, 0, 0, 100, 0];
        yield 'more written than is left' => [100, 60, 70, 0, 60, 40];
        yield 'negative counts' => [100, -5, -5, 100, 0, 0];
        yield 'a negative prompt' => [-10, 5, 5, 0, 0, 0];
    }

    #[DataProvider('countsThatDoNotAddUp')]
    public function testCountsThatDoNotAddUpNeverBillMoreThanThePrompt(int $prompt, int $read, int $written, int $input, int $expectedRead, int $expectedWritten): void
    {
        $usage = MessagesUsage::fromInclusivePrompt($prompt, 0, $read, null, $written);

        self::assertSame($input, $usage->inputTokens);
        self::assertSame($expectedRead, $usage->cacheReadTokens);
        self::assertSame($expectedWritten, $usage->cacheCreationTokens);
        self::assertSame(max(0, $prompt), $usage->toRateLimitUsage()['prompt_tokens']);
    }

    public function testAChatCompletionsAnswerReportsCachedTokensOnce(): void
    {
        $anthropic = (new OpenAiMessagesTranslator(new MockHttpClient()))->fromOpenAiResponse([
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'hi']]],
            'usage' => ['prompt_tokens' => 1_000, 'completion_tokens' => 5, 'prompt_tokens_details' => ['cached_tokens' => 800]],
        ], ['model' => 'llama-3.3-70b-versatile']);

        self::assertSame(
            ['input_tokens' => 200, 'output_tokens' => 5, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 800],
            $anthropic['usage'],
        );
    }

    public function testAResponsesAnswerReportsCachedAndWrittenTokensOnce(): void
    {
        $anthropic = (new OpenAiMessagesTranslator(new MockHttpClient()))->fromResponsesResponse([
            'id' => 'resp_1',
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'hi']]]],
            'usage' => ['input_tokens' => 1_000, 'output_tokens' => 5, 'input_tokens_details' => ['cached_tokens' => 600, 'cache_write_tokens' => 300]],
        ], ['model' => 'gpt-6-astra']);

        self::assertSame(
            ['input_tokens' => 100, 'output_tokens' => 5, 'cache_creation_input_tokens' => 300, 'cache_read_input_tokens' => 600],
            $anthropic['usage'],
        );
    }

    public function testAChatCompletionsStreamIsMeteredWithCachedTokensOnce(): void
    {
        $sse = 'data: '.json_encode(['choices' => [['index' => 0, 'delta' => ['content' => 'hi']]]], \JSON_THROW_ON_ERROR)."\n\n"
            .'data: '.json_encode([
                'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1_000, 'completion_tokens' => 5, 'prompt_tokens_details' => ['cached_tokens' => 800]],
            ], \JSON_THROW_ON_ERROR)."\n\n"
            ."data: [DONE]\n\n";

        $usage = (new OpenAiMessagesTranslator(new MockHttpClient(new MockResponse($sse))))->stream(
            ['model' => 'llama-3.3-70b-versatile', 'max_tokens' => 64, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'gsk_test', 'upstream_url' => 'https://api.anthropic.com', 'provider' => 'groq'],
            static function (array $event): void {
            },
        );

        self::assertSame(200, $usage->inputTokens);
        self::assertSame(800, $usage->cacheReadTokens);
        self::assertSame(1_000, $usage->toRateLimitUsage()['prompt_tokens']);
    }

    public function testAResponsesStreamIsMeteredWithCachedAndWrittenTokensOnce(): void
    {
        $sse = "event: response.output_text.delta\n"
            ."data: {\"type\":\"response.output_text.delta\",\"delta\":\"hi\"}\n\n"
            ."event: response.completed\n"
            .'data: '.json_encode(['type' => 'response.completed', 'response' => [
                'id' => 'resp_1',
                'status' => 'completed',
                'usage' => ['input_tokens' => 1_000, 'output_tokens' => 5, 'input_tokens_details' => ['cached_tokens' => 600, 'cache_write_tokens' => 300]],
            ]], \JSON_THROW_ON_ERROR)."\n\n";

        $usage = (new OpenAiMessagesTranslator(new MockHttpClient(new MockResponse($sse))))->stream(
            ['model' => 'gpt-6-astra', 'max_tokens' => 64, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'sk_test', 'upstream_url' => 'https://api.anthropic.com', 'provider' => 'openai'],
            static function (array $event): void {
            },
        );

        self::assertSame(100, $usage->inputTokens);
        self::assertSame(600, $usage->cacheReadTokens);
        self::assertSame(300, $usage->cacheCreationTokens);
        self::assertSame(1_000, $usage->toRateLimitUsage()['prompt_tokens']);
    }

    public function testAGeminiStreamIsMeteredWithCachedTokensOnce(): void
    {
        $sse = 'data: '.json_encode([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'hi']]]]],
            'usageMetadata' => ['promptTokenCount' => 1_000, 'candidatesTokenCount' => 5, 'cachedContentTokenCount' => 200],
        ], \JSON_THROW_ON_ERROR)."\n\n";

        $usage = (new GeminiMessagesTranslator(new MockHttpClient(new MockResponse($sse))))->stream(
            ['model' => 'gemini-3.5-flash', 'max_tokens' => 32, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'k', 'upstream_url' => 'https://generativelanguage.googleapis.com'],
            static function (array $event): void {
            },
        );

        self::assertSame(800, $usage->inputTokens);
        self::assertSame(200, $usage->cacheReadTokens);
        self::assertSame(1_000, $usage->toRateLimitUsage()['prompt_tokens']);
    }

    /** Google charges what a Gemini 4 request writes to its cache; the gateway names it as Anthropic does. */
    public function testAGemini4AnswerNamesTheTokensItWroteToTheCache(): void
    {
        $anthropic = (new GeminiMessagesTranslator(new MockHttpClient()))->fromGeminiResponse([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'hi']]]]],
            'usageMetadata' => ['promptTokenCount' => 9_000, 'candidatesTokenCount' => 5, 'cachedContentTokenCount' => 5_000],
        ], ['model' => 'gemini-4-neon']);

        self::assertSame(
            ['input_tokens' => 0, 'output_tokens' => 5, 'cache_creation_input_tokens' => 4_000, 'cache_read_input_tokens' => 5_000],
            $anthropic['usage'],
        );
    }

    public function testAGemini4StreamIsMeteredWithTheTokensItWroteToTheCache(): void
    {
        $sse = 'data: '.json_encode([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'hi']]]]],
            'usageMetadata' => ['promptTokenCount' => 9_000, 'candidatesTokenCount' => 5, 'cachedContentTokenCount' => 5_000],
        ], \JSON_THROW_ON_ERROR)."\n\n";

        $usage = (new GeminiMessagesTranslator(new MockHttpClient(new MockResponse($sse))))->stream(
            ['model' => 'gemini-4-neon', 'max_tokens' => 32, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'k', 'upstream_url' => 'https://generativelanguage.googleapis.com'],
            static function (array $event): void {
            },
        );

        self::assertSame([0, 5_000, 4_000], [$usage->inputTokens, $usage->cacheReadTokens, $usage->cacheCreationTokens]);
        self::assertSame(9_000, $usage->toRateLimitUsage()['prompt_tokens']);
    }

    /** $2 per 1M input, $0.20 per 1M cached: 2,000 fresh and 8,000 cached tokens cost $0.0056, not $0.0216. */
    public function testACachedGatewayCallCostsWhatTheSameCallCostsInTheChat(): void
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn('OpenAI');
        $model->method('getProviderId')->willReturn('gpt-test');
        $model->method('getPriceIn')->willReturn(2.0);
        $model->method('getPriceOut')->willReturn(10.0);
        $model->method('getInUnit')->willReturn('per1M');
        $model->method('getOutUnit')->willReturn('per1M');
        $model->method('getJson')->willReturn(['cache_read_price_per_1M' => 0.20]);
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);
        $costs = new CostCalculationService($models, $history, new NullLogger());

        $gateway = MessagesUsage::fromInclusivePrompt(10_000, 0, 8_000)->toRateLimitUsage();
        $viaGateway = $costs->calculateCost($gateway['prompt_tokens'], $gateway['completion_tokens'], $gateway['cached_tokens'], $gateway['cache_creation_tokens'], 1);
        // The chat path hands the upstream's own counts to billing.
        $viaChat = $costs->calculateCost(10_000, 0, 8_000, 0, 1);

        self::assertSame('0.005600', $viaGateway->totalCost);
        self::assertSame($viaChat->totalCost, $viaGateway->totalCost);
    }
}
