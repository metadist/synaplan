<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Catalog\ModelListing;
use App\AI\Catalog\ProviderCapability;
use App\AI\Catalog\ProviderCatalog;
use App\AI\Provider\OpenRouterProvider;
use App\AI\StructuredOutput\StructuredOutputDialect;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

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
        self::assertFalse($descriptor->hasCapability(ProviderCapability::Vision), 'vision joins with the priced rows: the key-only vision fallback must not pick it before');
        self::assertSame(['chat'], (new OpenRouterProvider(new NullLogger()))->getCapabilities());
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

    public function testItIsNeverPickedAutomaticallyAndLiteLlmDoesNotPriceIt(): void
    {
        $descriptor = OpenRouterProvider::descriptor();

        self::assertNull($descriptor->defaults, 'no catalog rows yet, so nothing to bind');
        self::assertFalse($descriptor->key?->servesChat, 'saving the key must not end the Demo while no row serves chat');
        self::assertFalse($descriptor->pricing->synced);
        self::assertSame(StructuredOutputDialect::OPENAI_JSON_SCHEMA, $descriptor->dialects->structuredOutput);
        self::assertFalse($descriptor->dialects->catalogToolUse);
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
