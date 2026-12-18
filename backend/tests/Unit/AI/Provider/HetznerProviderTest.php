<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Catalog\InlineImageRule;
use App\AI\Catalog\ModelListing;
use App\AI\Catalog\ProviderCapability;
use App\AI\Catalog\ProviderCatalog;
use App\AI\Provider\Hetzner\HetznerReasoning;
use App\AI\Provider\HetznerProvider;
use App\AI\Provider\ReasoningLevelCatalog;
use App\AI\StructuredOutput\StructuredOutputDialect;
use App\Model\ModelCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The descriptor is what every table reads; this pins the values a typo
 * would silently change, the catalog rows behind every binding, and the
 * reasoning level each request sends.
 */
final class HetznerProviderTest extends TestCase
{
    public function testTheDescriptorNamesTheProvider(): void
    {
        $descriptor = HetznerProvider::descriptor();
        $provider = new HetznerProvider(new NullLogger());

        self::assertSame('hetzner', $descriptor->name);
        self::assertSame('Hetzner', $descriptor->displayName);
        self::assertSame('HETZNER_API_KEY', $descriptor->key?->envVar);
        self::assertSame('https://inference.hetzner.com/v1/chat/completions', $descriptor->chatCompletionsUrl());
        self::assertSame(['inference.hetzner.com'], array_values(array_unique($descriptor->hosts())));
        self::assertTrue($descriptor->hasCapability(ProviderCapability::Chat));
        self::assertTrue($descriptor->hasCapability(ProviderCapability::Vision));
        self::assertTrue($descriptor->hasCapability(ProviderCapability::Embedding));
        self::assertSame(['chat', 'vision', 'embedding'], $provider->getCapabilities());
        self::assertSame(['chat' => 'zai-org/GLM-5.3', 'vision' => 'zai-org/GLM-5.3-Flash', 'embedding' => 'BAAI/bge-m3'], $provider->getDefaultModels());
        self::assertSame('simple-icons:hetzner', $descriptor->branding->icon);
        self::assertSame('circle-flags:eu', $descriptor->branding->flag);
        self::assertSame('hetzner', $descriptor->branding->helpKey);
        self::assertSame(1024, $provider->getDimensions('BAAI/bge-m3'));
        self::assertSame(InlineImageRule::DataUrlsOnly, $descriptor->dialects->inlineImages, 'the public API refuses an image link before the call');
    }

    public function testTheTokenIsCheckedAgainstTheModelListThatNeedsIt(): void
    {
        $key = HetznerProvider::descriptor()->key;

        self::assertNotNull($key);
        self::assertSame('https://inference.hetzner.com/v1/models', $key->validation?->url);
        self::assertSame(ModelListing::Lists, $key->modelListing);
        self::assertTrue($key->servesChat);
        self::assertStringContainsString('hit_', (string) $key->presentation->fieldDescription);
    }

    public function testOnlyTheModelsThatKeepTheSchemaAskForStrict(): void
    {
        $dialects = HetznerProvider::descriptor()->dialects;

        self::assertSame(StructuredOutputDialect::OPENAI_JSON_SCHEMA, $dialects->structuredOutput);
        self::assertSame(['zai-org/glm-5.3-flash', 'aleph-alpha/bienenelfe-1', 'qwen/qwen4-35b-a3b'], $dialects->strictSchemaModels);
        self::assertNotContains('zai-org/glm-5.3', $dialects->strictSchemaModels, 'GLM 5.3 once filled its output with whitespace');
        self::assertFalse($dialects->catalogToolUse);
    }

