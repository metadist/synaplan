<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Catalog\ModelListing;
use App\AI\Catalog\ProviderCapability;
use App\AI\Catalog\ProviderCatalog;
use App\AI\Provider\OpenRouterProvider;
use App\AI\StructuredOutput\StructuredOutputDialect;
use App\Model\ModelCatalog;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The descriptor is what every table reads; this pins the values a typo
 * would silently change, the routing policy every request carries, and that
 * discovery finds the class.
 */
final class OpenRouterProviderTest extends TestCase
{
    public function testTheDescriptorNamesTheProvider(): void
    {
        $descriptor = OpenRouterProvider::descriptor();

        self::assertSame('openrouter', $descriptor->name);
        self::assertSame('OpenRouter', $descriptor->displayName);
        self::assertSame('OPENROUTER_API_KEY', $descriptor->key?->envVar);
        self::assertSame('https://openrouter.ai/api/v1/chat/completions', $descriptor->chatCompletionsUrl());
        self::assertContains('openrouter.ai', $descriptor->hosts());
        self::assertTrue($descriptor->hasCapability(ProviderCapability::Chat));
        self::assertTrue($descriptor->hasCapability(ProviderCapability::Vision));
        self::assertSame(['chat', 'vision'], (new OpenRouterProvider(new NullLogger()))->getCapabilities());
        self::assertSame(['chat' => 'z-ai/glm-5.4', 'vision' => 'z-ai/glm-5.4'], (new OpenRouterProvider(new NullLogger()))->getDefaultModels());
        self::assertSame('circle-flags:un', $descriptor->branding->flag, 'the host varies per request');
        self::assertSame('openrouter', $descriptor->branding->helpKey);
    }

    /**
     * The model list answers without a key, so only `/key` proves one.
     */
    public function testTheKeyIsCheckedWhereAWrongKeyIsRefused(): void
    {
        $key = OpenRouterProvider::descriptor()->key;

        self::assertNotNull($key);
        self::assertSame('https://openrouter.ai/api/v1/key', $key->validation?->url);
        self::assertSame(ModelListing::CredentialsOnly, $key->modelListing);
    }

    public function testTheStrongModelAnswersAndReadsImagesAndIsRankedLast(): void
    {
        $descriptor = OpenRouterProvider::descriptor();
        $defaults = $descriptor->defaults;

        self::assertNotNull($defaults);
        self::assertSame([
            'CHAT' => 'openrouter:z-ai/glm-5.4:chat',
            'SUMMARIZE' => 'openrouter:deepseek/deepseek-v4.1-flash:chat',
            'PIC2TEXT' => 'openrouter:z-ai/glm-5.4:pic2text',
        ], $defaults->bindings, 'no sort, plan, tools or analyze before a schema run on its hosts passes');
        self::assertSame(16, $defaults->preferenceRank);
        self::assertTrue($descriptor->key?->servesChat);
        self::assertFalse($descriptor->pricing->synced);
        self::assertSame(StructuredOutputDialect::OPENAI_JSON_SCHEMA, $descriptor->dialects->structuredOutput);
        self::assertFalse($descriptor->dialects->catalogToolUse);
    }

