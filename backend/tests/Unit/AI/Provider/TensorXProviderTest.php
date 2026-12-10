<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Catalog\ModelListing;
use App\AI\Catalog\ProviderCapability;
use App\AI\Catalog\ProviderCatalog;
use App\AI\Provider\TensorXProvider;
use App\AI\StructuredOutput\StructuredOutputDialect;
use App\Model\ModelCatalog;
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
        self::assertTrue($descriptor->hasCapability(ProviderCapability::Vision));
        self::assertSame(['chat', 'vision'], (new TensorXProvider(new NullLogger()))->getCapabilities());
        self::assertSame(['chat' => 'z-ai/glm-5.3', 'vision' => 'z-ai/glm-5.3-flash'], (new TensorXProvider(new NullLogger()))->getDefaultModels());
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

    public function testTheStrongModelAnswersAndTheFastOneSummarizesAndReadsImages(): void
    {
        $descriptor = TensorXProvider::descriptor();
        $defaults = $descriptor->defaults;

        self::assertNotNull($defaults);
        self::assertSame([
            'CHAT' => 'tensorx:z-ai/glm-5.3:chat',
            'SUMMARIZE' => 'tensorx:z-ai/glm-5.3-flash:chat',
            'PIC2TEXT' => 'tensorx:z-ai/glm-5.3-flash:pic2text',
        ], $defaults->bindings, 'no sort, plan, tools or analyze: TensorX does not enforce a strict schema');
        self::assertSame(15, $defaults->preferenceRank);
        self::assertTrue($descriptor->key?->servesChat);
        self::assertFalse($descriptor->pricing->synced, 'the prices are the catalog rows, read from TensorX itself');
    }

    public function testEveryBindingNamesOneCatalogRowWithThePriceOfTheList(): void
    {
        $rows = [];
        foreach (TensorXProvider::descriptor()->defaults->bindings ?? [] as $capability => $key) {
            $found = ModelCatalog::find($key);
            self::assertCount(1, $found, $key);
            $rows[$capability] = [$found[0]['priceIn'], $found[0]['priceOut'], $found[0]['json']['cache_read_price_per_1M'], $found[0]['json']['meta']['jurisdiction']];
        }

        // GET https://api.tensorx.ai/v1/models, 2026-12-10.
        self::assertSame([
            'CHAT' => [1.75, 4.50, 0.4375, 'EU'],
            'SUMMARIZE' => [0.20, 0.50, 0.05, 'EU'],
            'PIC2TEXT' => [0.20, 0.50, 0.05, 'EU'],
        ], $rows);
    }

    public function testTheModelThatReadsNoImagesHasNoVisionFeature(): void
    {
        self::assertNotContains('vision', ModelCatalog::find('tensorx:z-ai/glm-5.3:chat')[0]['json']['features']);
        self::assertContains('vision', ModelCatalog::find('tensorx:z-ai/glm-5.3-flash:chat')[0]['json']['features']);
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