    public function testHetznerIsRankedLastAndTakesNoRoutingJob(): void
    {
        $descriptor = HetznerProvider::descriptor();
        $defaults = $descriptor->defaults;

        self::assertNotNull($defaults);
        self::assertSame([
            'CHAT' => 'hetzner:zai-org/GLM-5.3:chat',
            'SUMMARIZE' => 'hetzner:zai-org/GLM-5.3-Flash:chat',
            'PIC2TEXT' => 'hetzner:zai-org/GLM-5.3-Flash:pic2text',
        ], $defaults->bindings, 'no sort, plan, tools, analyze or vectorize binding');
        self::assertSame(17, $defaults->preferenceRank, 'after every provider an install may already use');
        self::assertFalse($descriptor->pricing->synced, 'the prices are the catalog rows, read from Hetzner itself');
    }

    public function testEveryBindingNamesOneCatalogRowWithThePriceOfTheList(): void
    {
        $rows = [];
        foreach (HetznerProvider::descriptor()->defaults->bindings ?? [] as $capability => $key) {
            $found = ModelCatalog::find($key);
            self::assertCount(1, $found, $key);
            $rows[$capability] = [$found[0]['priceIn'], $found[0]['priceOut'], $found[0]['json']['cache_read_price_per_1M'], $found[0]['json']['meta']['jurisdiction']];
        }

        // https://www.hetzner.com/ai/inference-api, 2026-12-16, EUR × 1.1165.
        self::assertSame([
            'CHAT' => [0.7034, 2.8136, 0.1764, 'EU'],
            'SUMMARIZE' => [0.1117, 0.4466, 0.0279, 'EU'],
            'PIC2TEXT' => [0.1117, 0.4466, 0.0279, 'EU'],
        ], $rows);
    }

    public function testEveryRowIsAModelHetznerListsAndOnlyImageModelsReadImages(): void
    {
        // GET https://inference.hetzner.com/v1/models, 2026-12-16.
        $listed = ['zai-org/GLM-5.3', 'zai-org/GLM-5.3-Flash', 'Aleph-Alpha/Bienenelfe-1', 'Qwen/Qwen4-35B-A3B', 'BAAI/bge-m3'];
        $rows = self::hetznerRows();

        self::assertCount(6, $rows);
        foreach ($rows as $row) {
            self::assertContains($row['providerId'], $listed, $row['name']);
            self::assertSame($row['providerId'], $row['json']['params']['model'], $row['name']);
            self::assertSame('EU', $row['json']['meta']['jurisdiction'], $row['name']);
            self::assertSame('inference.hetzner.com', $row['json']['meta']['host'], $row['name']);
            $features = $row['json']['features'] ?? [];
            $readsImages = in_array($row['providerId'], ['zai-org/GLM-5.3-Flash', 'Qwen/Qwen4-35B-A3B'], true);
            self::assertSame($readsImages, in_array('vision', $features, true), $row['name']);
        }

        $vectorize = ModelCatalog::find('hetzner:BAAI/bge-m3:vectorize');
        self::assertCount(1, $vectorize);
        self::assertSame(1024, $vectorize[0]['json']['meta']['dimensions'], 'the width of the vector store');
    }