    /**
     * A row is billed at its own price while OpenRouter charges the host's,
     * so a row above the request's price cap could be answered by no host,
     * and a `~` alias, a `:free` variant or the Auto Router would have no
     * price to bill at all.
     */
    public function testEveryRowIsAPinnedModelPricedWithinTheCapAndNamesNoJurisdiction(): void
    {
        $rows = array_values(array_filter(ModelCatalog::all(), static fn (array $row): bool => 'OpenRouter' === $row['service']));

        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            $slug = $row['providerId'];
            self::assertMatchesRegularExpression('#^[a-z0-9-]+/[a-z0-9.-]+$#', $slug);
            self::assertStringStartsNotWith('openrouter/', $slug);
            self::assertSame($slug, $row['json']['params']['model']);
            self::assertGreaterThan(0.0, $row['priceIn']);
            self::assertLessThanOrEqual(OpenRouterProvider::MAX_PRICE_PROMPT, $row['priceIn']);
            self::assertLessThanOrEqual(OpenRouterProvider::MAX_PRICE_COMPLETION, $row['priceOut']);
            self::assertContains('vision', $row['json']['features']);
            self::assertArrayNotHasKey('jurisdiction', $row['json']['meta'], 'the host varies per request');
            self::assertSame($row['priceIn'], $row['json']['cache_read_price_per_1M'], 'cache prices differ per host: cached input bills as input, not at the default half rate');
        }
    }

    public function testEveryBindingNamesOneCatalogRowWithTheHighestZeroRetentionHostPrice(): void
    {
        $rows = [];
        foreach (OpenRouterProvider::descriptor()->defaults->bindings ?? [] as $capability => $key) {
            $found = ModelCatalog::find($key);
            self::assertCount(1, $found, $key);
            $rows[$capability] = [$found[0]['priceIn'], $found[0]['priceOut']];
        }

        // GET https://openrouter.ai/api/v1/endpoints/zdr, 2026-12-10.
        self::assertSame([
            'CHAT' => [1.40, 4.40],
            'SUMMARIZE' => [0.58, 2.40],
            'PIC2TEXT' => [1.40, 4.40],
        ], $rows);
    }

    public function testEveryChatRequestCarriesTheRoutingPolicyAndNothingElse(): void
    {
        $messages = [['role' => 'user', 'content' => 'Hi']];

        foreach ([false, true] as $stream) {
            $request = self::protectedCall('buildChatOptions', $messages, ['model' => 'qwen/qwen4-35b-a3b'], $stream);

            self::assertIsArray($request);
            self::assertSame([
                'zdr' => true,
                'data_collection' => 'deny',
                'max_price' => ['prompt' => 5.0, 'completion' => 15.0],
            ], $request['provider']);
            self::assertSame('qwen/qwen4-35b-a3b', $request['model']);
            foreach (['user', 'plugins', 'models', 'route', 'transforms'] as $field) {
                self::assertArrayNotHasKey($field, $request);
            }
        }
    }

    public function testAnImageRequestCarriesTheRoutingPolicyToo(): void
    {
        self::assertSame(['provider' => OpenRouterProvider::routingPolicy()], self::protectedCall('visionRequestOptions', 'qwen/qwen4-35b-a3b'));
    }

    public function testStreamedReasoningIsReadFromTheChunk(): void
    {
        self::assertSame('thinking', self::protectedCall('streamedReasoning', ['choices' => [['delta' => ['reasoning' => 'thinking']]]]));
        self::assertNull(self::protectedCall('streamedReasoning', ['choices' => [['delta' => ['reasoning' => null, 'content' => '']]]]));
        self::assertNull(self::protectedCall('streamedReasoning', ['choices' => []]));
    }

    /**
     * OpenRouter streams `content: ""` beside every reasoning delta. An empty
     * text chunk ends the reasoning block downstream, so the answer would
     * show one "Thinking" box per reasoning token.
     */
    public function testTheEmptyContentBesideAReasoningDeltaIsNotPassedOn(): void
    {
        $delta = static fn (array $fields): string => 'data: '.json_encode(['id' => 'gen-1', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'z-ai/glm-5.4', 'choices' => [['index' => 0, 'delta' => $fields, 'finish_reason' => null]]], \JSON_THROW_ON_ERROR)."\n\n";
        $body = $delta(['role' => 'assistant', 'content' => '', 'reasoning' => 'The'])
            .$delta(['role' => 'assistant', 'content' => '', 'reasoning' => ' user'])
            .$delta(['role' => 'assistant', 'content' => 'O'])
            .$delta(['role' => 'assistant', 'content' => '0'])
            .'data: '.json_encode(['id' => 'gen-1', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'z-ai/glm-5.4', 'choices' => [['index' => 0, 'delta' => ['content' => ''], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 2, 'completion_tokens' => 4, 'total_tokens' => 6, 'cost' => 0.0000204]], \JSON_THROW_ON_ERROR)."\n\n"
            ."data: [DONE]\n\n";
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse([$body], ['response_headers' => ['content-type' => 'text/event-stream']]));
        $provider = new OpenRouterProvider(new NullLogger(), 'sk-or-test-key', httpClient: $http);

        $received = [];
        $result = $provider->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $chunk) use (&$received): void {
            $received[] = $chunk;
        }, ['model' => 'z-ai/glm-5.4']);

        self::assertSame([
            ['type' => 'reasoning', 'content' => 'The'],
            ['type' => 'reasoning', 'content' => ' user'],
            'O',
            '0',
            ['type' => 'finish', 'finish_reason' => 'stop'],
        ], $received);
        self::assertSame(6, $result['usage']['total_tokens']);
        self::assertSame(0.0000204, $result['usage']['provider_cost'], 'what OpenRouter charged, read from the last chunk');
    }

    /**
     * The OpenAI client keeps only the token counts of `usage`; the charged
     * amount is read from the bytes of the answer.
     */
    public function testAPlainAnswerCarriesWhatOpenRouterCharged(): void
    {
        $provider = self::providerAnswering(self::completion('OPENROUTER OK', ['prompt_tokens' => 20, 'completion_tokens' => 177, 'total_tokens' => 197, 'cost' => 0.0008068]));

        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']], ['model' => 'z-ai/glm-5.4']);

        self::assertSame('OPENROUTER OK', $result['content']);
        self::assertSame(197, $result['usage']['total_tokens']);
        self::assertSame(0.0008068, $result['usage']['provider_cost']);
    }

    public function testAnAnswerThatNamesNoAmountSaysSoInsteadOfKeepingTheOneBefore(): void
    {
        $bodies = [
            self::completion('one', ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2, 'cost' => 0.5]),
            self::completion('two', ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]),
        ];
        $http = new MockHttpClient(static function () use (&$bodies): MockResponse {
            return new MockResponse((string) array_shift($bodies), ['response_headers' => ['content-type' => 'application/json']]);
        });
        $provider = new OpenRouterProvider(new NullLogger(), 'sk-or-test-key', httpClient: $http);
        $messages = [['role' => 'user', 'content' => 'Hi']];

        $costs = [];
        foreach (['one', 'two'] as $ignored) {
            $usage = $provider->chat($messages, ['model' => 'z-ai/glm-5.4'])['usage'];
            self::assertArrayHasKey('provider_cost', $usage, 'the key says this provider reports a cost');
            $costs[] = $usage['provider_cost'];
        }

        self::assertSame([0.5, null], $costs);
    }

    public function testAnImageAnswerCarriesWhatOpenRouterCharged(): void
    {
        $provider = self::providerAnswering(self::completion('A skyline.', ['prompt_tokens' => 2714, 'completion_tokens' => 162, 'total_tokens' => 2876, 'cost' => 0.0045124]));

        $reply = $provider->explainImageMetered('data:image/png;base64,iVBORw0KGgo=', 'What is this?', ['model' => 'z-ai/glm-5.4']);

        self::assertSame('A skyline.', $reply->content);
        self::assertSame(2714, $reply->usage['prompt_tokens']);
        self::assertSame(0.0045124, $reply->usage['provider_cost']);
    }

    /**
     * The network goes quiet while a model thinks. The client reports that as
     * a chunk without content, and asking such a chunk whether it is the last
     * one throws: the answer must still arrive, with its amount.
     */
    public function testAQuietMomentOnTheWireDoesNotBreakTheAnswer(): void
    {
        $answer = self::completion('OPENROUTER OK', ['prompt_tokens' => 20, 'completion_tokens' => 177, 'total_tokens' => 197, 'cost' => 0.0008068]);
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            [substr($answer, 0, 40), '', substr($answer, 40)],
            ['response_headers' => ['content-type' => 'application/json']],
        ));
        $provider = new OpenRouterProvider(new NullLogger(), 'sk-or-test-key', httpClient: $http);

        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']], ['model' => 'z-ai/glm-5.4']);

        self::assertSame('OPENROUTER OK', $result['content']);
        self::assertSame(0.0008068, $result['usage']['provider_cost']);
    }

    /**
     * @param array<string, int|float> $usage
     */
    private static function completion(string $content, array $usage): string
    {
        return json_encode([
            'id' => 'gen-1',
            'object' => 'chat.completion',
            'created' => 1,
            'model' => 'z-ai/glm-5.4',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
            'usage' => $usage,
        ], \JSON_THROW_ON_ERROR);
    }

    private static function providerAnswering(string $body): OpenRouterProvider
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse($body, ['response_headers' => ['content-type' => 'application/json']]));

        return new OpenRouterProvider(new NullLogger(), 'sk-or-test-key', httpClient: $http);
    }

    public function testDiscoveryFindsTheClass(): void
    {
        self::assertTrue(ProviderCatalog::builtIn()->has('openrouter'));
    }

    /**
     * Calls one of the provider's protected request builders.
     */
    private static function protectedCall(string $method, mixed ...$arguments): mixed
    {
        $provider = new OpenRouterProvider(new NullLogger());

        return (fn (): mixed => $this->{$method}(...$arguments))->call($provider);
    }
}
