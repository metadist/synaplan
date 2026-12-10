<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Catalog\ModelListing;
use App\AI\Catalog\ProviderCapability;
use App\AI\Catalog\ProviderCatalog;
use App\AI\Provider\TensorXProvider;
use App\AI\StructuredOutput\StructuredOutputDialect;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The descriptor is what every table reads; this pins the values a typo
 * would silently change, and that discovery finds the class.
 */
final class TensorXProviderTest extends TestCase
{
    public function testTheDescriptorNamesTheProvider(): void
    {
        $descriptor = TensorXProvider::descriptor();

        self::assertSame('tensorx', $descriptor->name);
        self::assertSame('TensorX', $descriptor->displayName);
        self::assertSame('TENSORX_API_KEY', $descriptor->key?->envVar);
        self::assertSame('https://api.tensorx.ai/v1/chat/completions', $descriptor->chatCompletionsUrl());
        self::assertContains('api.tensorx.ai', $descriptor->hosts());
        self::assertTrue($descriptor->hasCapability(ProviderCapability::Chat));
        self::assertFalse($descriptor->hasCapability(ProviderCapability::Vision), 'vision joins with the priced rows: the key-only vision fallback must not pick it before');
        self::assertSame(['chat'], (new TensorXProvider(new NullLogger()))->getCapabilities());
        self::assertSame('circle-flags:eu', $descriptor->branding->flag);
        self::assertSame('tensorx', $descriptor->branding->helpKey);
    }

    public function testTheKeyIsCheckedAgainstTheModelListThatNeedsIt(): void
    {
        $key = TensorXProvider::descriptor()->key;

        self::assertNotNull($key);
        self::assertSame('https://api.tensorx.ai/v1/models', $key->validation?->url);
        self::assertSame(ModelListing::Lists, $key->modelListing);
    }

    public function testNoModelAsksForAStrictSchemaAndToolUseStaysOnTheRow(): void
    {
        $dialects = TensorXProvider::descriptor()->dialects;

        self::assertSame(StructuredOutputDialect::OPENAI_JSON_SCHEMA, $dialects->structuredOutput);
        self::assertSame([], $dialects->strictSchemaModels, 'TensorX accepts strict and does not enforce it');
        self::assertFalse($dialects->catalogToolUse);
    }

    public function testItIsNeverPickedAutomaticallyAndLiteLlmDoesNotPriceIt(): void
    {
        $descriptor = TensorXProvider::descriptor();

        self::assertNull($descriptor->defaults, 'no catalog rows yet, so nothing to bind');
        self::assertFalse($descriptor->key?->servesChat, 'saving the key must not end the Demo while no row serves chat');
        self::assertFalse($descriptor->pricing->synced);
    }

    public function testStreamedReasoningIsReadFromTheChunk(): void
    {
        $provider = new class(new NullLogger()) extends TensorXProvider {
            /**
             * @param array<string, mixed> $chunk
             */
            public function reasoningOf(array $chunk): ?string
            {
                return $this->streamedReasoning($chunk);
            }
        };

        self::assertSame('thinking', $provider->reasoningOf(['choices' => [['delta' => ['reasoning' => 'thinking']]]]));
        self::assertNull($provider->reasoningOf(['choices' => [['delta' => ['reasoning' => null, 'content' => 'ok']]]]));
        self::assertNull($provider->reasoningOf(['choices' => [['delta' => ['reasoning' => '']]]]));
        self::assertNull($provider->reasoningOf(['choices' => []]));
    }

    public function testDiscoveryFindsTheClass(): void
    {
        self::assertTrue(ProviderCatalog::builtIn()->has('tensorx'));
    }
}