    public function testEveryReasoningRowNamesALevelItsModelLists(): void
    {
        foreach (self::hetznerRows() as $row) {
            if (!in_array('reasoning', $row['json']['features'] ?? [], true)) {
                continue;
            }
            $levels = ReasoningLevelCatalog::levels('Hetzner', $row['providerId'], $row['json']['features']);
            self::assertNotNull($levels, $row['name']);
            self::assertContains($row['json']['reasoning_effort_default'], $levels, $row['name']);
            self::assertNotSame('max', $row['json']['reasoning_effort_default'], $row['name'].' must not default to the most expensive level');
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('efforts')]
    public function testTheRequestCarriesALevelTheModelLists(string $model, array $options, ?string $expected): void
    {
        self::assertSame($expected, HetznerReasoning::effortFor($model, $options));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, ?string}>
     */
    public static function efforts(): iterable
    {
        $glm = 'zai-org/GLM-5.3';
        $qwen = 'Qwen/Qwen4-35B-A3B';
        $elf = 'Aleph-Alpha/Bienenelfe-1';

        yield 'GLM without a signal sends the row default, not its own max' => [$glm, ['modelConfig' => ['reasoning_effort_default' => 'high']], 'high'];
        yield 'GLM without a signal and without a row default sends high, not its own max' => [$glm, [], 'high'];
        yield 'Qwen without a signal and without a row default sends nothing' => [$qwen, [], null];
        yield 'GLM thinking off is its cheapest level' => [$glm, ['reasoning' => false], 'low'];
        yield 'GLM none is clamped to low, not sent as an unknown name' => [$glm, ['reasoning_effort' => 'none'], 'low'];
        yield 'GLM medium is clamped down to low' => [$glm, ['reasoning_effort' => 'medium'], 'low'];
        yield 'GLM max stays max when asked for' => [$glm, ['reasoning_effort' => 'max'], 'max'];
        yield 'Qwen max is clamped to xhigh instead of HTTP 400' => [$qwen, ['reasoning_effort' => 'max'], 'xhigh'];
        yield 'Qwen minimal is clamped to none' => [$qwen, ['reasoning_effort' => 'minimal'], 'none'];
        yield 'Qwen medium is clamped to low' => [$qwen, ['reasoning_effort' => 'MEDIUM'], 'low'];
        yield 'Qwen thinking on without a row default is high' => [$qwen, ['reasoning' => true], 'high'];
        yield 'Bienenelfe thinking off is none' => [$elf, ['reasoning' => false], 'none'];
        yield 'Bienenelfe thinking on takes the row default' => [$elf, ['reasoning' => true, 'modelConfig' => ['reasoning_effort_default' => 'medium']], 'medium'];
        yield 'a row default the model does not list is ignored' => [$elf, ['reasoning' => true, 'modelConfig' => ['reasoning_effort_default' => 'turbo']], 'high'];
        yield 'a model without reasoning features sends nothing' => [$glm, ['reasoning_effort' => 'high', 'modelFeatures' => ['tool_use']], null];
        yield 'the embedding model has no levels' => ['BAAI/bge-m3', ['reasoning_effort' => 'high'], null];
    }

    public function testVisionAsksForTheCheapestLevel(): void
    {
        self::assertSame('low', HetznerReasoning::lowest('zai-org/GLM-5.3-Flash'));
        self::assertSame('none', HetznerReasoning::lowest('Qwen/Qwen4-35B-A3B'));
        self::assertNull(HetznerReasoning::lowest('BAAI/bge-m3'));
    }

    public function testStreamedReasoningIsReadFromTheChunk(): void
    {
        $provider = new class(new NullLogger()) extends HetznerProvider {
            /**
             * @param array<string, mixed> $chunk
             */
            public function reasoningOf(array $chunk): ?string
            {
                return $this->streamedReasoning($chunk);
            }
        };

        self::assertSame('21', $provider->reasoningOf(['choices' => [['delta' => ['reasoning' => '21']]]]));
        self::assertNull($provider->reasoningOf(['choices' => [['delta' => ['reasoning' => null, 'content' => 'ok']]]]));
        self::assertNull($provider->reasoningOf(['choices' => [['delta' => ['reasoning' => '']]]]));
        self::assertNull($provider->reasoningOf(['choices' => []]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function hetznerRows(): array
    {
        $rows = [];
        foreach (range(469, 474) as $id) {
            $row = ModelCatalog::entry($id);
            self::assertNotNull($row, "catalog row {$id}");
            self::assertSame('Hetzner', $row['service']);
            $rows[] = $row;
        }
        $hetzner = array_filter(ModelCatalog::all(), static fn (array $row): bool => 'Hetzner' === ($row['service'] ?? null));
        self::assertCount(6, $hetzner, 'no seventh Hetzner row without a test');

        return $rows;
    }

    public function testDiscoveryFindsTheClass(): void
    {
        self::assertTrue(ProviderCatalog::builtIn()->has('hetzner'));
    }
}
