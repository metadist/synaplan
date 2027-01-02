<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\ModelCatalog;
use App\Service\Usage\CostCalculationService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

class ModelCatalogTest extends TestCase
{
    /**
     * These tests pin the prices the catalog rows author. A dated step in
     * {@see \App\Model\ScheduledPriceSteps} replaces an authored price once
     * its date has passed, so the clock is held before every step.
     * ScheduledPriceStepsTest covers the prices after each date.
     */
    protected function setUp(): void
    {
        Clock::set(new MockClock(new \DateTimeImmutable('2026-11-30 00:00:00', new \DateTimeZone('UTC'))));
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
    }

    public function testFindByServiceAndProviderId(): void
    {
        $results = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat');

        $this->assertNotEmpty($results);
        $this->assertSame('Groq', $results[0]['service']);
        $this->assertSame('qwen/qwen3.6-27b', $results[0]['providerId']);
    }

    /**
     * #1313: single canonical provider key so CamelCase catalog names and
     * lowercase comparison literals can never diverge.
     */
    public function testNormalizeProviderCollapsesCasingAndAliases(): void
    {
        $this->assertSame('anthropic', ModelCatalog::normalizeProvider('Anthropic'));
        $this->assertSame('openai', ModelCatalog::normalizeProvider('OpenAI'));
        $this->assertSame('groq', ModelCatalog::normalizeProvider('  GROQ  '));
        $this->assertSame('huggingface', ModelCatalog::normalizeProvider('Hugging Face'));
        $this->assertSame('huggingface', ModelCatalog::normalizeProvider('huggingface'));
    }

    public function testCollapseCountsByProviderMergesAliasSpellings(): void
    {
        $merged = ModelCatalog::collapseCountsByProvider([
            'huggingface' => ['active' => 2, 'total' => 4],
            'hugging face' => ['active' => 1, 'total' => 1],
            'openai' => ['active' => 3, 'total' => 3],
        ]);

        $this->assertSame([
            'huggingface' => ['active' => 3, 'total' => 5],
            'openai' => ['active' => 3, 'total' => 3],
        ], $merged);
    }

    public function testFindIsCaseInsensitive(): void
    {
        $lower = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat');
        $upper = ModelCatalog::find('GROQ:QWEN/QWEN3.6-27B:CHAT');
        $mixed = ModelCatalog::find('Groq:Qwen/Qwen3.6-27b:Chat');

        $this->assertSame($lower, $upper);
        $this->assertSame($lower, $mixed);
    }

    public function testFindGroupedKeyReturnsAllVariants(): void
    {
        $results = ModelCatalog::find('google:gemini-2.5-pro');

        $this->assertGreaterThan(1, count($results));
        $tags = array_column($results, 'tag');
        $this->assertContains('chat', $tags);
        $this->assertContains('pic2text', $tags);
    }

    public function testFindWithTagReturnsSpecificVariant(): void
    {
        $chatOnly = ModelCatalog::find('google:gemini-2.5-pro:chat');

        $this->assertCount(1, $chatOnly);
        $this->assertSame('chat', $chatOnly[0]['tag']);
    }

    public function testFindUnknownKeyReturnsEmpty(): void
    {
        $this->assertSame([], ModelCatalog::find('nonexistent:model'));
    }

    public function testFindReplacesColonsInProviderIdWithDashes(): void
    {
        $results = ModelCatalog::find('ollama:gpt-oss-120b');

        $this->assertNotEmpty($results);
        $this->assertSame('gpt-oss:120b', $results[0]['providerId']);
    }

    public function testKeysAreUnique(): void
    {
        $keys = ModelCatalog::keys();

        $this->assertCount(count(array_unique($keys)), $keys);
    }

    public function testKeysAreSorted(): void
    {
        $keys = ModelCatalog::keys();
        $sorted = $keys;
        sort($sorted);

        $this->assertSame($sorted, $keys);
    }

    public function testAllModelsHaveRequiredFields(): void
    {
        $required = ['id', 'service', 'name', 'tag', 'providerId', 'selectable', 'active', 'priceIn', 'inUnit', 'priceOut', 'outUnit', 'quality', 'rating', 'json'];

        foreach (ModelCatalog::all() as $i => $model) {
            foreach ($required as $field) {
                $this->assertArrayHasKey($field, $model, "Model at index $i missing '$field'");
            }
        }
    }

    public function testAllModelIdsAreUnique(): void
    {
        $ids = array_column(ModelCatalog::all(), 'id');

        $this->assertCount(count(array_unique($ids)), $ids);
    }

    public function testRerankRowsAreSeededUnselectableWithoutADefaultBinding(): void
    {
        $this->assertSame('rerank', ModelCatalog::CAPABILITY_TAGS['RERANK']);
        $this->assertSame(344, ModelCatalog::findBidByKey('openaicompatible:baai/bge-reranker-v2-m3:rerank'));
        $this->assertSame(345, ModelCatalog::findBidByKey('jina:jina-reranker-v2-base-multilingual:rerank'));
        $this->assertSame(346, ModelCatalog::findBidByKey('cohere:rerank-v3.5:rerank'));
        $this->assertSame(347, ModelCatalog::findBidByKey('voyage:rerank-2:rerank'));
        foreach (ModelCatalog::all() as $row) {
            if ('rerank' !== $row['tag']) {
                continue;
            }
            $this->assertSame(0, $row['selectable']);
            $this->assertSame(1, $row['active']);
        }
    }

    public function testJinaRerankerCarriesJinasCurrentRate(): void
    {
        // $0.05/1M input tokens since Jina's May 2025 increase (api.jina.ai/v1/models,
        // read 2026-09-10). The old $0.02 sat in the catalog for months because the
        // drift check compared against LiteLLM, which lists yet another value.
        $row = ModelCatalog::find('jina:jina-reranker-v2-base-multilingual:rerank')[0];

        $this->assertSame(0.05, $row['priceIn']);
        $this->assertSame('per1M', $row['inUnit']);
        $this->assertSame(0, $row['priceOut']);
        $this->assertSame('-', $row['outUnit']);
    }

    /**
     * LITELLM_DEVIATIONS silences a verified LiteLLM error in the daily drift
     * check. An entry is only meaningful while (a) the row it names exists and
     * (b) the pinned LiteLLM value actually differs from the catalog — an entry
     * that equals the catalog would silence nothing and hide a real drift later.
     */
    public function testLitellmDeviationsPointAtLiveRowsAndDifferFromTheCatalog(): void
    {
        $deviations = ModelCatalog::litellmDeviations();

        // An empty registry is the healthy state: LiteLLM agrees with every
        // catalog price, so there is nothing to silence. This keeps the key
        // format guarded for whatever the registry records next.
        $this->assertSame(
            array_keys($deviations),
            array_values(array_filter(
                array_keys($deviations),
                static fn (string $key): bool => str_contains($key, ':'),
            )),
            'every LITELLM_DEVIATIONS key must read "<normalized service>:<providerId>"',
        );

        foreach ($deviations as $key => $entry) {
            [$service, $providerId] = explode(':', $key, 2);

            $rows = array_values(array_filter(
                ModelCatalog::all(),
                static fn (array $row): bool => ModelCatalog::normalizeProvider($row['service']) === $service
                    && $row['providerId'] === $providerId
                    && 1 === $row['active'],
            ));
            $this->assertNotEmpty($rows, "LITELLM_DEVIATIONS[$key] names no active catalog row");
            $this->assertSame($key, ModelCatalog::litellmDeviationKey($rows[0]['service'], $rows[0]['providerId']));

            foreach (['source', 'verifiedOn', 'reason'] as $field) {
                $this->assertArrayHasKey($field, $entry, "LITELLM_DEVIATIONS[$key] lacks '$field'");
            }
            // An in/out pin is a pair; a cache or long-context pin stands alone
            // (docs/PRICE_DRIFT_PROCEDURE.md, Path B).
            $pinsInOut = isset($entry['litellm_in']) || isset($entry['litellm_out']);
            $this->assertSame($pinsInOut, isset($entry['litellm_in'], $entry['litellm_out']), "LITELLM_DEVIATIONS[$key] pins only one of litellm_in / litellm_out");
            $dimensionPins = array_diff(array_keys($entry), ['litellm_in', 'litellm_out', 'source', 'verifiedOn', 'reason']);
            $this->assertTrue($pinsInOut || [] !== $dimensionPins, "LITELLM_DEVIATIONS[$key] pins no LiteLLM value");
            $this->assertStringStartsWith('https://', $entry['source'], "LITELLM_DEVIATIONS[$key]: source must be a URL the next person can open");
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $entry['verifiedOn'], "LITELLM_DEVIATIONS[$key]: verifiedOn must be YYYY-MM-DD");
            $this->assertNotSame('', trim($entry['reason']), "LITELLM_DEVIATIONS[$key]: reason must say what LiteLLM got wrong");

            foreach ($rows as $row) {
                $pricingMode = $row['json']['pricing_mode'] ?? 'per_token';
                $this->assertArrayNotHasKey(
                    'resolution_prices',
                    $row['json'],
                    "LITELLM_DEVIATIONS[$key]: tiered rows are compared per tier and cannot be pinned",
                );

                if (array_key_exists('litellm_cache_read', $entry)) {
                    $this->assertArrayHasKey('cache_read_price_per_1M', $row['json'], "LITELLM_DEVIATIONS[$key] pins a cache read the catalog does not author");
                    $this->assertGreaterThan(1e-9, abs((float) $row['json']['cache_read_price_per_1M'] - $entry['litellm_cache_read']), "LITELLM_DEVIATIONS[$key] pins the catalog's own cache read — the entry silences nothing; delete it");
                }
                if (!$pinsInOut) {
                    continue;
                }

                [$catalogIn, $catalogOut] = 'per_token' === $pricingMode
                    ? [(float) $row['priceIn'], (float) $row['priceOut']]
                    : [
                        CostCalculationService::normaliseToPerUnit((float) $row['priceIn'], $row['inUnit']),
                        CostCalculationService::normaliseToPerUnit((float) $row['priceOut'], $row['outUnit']),
                    ];

                $this->assertTrue(
                    abs($catalogIn - $entry['litellm_in']) > 1e-9 || abs($catalogOut - $entry['litellm_out']) > 1e-9,
                    "LITELLM_DEVIATIONS[$key] pins the catalog's own price — the entry silences nothing; delete it",
                );
            }
        }
    }

    /**
     * #2957: LiteLLM stores Scaleway's euro list for DeepSeek V4 Flash 0731
     * (in 0.40 / cached 0.08 / out 0.80) as US dollars. The catalog keeps the
     * USD conversion. One entry covers the single chat row.
     */
    public function testScalewayDeepseekFlashDeviationPinsEuroRatesAsDollars(): void
    {
        $entry = ModelCatalog::litellmDeviations()['scaleway:deepseek-v4-flash-0731'] ?? null;

        $this->assertNotNull($entry, 'LITELLM_DEVIATIONS must record the verified Scaleway euro-as-dollar error');
        $this->assertSame(0.40, $entry['litellm_in']);
        $this->assertSame(0.80, $entry['litellm_out']);
        $this->assertSame(0.08, $entry['litellm_cache_read']);
        $this->assertSame('https://www.scaleway.com/en/pricing/model-as-a-service/', $entry['source']);
        $this->assertSame('2026-11-15', $entry['verifiedOn']);
        $this->assertNotSame('', trim($entry['reason']));
        $this->assertSame(
            [426],
            array_map(static fn (array $row): int => $row['id'], ModelCatalog::find('scaleway:deepseek-v4-flash-0731')),
        );
    }

    /**
     * On a row with `resolution_prices` billing charges from the tier table and
     * `priceOut` is only its fallback. The drift check therefore compares the
     * tiers and skips the headline — which is safe only while the headline IS one
     * of the tiers (LiteLLM's base = cheapest tier, ours = default render; both
     * conventions are fine, an invented number is not).
     */
    public function testResolutionTieredRowsUseOneOfTheirOwnTiersAsHeadline(): void
    {
        $seen = 0;

        foreach (ModelCatalog::all() as $row) {
            $tiers = $row['json']['resolution_prices'] ?? null;
            if (!is_array($tiers)) {
                continue;
            }
            ++$seen;

            $matches = array_filter($tiers, static fn ($price): bool => abs((float) $price - (float) $row['priceOut']) < 1e-9);
            $this->assertNotEmpty(
                $matches,
                sprintf('BID %d: priceOut %s is none of its resolution_prices (%s)', $row['id'], $row['priceOut'], json_encode($tiers)),
            );
        }

        $this->assertGreaterThan(0, $seen, 'expected at least one resolution-tiered row');
    }

    public function testUpsertDoesNotOverwriteSelectableOnExistingRerankRow(): void
    {
        $model = null;
        foreach (ModelCatalog::all() as $row) {
            if ('rerank' === $row['tag']) {
                $model = $row;
                break;
            }
        }
        $this->assertNotNull($model);

        $connection = $this->createMock(Connection::class);
        // @phpstan-ignore-next-line
        $connection
            ->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('INSERT INTO BMODELS'),
                    $this->logicalNot($this->stringContains('BSELECTABLE = VALUES(BSELECTABLE)'))
                )
            );

        ModelCatalog::upsert($connection, $model);
    }

    public function testUpsertCallsExecuteStatement(): void
    {
        $connection = $this->createMock(Connection::class);
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];

        // @phpstan-ignore-next-line
        $connection
            ->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->stringContains('INSERT INTO BMODELS'),
                $this->callback(fn (array $params) => $params[0] === $model['id'] && $params[1] === $model['service'])
            );

        ModelCatalog::upsert($connection, $model);
    }

    /**
     * The seeder and every key lookup find a model by provider, provider
     * model id and task. Two catalog rows with the same three would be one
     * model to them.
     */
    public function testNoTwoCatalogRowsAreTheSameModel(): void
    {
        $ids = [];
        foreach (ModelCatalog::all() as $row) {
            $ids[ModelCatalog::identity($row)][] = $row['id'];
        }

        $this->assertSame([], array_filter($ids, static fn (array $rows): bool => count($rows) > 1));
    }

    public function testIdentityIgnoresTheIdAndTheSpellingOfTheProvider(): void
    {
        $row = ['id' => 1, 'service' => 'Groq', 'providerId' => 'openai/GPT-oss-120b', 'tag' => 'chat'];

        $this->assertSame(
            ModelCatalog::identity($row),
            ModelCatalog::identity(['id' => 99, 'service' => ' groq ', 'providerId' => 'openai/gpt-oss-120b', 'tag' => 'CHAT']),
        );
        $this->assertNotSame(ModelCatalog::identity($row), ModelCatalog::identity(array_merge($row, ['tag' => 'pic2text'])));
    }

    /**
     * BMODELS.BCATALOGKEY is unique and 191 characters wide: every catalog
     * row needs a key of its own that fits, and that key finds that row.
     */
    public function testEveryCatalogRowHasAKeyOfItsOwn(): void
    {
        $keys = [];
        foreach (ModelCatalog::all() as $row) {
            $key = ModelCatalog::key($row);
            $this->assertArrayNotHasKey($key, $keys, "{$key} names two catalog rows");
            $this->assertLessThanOrEqual(191, strlen($key), $key);
            $this->assertSame([$row], ModelCatalog::find($key));
            $keys[$key] = true;
        }
    }

    public function testTheKeyIsLowerCaseWithTheColonsOfTheProviderIdAsDashes(): void
    {
        $this->assertSame('ollama:qwen3-8b:chat', ModelCatalog::keyOf('Ollama', 'qwen3:8b', 'CHAT'));
        $this->assertSame('ollama:qwen3-8b', ModelCatalog::shortKeyOf('Ollama', 'qwen3:8b'));
        $this->assertSame('ollama:qwen3-8b:chat', ModelCatalog::key(['service' => 'Ollama', 'providerId' => 'qwen3:8b', 'tag' => 'chat']));
    }

    public function testEnableInsertsMissingModel(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];

        $statements = [];
        $connection->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = [$sql, $params];

                return 1;
            });

        ModelCatalog::enable($connection, $model);

        $this->assertCount(2, $statements);
        $this->assertStringContainsString('INSERT INTO BMODELS', $statements[0][0]);
        $this->assertSame(['UPDATE BMODELS SET BCATALOGKEY = ? WHERE BID = ?', [ModelCatalog::key($model), $model['id']]], $statements[1]);
    }

    /**
     * Two writers adding the same model under free ids both insert a row;
     * the unique key lets one of them keep it. The other one's row must go
     * with its refused key, not stay behind as a keyless copy.
     */
    public function testARefusedKeyTakesItsInsertedRowWithIt(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('lastInsertId')->willReturn('900');
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->never())->method('commit');
        $connection->expects($this->once())->method('rollBack');
        $connection->method('executeStatement')->willReturnCallback(
            static fn (string $sql): int => str_contains($sql, 'BCATALOGKEY')
                ? throw new \RuntimeException('Duplicate entry for key uniq_bmodels_catalogkey') : 1,
        );
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];

        $this->expectExceptionMessage('uniq_bmodels_catalogkey');

        ModelCatalog::insert($connection, array_merge($model, ['id' => null]));
    }

    public function testEnableExistingModelRestoresVisibilityFlagsToCatalogValues(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn('42');
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];

        // Only the operator-owned visibility flags are written — an admin's
        // price or name edits must survive an enable like they survive a re-seed.
        // @phpstan-ignore-next-line
        $connection
            ->expects($this->once())
            ->method('executeStatement')
            ->with(
                'UPDATE BMODELS SET BACTIVE = ?, BSELECTABLE = ? WHERE BID = ?',
                [$model['active'], $model['selectable'], 42]
            );

        ModelCatalog::enable($connection, $model);
    }

    /**
     * Disabling must never DELETE: BMESSAGES references the BID, and
     * ModelSeeder re-inserts any absent catalog row on the next container
     * start — which is exactly how the old DELETE-based disable silently
     * reverted itself.
     */
    public function testDisableDeactivatesExistingRowWithoutDeleting(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn('42');
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];

        // @phpstan-ignore-next-line
        $connection
            ->expects($this->once())
            ->method('executeStatement')
            ->with(
                'UPDATE BMODELS SET BACTIVE = 0, BSELECTABLE = 0 WHERE BID = ?',
                [42]
            );

        ModelCatalog::disable($connection, $model);
    }

    public function testDisableInsertsMissingRowSoTheDeactivationSurvivesReseed(): void
    {
        $connection = $this->createMock(Connection::class);
        // No row with its key, and the catalog's id is free.
        $connection->method('fetchOne')->willReturn(false);
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];

        $statements = [];
        $connection->method('executeStatement')
            ->willReturnCallback(static function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 1;
            });

        ModelCatalog::disable($connection, $model);

        $this->assertCount(3, $statements);
        $this->assertStringContainsString('INSERT INTO BMODELS', $statements[0]);
        $this->assertStringContainsString('UPDATE BMODELS SET BCATALOGKEY = ?', $statements[1]);
        $this->assertStringContainsString('UPDATE BMODELS SET BACTIVE = 0, BSELECTABLE = 0', $statements[2]);
        foreach ($statements as $sql) {
            $this->assertStringNotContainsString('DELETE', $sql);
        }
    }

    public function testFindByServiceMatchesCaseInsensitivelyAndCollapsesAliases(): void
    {
        $lower = ModelCatalog::findByService('groq');
        $upper = ModelCatalog::findByService('  GROQ ');

        $this->assertNotEmpty($lower);
        $this->assertSame($lower, $upper);
        $this->assertSame(['Groq'], array_unique(array_column($lower, 'service')));

        // The 'Hugging Face' alias must resolve like the canonical name (#1313).
        $this->assertSame(
            ModelCatalog::findByService('huggingface'),
            ModelCatalog::findByService('Hugging Face')
        );

        $this->assertSame([], ModelCatalog::findByService('skynet'));
    }

    public function testServiceNamesAreKeyedByNormalizedName(): void
    {
        $names = ModelCatalog::serviceNames();

        $this->assertSame('Groq', $names['groq']);
        $this->assertSame('OpenAI', $names['openai']);
        $this->assertSame('Ollama', $names['ollama']);

        foreach (array_keys($names) as $key) {
            $this->assertSame(ModelCatalog::normalizeProvider($key), $key);
        }
    }

    public function testUpsertSqlDoesNotOverwriteOperatorOwnedFields(): void
    {
        $connection = $this->createMock(Connection::class);
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];

        // @phpstan-ignore-next-line
        $connection
            ->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->callback(static function (string $sql): bool {
                    // Catalog-owned columns must appear in the UPDATE clause.
                    foreach (['BSERVICE', 'BNAME', 'BTAG', 'BPROVID', 'BPRICEIN', 'BPRICEOUT', 'BJSON'] as $catalogOwned) {
                        if (!str_contains($sql, sprintf('%s = VALUES(%s)', $catalogOwned, $catalogOwned))) {
                            return false;
                        }
                    }

                    // Operator-owned columns MUST NOT appear in the UPDATE clause —
                    // otherwise admin-toggled values would be wiped on every container restart.
                    [, $updateClause] = explode('ON DUPLICATE KEY UPDATE', $sql, 2);
                    foreach (['BSELECTABLE', 'BACTIVE', 'BISDEFAULT'] as $operatorOwned) {
                        if (str_contains($updateClause, sprintf('%s = VALUES(%s)', $operatorOwned, $operatorOwned))) {
                            return false;
                        }
                    }

                    return true;
                }),
            );

        ModelCatalog::upsert($connection, $model);
    }

    public function testFindBidByKeyResolvesUniqueMatch(): void
    {
        $bid = ModelCatalog::findBidByKey('openai:gpt-6.2-sol:chat');

        $this->assertNotNull($bid);
        $found = ModelCatalog::find('openai:gpt-6.2-sol:chat');
        $this->assertSame((int) $found[0]['id'], $bid);
    }

    public function testFindBidByKeyReturnsNullForAmbiguousKey(): void
    {
        // Bare service:providerId for openai:gpt-6.2-sol matches both chat + pic2text variants,
        // so it intentionally cannot resolve to a single BID — callers must add the tag suffix.
        $this->assertNull(ModelCatalog::findBidByKey('openai:gpt-6.2-sol'));
    }

    public function testFindBidByKeyReturnsNullForUnknownKey(): void
    {
        $this->assertNull(ModelCatalog::findBidByKey('nonexistent:provider:chat'));
    }

    /**
     * GPT-6 Astra — OpenAI flagship added 2026-09-04. Chat + vision share the
     * same upstream id, official $10/$50 per-1M pricing, $1/1M cached input,
     * and the >272k long-context 2x/1.5x tier via CONTEXT_PRICING.
     */
    public function testGpt6AstraModelsAreAvailableWithExpectedApiIds(): void
    {
        $astra = ModelCatalog::find('openai:gpt-6-astra');

        $this->assertCount(2, $astra, 'Expected gpt-6-astra chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($astra, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6-astra:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6-astra:pic2text'));
        $this->assertNull(ModelCatalog::findBidByKey('openai:gpt-6-astra'));

        foreach ($astra as $variant) {
            $this->assertSame('OpenAI', $variant['service']);
            $this->assertSame('gpt-6-astra', $variant['providerId']);
            $this->assertSame('gpt-6-astra', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(10.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(50.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(1.0, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('responses', $variant['json']['meta']['api'] ?? null);
            $this->assertSame('1050000', $variant['json']['meta']['context_window'] ?? null);
            $this->assertContains('reasoning', $variant['json']['features'] ?? []);
        }

        $chat = ModelCatalog::find('openai:gpt-6-astra:chat')[0];
        $this->assertContains('tool_use', $chat['json']['features'] ?? []);
        $this->assertSame('medium', $chat['json']['meta']['reasoning_effort_default'] ?? null);

        $tier = ModelCatalog::contextPricing('gpt-6-astra');
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(20.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(75.0, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(2.0, $tier['cache_price_in_above'] ?? 0.0, 1e-9);
    }

    /**
     * GPT-6 Sol — released 2026-09-22. Chat + vision share the same upstream
     * id, official $2/$10 per-1M pricing, $0.20/1M cached input, and the
     * >272k long-context 2x/1.5x tier via CONTEXT_PRICING.
     */
    public function testGpt6SolModelsAreAvailableWithExpectedApiIds(): void
    {
        $sol = ModelCatalog::find('openai:gpt-6-sol');

        $this->assertCount(2, $sol, 'Expected gpt-6-sol chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($sol, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6-sol:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6-sol:pic2text'));

        foreach ($sol as $variant) {
            $this->assertSame('OpenAI', $variant['service']);
            $this->assertSame('gpt-6-sol', $variant['providerId']);
            $this->assertSame('gpt-6-sol', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(2.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(10.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.20, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('responses', $variant['json']['meta']['api'] ?? null);
        }

        $tier = ModelCatalog::contextPricing('gpt-6-sol');
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(4.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(15.0, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(0.40, $tier['cache_price_in_above'] ?? 0.0, 1e-9);
    }

    /**
     * GPT-6.1 Sol — released 2026-09-29. Same $2/$10 list price as GPT-6 Sol,
     * but cached input is $0.10/1M (0.05x), not 0.1x.
     */
    public function testGpt61SolModelsAreAvailableWithExpectedApiIds(): void
    {
        $sol = ModelCatalog::find('openai:gpt-6.1-sol');

        $this->assertCount(2, $sol, 'Expected gpt-6.1-sol chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($sol, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6.1-sol:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6.1-sol:pic2text'));

        foreach ($sol as $variant) {
            $this->assertSame('OpenAI', $variant['service']);
            $this->assertSame('gpt-6.1-sol', $variant['providerId']);
            $this->assertSame('gpt-6.1-sol', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(2.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(10.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.10, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('responses', $variant['json']['meta']['api'] ?? null);
        }

        $tier = ModelCatalog::contextPricing('gpt-6.1-sol');
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(4.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(15.0, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(0.20, $tier['cache_price_in_above'] ?? 0.0, 1e-9);
    }

    /**
     * GPT-6.1 Terra — $1/$5 per 1M, cached input $0.05 (0.05x), and the same
     * 272k long-context tier as the rest of GPT-6.1.
     */
    public function testGpt61TerraModelsAreAvailableWithExpectedApiIds(): void
    {
        $terra = ModelCatalog::find('openai:gpt-6.1-terra');

        $this->assertCount(2, $terra, 'Expected gpt-6.1-terra chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($terra, 'tag'));
        $this->assertSame(455, ModelCatalog::findBidByKey('openai:gpt-6.1-terra:chat'));
        $this->assertSame(456, ModelCatalog::findBidByKey('openai:gpt-6.1-terra:pic2text'));

        foreach ($terra as $variant) {
            $this->assertSame('OpenAI', $variant['service']);
            $this->assertSame('gpt-6.1-terra', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(1.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(5.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.05, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('responses', $variant['json']['meta']['api'] ?? null);
        }

        $tier = ModelCatalog::contextPricing('gpt-6.1-terra');
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(2.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(7.5, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(0.10, $tier['cache_price_in_above'] ?? 0.0, 1e-9);
    }

    /**
     * GPT Image 2.6, GPT-Live 1.1 and GPT Transcribe join the catalog as
     * plain rows of capabilities that already exist, each on its own BID.
     */
    public function testNewOpenAiImageVoiceAndTranscriptionRowsAreSelectable(): void
    {
        $expected = [
            'openai:gpt-image-2.6-flare:text2pic' => 457,
            'openai:gpt-image-2.6-sunburst:text2pic' => 458,
            'openai:gpt-live-1.1:voice2voice' => 459,
            'openai:gpt-transcribe:sound2text' => 454,
        ];

        foreach ($expected as $key => $bid) {
            $this->assertSame($bid, ModelCatalog::findBidByKey($key), $key);
            $row = ModelCatalog::find($key)[0];
            $this->assertSame(1, $row['active'], $key);
            $this->assertSame(1, $row['selectable'], $key);
            $this->assertFalse(ModelCatalog::isRetired($bid), $key);
        }

        foreach (['gpt-image-2.6-flare', 'gpt-image-2.6-sunburst'] as $image) {
            $row = ModelCatalog::find('openai:'.$image.':text2pic')[0];
            $this->assertSame('per_image', $row['json']['pricing_mode'] ?? null);
            $this->assertSame(['low', 'medium', 'high', 'xhigh', 'max'], array_keys($row['json']['quality_prices'] ?? []));
        }

        $transcribe = ModelCatalog::find('openai:gpt-transcribe:sound2text')[0];
        $this->assertSame('per_second', $transcribe['json']['pricing_mode'] ?? null);
        $this->assertEqualsWithDelta(0.0045, (float) $transcribe['priceIn'], 1e-9);
        $this->assertSame('permin', $transcribe['inUnit']);
    }

    /**
     * Mistral Large 3 stays on its own id. The floating alias now serves
     * Large 4, which has its own rows at the published GA rate.
     */
    public function testMistralLarge3IsPinnedOffTheMovingAlias(): void
    {
        $rows = ModelCatalog::find('mistral:mistral-large-2512');

        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame(245, $row['id']);
        $this->assertSame('Mistral Large 3', $row['name']);
        $this->assertSame('chat', $row['tag']);
        $this->assertSame('mistral-large-2512', $row['providerId']);
        $this->assertSame('mistral-large-2512', $row['json']['params']['model'] ?? null);
        $this->assertEqualsWithDelta(0.50, (float) $row['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(1.50, (float) $row['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.05, (float) ($row['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
        $this->assertNull(ModelCatalog::findBidByKey('mistral:mistral-large-latest:chat'));
    }

    /**
     * Mistral Large 4 is a pinned id at the published GA rate ($0.70 / $2.10).
     */
    public function testMistralLarge4IsPinnedToItsOwnIdAndPublishedPrice(): void
    {
        $rows = ModelCatalog::find('mistral:mistral-large-4');

        $this->assertCount(2, $rows, 'Expected mistral-large-4 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($rows, 'tag'));
        $this->assertNotSame(
            ModelCatalog::findBidByKey('mistral:mistral-large-2512:chat'),
            ModelCatalog::findBidByKey('mistral:mistral-large-4:chat'),
        );

        foreach ($rows as $row) {
            $this->assertSame('Mistral', $row['service']);
            $this->assertSame('mistral-large-4', $row['providerId']);
            $this->assertSame('mistral-large-4', $row['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(0.70, (float) $row['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(2.10, (float) $row['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.07, (float) ($row['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
        }

        $chat = ModelCatalog::find('mistral:mistral-large-4:chat')[0];
        $this->assertSame('524288', $chat['json']['meta']['context_window'] ?? null);
        $this->assertContains('reasoning', $chat['json']['features'] ?? []);
        $this->assertContains('vision', $chat['json']['features'] ?? []);
        // Mistral runs `high` when no level is sent; the chat must not start lower.
        $this->assertSame('high', $chat['json']['meta']['reasoning_effort_default'] ?? null);
    }

    /**
     * Mistral 5 Flash and Nano (Public Preview): pinned ids, Standard-tier
     * prices, 1M context, chat and vision rows on the same model.
     *
     * @return iterable<string, array{string, float, float, float}>
     */
    public static function mistral5Provider(): iterable
    {
        yield 'flash' => ['mistral-5-flash', 0.21, 0.60, 0.025];
        yield 'nano' => ['mistral-5-nano', 0.105, 0.30, 0.0125];
    }

    #[DataProvider('mistral5Provider')]
    public function testMistral5ModelsArePinnedWithPublishedPrices(string $id, float $in, float $out, float $cached): void
    {
        $rows = ModelCatalog::find('mistral:'.$id);

        $this->assertCount(2, $rows, "Expected {$id} chat + vision variants");
        $this->assertSame(['chat', 'pic2text'], array_column($rows, 'tag'));

        foreach ($rows as $row) {
            $this->assertSame('Mistral', $row['service']);
            $this->assertSame($id, $row['providerId']);
            $this->assertSame($id, $row['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta($in, (float) $row['priceIn'], 1e-9);
            $this->assertEqualsWithDelta($out, (float) $row['priceOut'], 1e-9);
            $this->assertEqualsWithDelta($cached, (float) ($row['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
        }

        $chat = ModelCatalog::find('mistral:'.$id.':chat')[0];
        $this->assertSame('1048576', $chat['json']['meta']['context_window'] ?? null);
        $this->assertSame(['vision', 'reasoning', 'tool_use'], $chat['json']['features'] ?? null);
        $this->assertSame(['mistral', 'EU'], [$chat['json']['meta']['family'] ?? null, $chat['json']['meta']['jurisdiction'] ?? null]);
    }

    /**
     * GPT-6.3 Astra: $8/$40 per 1M, cached input $0.40/1M, >272k tier
     * (16 / 60, cache 0.80). The API rejects reasoning effort `none`.
     */
    public function testGpt63AstraModelsAreAvailableWithExpectedApiIds(): void
    {
        $astra = ModelCatalog::find('openai:gpt-6.3-astra');

        $this->assertCount(2, $astra, 'Expected gpt-6.3-astra chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($astra, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6.3-astra:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6.3-astra:pic2text'));

        foreach ($astra as $variant) {
            $this->assertSame('OpenAI', $variant['service']);
            $this->assertSame('gpt-6.3-astra', $variant['providerId']);
            $this->assertSame('gpt-6.3-astra', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(8.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(40.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.40, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('responses', $variant['json']['meta']['api'] ?? null);
        }

        $tier = ModelCatalog::contextPricing('gpt-6.3-astra');
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(16.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(60.0, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(0.80, $tier['cache_price_in_above'] ?? 0.0, 1e-9);
    }

    /**
     * GPT-6.2 Astra: $8/$40 per 1M, cached input $0.40/1M, >272k tier
     * (16 / 60, cache 0.80). The API rejects reasoning effort `none`.
     */
    public function testGpt62AstraModelsAreAvailableWithExpectedApiIds(): void
    {
        $astra = ModelCatalog::find('openai:gpt-6.2-astra');

        $this->assertCount(2, $astra, 'Expected gpt-6.2-astra chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($astra, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6.2-astra:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6.2-astra:pic2text'));

        foreach ($astra as $variant) {
            $this->assertSame('OpenAI', $variant['service']);
            $this->assertSame('gpt-6.2-astra', $variant['providerId']);
            $this->assertSame('gpt-6.2-astra', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(8.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(40.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.40, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('responses', $variant['json']['meta']['api'] ?? null);
        }

        $tier = ModelCatalog::contextPricing('gpt-6.2-astra');
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(16.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(60.0, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(0.80, $tier['cache_price_in_above'] ?? 0.0, 1e-9);
    }

    /**
     * GPT-6.2 Sol: $2/$10 per 1M, cached input $0.10/1M, >272k tier
     * (4 / 15, cache 0.20). The API rejects reasoning effort `none`.
     */
    public function testGpt62SolModelsAreAvailableWithExpectedApiIds(): void
    {
        $sol = ModelCatalog::find('openai:gpt-6.2-sol');

        $this->assertCount(2, $sol, 'Expected gpt-6.2-sol chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($sol, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6.2-sol:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6.2-sol:pic2text'));

        foreach ($sol as $variant) {
            $this->assertSame('OpenAI', $variant['service']);
            $this->assertSame('gpt-6.2-sol', $variant['providerId']);
            $this->assertSame('gpt-6.2-sol', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(2.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(10.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.10, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('responses', $variant['json']['meta']['api'] ?? null);
        }

        $tier = ModelCatalog::contextPricing('gpt-6.2-sol');
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(4.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(15.0, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(0.20, $tier['cache_price_in_above'] ?? 0.0, 1e-9);
    }

    /**
     * GPT-6 Luna — released 2026-09-22. Chat + vision share the same upstream
     * id, official $0.10/$0.50 per-1M pricing, $0.01/1M cached input, and the
     * >272k long-context 2x/1.5x tier via CONTEXT_PRICING.
     */
    public function testGpt6LunaModelsAreAvailableWithExpectedApiIds(): void
    {
        $luna = ModelCatalog::find('openai:gpt-6-luna');

        $this->assertCount(2, $luna, 'Expected gpt-6-luna chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($luna, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6-luna:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('openai:gpt-6-luna:pic2text'));

        foreach ($luna as $variant) {
            $this->assertSame('OpenAI', $variant['service']);
            $this->assertSame('gpt-6-luna', $variant['providerId']);
            $this->assertSame('gpt-6-luna', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(0.10, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(0.50, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.01, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('responses', $variant['json']['meta']['api'] ?? null);
        }

        $tier = ModelCatalog::contextPricing('gpt-6-luna');
        $this->assertNotNull($tier);
        $this->assertSame(272000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(0.20, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(0.75, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(0.02, $tier['cache_price_in_above'] ?? 0.0, 1e-9);
    }

    /**
     * Official cached-input rates per 1M tokens, verified against
     * https://developers.openai.com/api/docs/pricing and
     * https://ai.google.dev/gemini-api/docs/pricing on 2026-09-04.
     *
     * Every one of these reads at 0.1x the input rate. CostCalculationService
     * falls back to 50% when a row authors nothing, which over-billed cached
     * tokens 5x across the whole GPT-5+ and Gemini Pro lineup — so an explicit
     * price on each row is what keeps billing correct, not a nice-to-have.
     *
     * @return array<string, array{0: string, 1: float}>
     */
    public static function cachedInputRateProvider(): array
    {
        return [
            'gpt-6-astra' => ['openai:gpt-6-astra', 1.00],
            'gpt-6-sol' => ['openai:gpt-6-sol', 0.20],
            'gpt-6.1-sol' => ['openai:gpt-6.1-sol', 0.10],
            'gpt-6.1-terra' => ['openai:gpt-6.1-terra', 0.05],
            'gpt-6.3-astra' => ['openai:gpt-6.3-astra', 0.40],
            'gpt-6.2-astra' => ['openai:gpt-6.2-astra', 0.40],
            'gpt-6.2-sol' => ['openai:gpt-6.2-sol', 0.10],
            'gpt-6-luna' => ['openai:gpt-6-luna', 0.01],
            'gemini-2.5-pro' => ['google:gemini-2.5-pro', 0.125],
            'gemini-3.1-pro' => ['google:gemini-3.1-pro-preview', 0.20],
            'gemini-2.5-flash' => ['google:gemini-2.5-flash', 0.03],
            'gemini-2.5-flash-lite' => ['google:gemini-2.5-flash-lite', 0.01],
            'gemini-3.1-flash-lite' => ['google:gemini-3.1-flash-lite', 0.025],
            'gemini-3.5-flash' => ['google:gemini-3.5-flash', 0.15],
            'gemini-3-flash-preview' => ['google:gemini-3-flash-preview', 0.05],
            'mistral-medium-3.5' => ['mistral:mistral-medium-latest', 0.15],
            'mistral-large-3' => ['mistral:mistral-large-2512', 0.05],
            'mistral-large-4' => ['mistral:mistral-large-4', 0.07],
            'mistral-5-flash' => ['mistral:mistral-5-flash', 0.025],
            'mistral-5-nano' => ['mistral:mistral-5-nano', 0.0125],
            'gemini-3.8-flash' => ['google:gemini-3.8-flash', 0.075],
            'gemini-4-argon' => ['google:gemini-4-argon', 0.20],
            'gemini-4-carbon' => ['google:gemini-4-carbon', 0.20],
            'gemini-4-hydrogen' => ['google:gemini-4-hydrogen', 0.075],
            'gemini-4-neon' => ['google:gemini-4-neon', 0.15],
            'gemini-3.7-flash' => ['google:gemini-3.7-flash', 0.075],
            'gemini-3.6-flash' => ['google:gemini-3.6-flash', 0.075],
            'gemini-3.5-flash-lite' => ['google:gemini-3.5-flash-lite', 0.03],
        ];
    }

    #[DataProvider('cachedInputRateProvider')]
    public function testCachedInputRateIsAuthoredOnEveryVariant(string $key, float $expected): void
    {
        $variants = ModelCatalog::find($key);
        $this->assertNotEmpty($variants, "No catalog rows for {$key}");

        foreach ($variants as $variant) {
            $authored = $variant['json']['cache_read_price_per_1M'] ?? null;
            $this->assertNotNull(
                $authored,
                sprintf('%s (%s) authors no cache_read_price_per_1M and would fall back to 50%%', $key, $variant['tag']),
            );
            $this->assertEqualsWithDelta($expected, (float) $authored, 1e-9);
        }
    }

    /**
     * Every provider that raises input and output above a context threshold
     * raises the cached-input rate with it, by the same factor as the input rate
     * (2x on most tiers, 5x on Claude Haiku 5.5).
     *
     * Both halves are required. A tiered row that authors no base cache rate
     * silently falls back to the 50% default discount, and a tier that omits
     * `cache_price_in_above` keeps charging the short-context cache rate on a
     * long-context request. A model without a cached-input discount satisfies
     * this by stating its plain input rate on both sides.
     */
    public function testLongContextTiersDoubleTheCachedInputRate(): void
    {
        $providerIds = array_unique(array_column(ModelCatalog::all(), 'providerId'));

        $checked = 0;
        foreach ($providerIds as $providerId) {
            $tier = ModelCatalog::contextPricing($providerId);
            if (null === $tier) {
                continue;
            }

            $rows = array_values(array_filter(
                ModelCatalog::all(),
                static fn (array $row): bool => $row['providerId'] === $providerId,
            ));
            $baseCache = $rows[0]['json']['cache_read_price_per_1M'] ?? null;

            $this->assertNotNull(
                $baseCache,
                sprintf('%s has a long-context tier but authors no cache-read rate', $providerId),
            );
            $this->assertArrayHasKey(
                'cache_price_in_above',
                $tier,
                sprintf('%s caches reads but its long-context tier does not raise the cache rate', $providerId),
            );
            $factor = $tier['price_in_above'] / (float) $rows[0]['priceIn'];
            $this->assertEqualsWithDelta(
                $factor * (float) $baseCache,
                $tier['cache_price_in_above'],
                1e-9,
                sprintf('%s long-context cache rate should rise by the input factor (%sx)', $providerId, $factor),
            );
            ++$checked;
        }

        $this->assertGreaterThan(0, $checked, 'Expected at least one tiered model with a cache rate');
    }

    /**
     * The 1.25x cache-write charge starts with GPT-5.6; GPT-5.5 and earlier incur
     * "no additional cache-write charge". Authoring the multiplier on the wrong
     * row silently over-bills, so pin which rows carry it.
     */
    public function testCacheWriteMultiplierIsAuthoredOnlyForChargingFamilies(): void
    {
        $charging = ['gpt-6-astra', 'gpt-6-sol', 'gpt-6.1-sol', 'gpt-6.1-terra', 'gpt-6.3-astra', 'gpt-6.2-astra', 'gpt-6.2-sol', 'gpt-6-luna'];

        foreach (ModelCatalog::all() as $row) {
            $authored = $row['json']['cache_write_multiplier'] ?? null;

            if (in_array($row['providerId'], $charging, true)) {
                $this->assertEqualsWithDelta(1.25, (float) $authored, 1e-9, sprintf(
                    '%s (%s) must bill cache writes at 1.25x',
                    $row['providerId'],
                    $row['tag'],
                ));
                continue;
            }

            $this->assertNull($authored, sprintf(
                '%s (%s) authors a cache-write multiplier but is not billed for cache writes',
                $row['providerId'],
                $row['tag'],
            ));
        }
    }

    public function testClaudeFable5ModelsAreAvailableWithExpectedApiIds(): void
    {
        $fable5 = ModelCatalog::find('anthropic:claude-fable-5');

        $this->assertCount(2, $fable5, 'Expected claude-fable-5 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($fable5, 'tag'));

        foreach ($fable5 as $variant) {
            $this->assertSame('Anthropic', $variant['service']);
            $this->assertSame('claude-fable-5', $variant['providerId']);
            $this->assertSame('claude-fable-5', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(10.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(50.0, (float) $variant['priceOut'], 1e-9);
        }
    }

    /**
     * Claude Fable 5.1 — successor to Fable 5 at the same input/output price.
     * Cache reads are priced at a quarter of Fable 5's implicit rate
     * (0.25 vs the 1.0 = 10 * 0.1 the Anthropic-wide discount would otherwise
     * apply), so the catalog carries an explicit `cache_read_price_per_1M`
     * override that CostCalculationService::getPriceSnapshot() picks up
     * ahead of the per-provider discount.
     */
    public function testClaudeFable51ModelsAreAvailableWithExpectedApiIds(): void
    {
        $fable51 = ModelCatalog::find('anthropic:claude-fable-5-1');

        $this->assertCount(2, $fable51, 'Expected claude-fable-5-1 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($fable51, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('anthropic:claude-fable-5-1:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('anthropic:claude-fable-5-1:pic2text'));

        foreach ($fable51 as $variant) {
            $this->assertSame('Anthropic', $variant['service']);
            $this->assertSame('claude-fable-5-1', $variant['providerId']);
            $this->assertSame('claude-fable-5-1', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(10.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(50.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.25, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertStringContainsString('keeps prompts for 30 days', (string) ($variant['json']['description'] ?? ''));
        }
    }

    /**
     * Claude Fable 5.2 — released 2026-11-09. Input/output are $8/$40 per 1M,
     * down from Fable 5.1's $10/$50. Cache reads are 0.025x base input
     * ($0.20), not the Anthropic-wide 0.1x ($0.80). 5-minute cache writes
     * stay on the provider default of 1.25x ($10) and 1-hour writes on 2x
     * ($16), so the row authors no write multiplier. Default effort is high.
     */
    public function testClaudeFable52ModelsAreAvailableWithExpectedApiIds(): void
    {
        $fable52 = ModelCatalog::find('anthropic:claude-fable-5-2');

        $this->assertCount(2, $fable52, 'Expected claude-fable-5-2 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($fable52, 'tag'));
        $this->assertSame(431, ModelCatalog::findBidByKey('anthropic:claude-fable-5-2:chat'));
        $this->assertSame(432, ModelCatalog::findBidByKey('anthropic:claude-fable-5-2:pic2text'));

        foreach ($fable52 as $variant) {
            $this->assertSame('Anthropic', $variant['service']);
            $this->assertSame('claude-fable-5-2', $variant['providerId']);
            $this->assertSame('claude-fable-5-2', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(8.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(40.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.20, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertArrayNotHasKey('cache_write_multiplier', $variant['json']);
            $this->assertStringContainsString('keeps prompts for 30 days', (string) ($variant['json']['description'] ?? ''));
            $this->assertStringNotContainsString('zero-retention', (string) ($variant['json']['description'] ?? ''));
        }

        $chat = ModelCatalog::find('anthropic:claude-fable-5-2:chat')[0];
        $this->assertSame('high', $chat['json']['meta']['reasoning_effort_default'] ?? null);
        $this->assertSame(128000, $chat['json']['max_tokens'] ?? null);
        $this->assertStringContainsString('stores nothing', (string) ($chat['json']['description'] ?? ''));
    }

    /**
     * Claude Opus 5.5 — released 2026-09-22. Cache reads are 0.05x base input
     * ($0.20/1M), not the Anthropic-wide 0.1x, so the catalog carries an
     * explicit `cache_read_price_per_1M` override.
     */
    public function testClaudeOpus55ModelsAreAvailableWithExpectedApiIds(): void
    {
        $opus55 = ModelCatalog::find('anthropic:claude-opus-5-5');

        $this->assertCount(2, $opus55, 'Expected claude-opus-5-5 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($opus55, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('anthropic:claude-opus-5-5:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('anthropic:claude-opus-5-5:pic2text'));

        foreach ($opus55 as $variant) {
            $this->assertSame('Anthropic', $variant['service']);
            $this->assertSame('claude-opus-5-5', $variant['providerId']);
            $this->assertSame('claude-opus-5-5', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(4.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(20.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.20, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
        }
    }

    /**
     * Claude Sonnet 5.5 — released 2026-09-28. Same $2/$10 rate as Sonnet 5.
     * Cache reads are 0.05x base input ($0.10/1M), not the Anthropic-wide
     * 0.1x, so the rows carry an explicit `cache_read_price_per_1M` override
     * (#2392). The chat row's default effort is high.
     */
    public function testClaudeSonnet55ModelsAreAvailableWithExpectedApiIds(): void
    {
        $sonnet55 = ModelCatalog::find('anthropic:claude-sonnet-5-5');

        $this->assertCount(2, $sonnet55, 'Expected claude-sonnet-5-5 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($sonnet55, 'tag'));
        $this->assertSame(379, ModelCatalog::findBidByKey('anthropic:claude-sonnet-5-5:chat'));
        $this->assertSame(380, ModelCatalog::findBidByKey('anthropic:claude-sonnet-5-5:pic2text'));

        foreach ($sonnet55 as $variant) {
            $this->assertSame('Anthropic', $variant['service']);
            $this->assertSame('claude-sonnet-5-5', $variant['providerId']);
            $this->assertSame('claude-sonnet-5-5', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(2.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(10.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.10, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
        }

        $chat = ModelCatalog::find('anthropic:claude-sonnet-5-5:chat')[0];
        $this->assertSame('high', $chat['json']['meta']['reasoning_effort_default'] ?? null);
        $this->assertSame(128000, $chat['json']['max_tokens'] ?? null);
    }

    /**
     * Claude Opus 5.6 and Sonnet 5.6 — released 2026-12-21 at the 5.5 prices.
     * Cache reads are 0.05x base input, not the Anthropic-wide 0.1x, so every
     * row carries the override. The API default effort is medium on both.
     */
    #[DataProvider('claude56Rows')]
    public function testClaude56ModelsAreAvailableWithExpectedApiIds(string $providerId, int $chatBid, int $visionBid, float $priceIn, float $priceOut, float $cacheRead, bool $keepsPrompts): void
    {
        $rows = ModelCatalog::find('anthropic:'.$providerId);

        $this->assertSame(['chat', 'pic2text'], array_column($rows, 'tag'));
        $this->assertSame($chatBid, ModelCatalog::findBidByKey('anthropic:'.$providerId.':chat'));
        $this->assertSame($visionBid, ModelCatalog::findBidByKey('anthropic:'.$providerId.':pic2text'));

        foreach ($rows as $row) {
            $this->assertSame('Anthropic', $row['service']);
            $this->assertSame($providerId, $row['json']['params']['model'] ?? null);
            $this->assertSame(1, $row['selectable']);
            $this->assertSame(1, $row['active']);
            $this->assertEqualsWithDelta($priceIn, (float) $row['priceIn'], 1e-9);
            $this->assertEqualsWithDelta($priceOut, (float) $row['priceOut'], 1e-9);
            $this->assertSame(['per1M', 'per1M'], [$row['inUnit'], $row['outUnit']]);
            $this->assertEqualsWithDelta($cacheRead, (float) ($row['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertArrayNotHasKey('cache_write_multiplier', $row['json']);
            $this->assertSame($keepsPrompts, str_contains((string) $row['json']['description'], 'keeps prompts for 30 days'));
        }

        $this->assertSame('medium', $rows[0]['json']['meta']['reasoning_effort_default'] ?? null);
        $this->assertSame('1000000', $rows[0]['json']['meta']['context_window'] ?? null);
        $this->assertSame(128000, $rows[0]['json']['max_tokens'] ?? null);
        $this->assertNull(ModelCatalog::contextPricing($providerId));
    }

    /**
     * @return iterable<string, array{string, int, int, float, float, float, bool}>
     */
    public static function claude56Rows(): iterable
    {
        yield 'opus 5.6' => ['claude-opus-5-6', 479, 480, 4.0, 20.0, 0.20, true];
        yield 'sonnet 5.6' => ['claude-sonnet-5-6', 481, 482, 2.0, 10.0, 0.10, false];
    }

    /**
     * Sonnet 5 also backs the MEM-tagged memory-extraction row (BID 222), so the
     * bare `service:providerId` key resolves to three variants — capability
     * bindings must therefore always use the tag-qualified key.
     */
    public function testClaudeSonnet5ModelsAreAvailableWithExpectedApiIds(): void
    {
        $sonnet5 = ModelCatalog::find('anthropic:claude-sonnet-5');
        $tags = array_column($sonnet5, 'tag');
        sort($tags);

        $this->assertCount(3, $sonnet5, 'Expected claude-sonnet-5 chat + vision + memory-extraction variants');
        $this->assertSame(['chat', 'mem', 'pic2text'], $tags);
        $this->assertNotNull(ModelCatalog::findBidByKey('anthropic:claude-sonnet-5:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('anthropic:claude-sonnet-5:pic2text'));

        foreach ($sonnet5 as $variant) {
            $this->assertSame('Anthropic', $variant['service']);
            $this->assertSame('claude-sonnet-5', $variant['providerId']);
            $this->assertSame('claude-sonnet-5', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(2.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(10.0, (float) $variant['priceOut'], 1e-9);
        }
    }

    /**
     * TrustedTokens (TNG, Germany) — chat + vision rows from
     * https://trustedtokens.eu/api/public/models (read 2026-12-09; BIDs
     * 335–337 retired; BID 309 (GLM-5.2) retired 2026-11-26; BIDs 310 and
     * 311 (Qwen3.6 35B) retired 2026-12-28).
     * Provider ids keep the upstream org/name form. TrustedTokens publishes
     * EUR per 1M; the live rows hold USD per 1M at 1 EUR = 1.1165 USD. The
     * retired rows keep the figures they were last sold at. The context
     * windows are `providers[].max_total_tokens` of the same JSON (read
     * 2026-12-10).
     */
    public function testTrustedTokensModelsAreAvailableWithExpectedApiIds(): void
    {
        $glm = ModelCatalog::find('trustedtokens:zai-org/glm-5.2:chat');
        $glm53 = ModelCatalog::find('trustedtokens:zai-org/glm-5.3:chat');
        $glm53Flash = ModelCatalog::find('trustedtokens:zai-org/glm-5.3-flash:chat');
        $glm53FlashVision = ModelCatalog::find('trustedtokens:zai-org/glm-5.3-flash:pic2text');
        $chimera = ModelCatalog::find('trustedtokens:tngtech/deepseek-tng-r1t2-chimera:chat');
        $v4Flash = ModelCatalog::find('trustedtokens:deepseek-ai/deepseek-v4-flash:chat');
        $v4Flash0731 = ModelCatalog::find('trustedtokens:deepseek-ai/deepseek-v4-flash-0731:chat');
        $v4Pro = ModelCatalog::find('trustedtokens:deepseek-ai/deepseek-v4-pro-0813:chat');
        $qwenChat = ModelCatalog::find('trustedtokens:qwen/qwen3.6-35b-a3b-fp8:chat');
        $qwenVision = ModelCatalog::find('trustedtokens:qwen/qwen3.6-35b-a3b-fp8:pic2text');
        $gptOss = ModelCatalog::find('trustedtokens:openai/gpt-oss-120b:chat');

        $this->assertCount(1, $glm);
        $this->assertCount(1, $glm53);
        $this->assertCount(1, $glm53Flash);
        $this->assertCount(1, $glm53FlashVision);
        $this->assertCount(1, $chimera);
        $this->assertCount(1, $v4Flash);
        $this->assertCount(1, $v4Flash0731);
        $this->assertCount(1, $v4Pro);
        $this->assertCount(1, $qwenChat);
        $this->assertCount(1, $qwenVision);
        $this->assertCount(1, $gptOss);

        $this->assertSame(331, $glm53[0]['id']);
        $this->assertSame('zai-org/GLM-5.2', $glm[0]['providerId']);
        $this->assertSame(309, $glm[0]['id']);
        $this->assertSame(0, $glm[0]['active']);
        $this->assertSame(0, $glm[0]['selectable']);
        $this->assertTrue(ModelCatalog::isRetired(309));
        $this->assertSame(331, ModelCatalog::successorBid(309));
        $this->assertSame('zai-org/GLM-5.3', $glm53[0]['providerId']);
        $this->assertSame('zai-org/GLM-5.3-Flash', $glm53Flash[0]['providerId']);
        $this->assertSame('zai-org/GLM-5.3-Flash', $glm53FlashVision[0]['providerId']);
        $this->assertSame('tngtech/DeepSeek-TNG-R1T2-Chimera', $chimera[0]['providerId']);
        $this->assertSame('deepseek-ai/DeepSeek-V4-Flash', $v4Flash[0]['providerId']);
        $this->assertSame(335, $v4Flash[0]['id']);
        $this->assertSame(0, $v4Flash[0]['active']);
        $this->assertSame(0, $v4Flash[0]['selectable']);
        $this->assertTrue(ModelCatalog::isRetired(335));
        $this->assertSame(332, ModelCatalog::successorBid(335));
        $this->assertSame('deepseek-ai/DeepSeek-V4-Flash-0731', $v4Flash0731[0]['providerId']);
        $this->assertSame(336, $v4Flash0731[0]['id']);
        $this->assertSame(0, $v4Flash0731[0]['active']);
        $this->assertSame(0, $v4Flash0731[0]['selectable']);
        $this->assertTrue(ModelCatalog::isRetired(336));
        $this->assertSame(332, ModelCatalog::successorBid(336));
        $this->assertSame('deepseek-ai/DeepSeek-V4-Pro-0813', $v4Pro[0]['providerId']);
        $this->assertSame(337, $v4Pro[0]['id']);
        $this->assertSame(0, $v4Pro[0]['active']);
        $this->assertSame(0, $v4Pro[0]['selectable']);
        $this->assertTrue(ModelCatalog::isRetired(337));
        $this->assertSame(331, ModelCatalog::successorBid(337));
        $this->assertSame('Qwen/Qwen3.6-35B-A3B-FP8', $qwenChat[0]['providerId']);
        $this->assertSame(310, $qwenChat[0]['id']);
        $this->assertSame(0, $qwenChat[0]['active']);
        $this->assertSame(0, $qwenChat[0]['selectable']);
        $this->assertTrue(ModelCatalog::isRetired(310));
        $this->assertSame(332, ModelCatalog::successorBid(310));
        $this->assertSame('Qwen/Qwen3.6-35B-A3B-FP8', $qwenVision[0]['providerId']);
        $this->assertSame(311, $qwenVision[0]['id']);
        $this->assertSame(0, $qwenVision[0]['active']);
        $this->assertSame(0, $qwenVision[0]['selectable']);
        $this->assertTrue(ModelCatalog::isRetired(311));
        $this->assertSame(333, ModelCatalog::successorBid(311));
        $this->assertSame('openai/gpt-oss-120b', $gptOss[0]['providerId']);

        $this->assertEqualsWithDelta(1.50, (float) $glm[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(4.50, (float) $glm[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(1.6748, (float) $glm53[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(5.0243, (float) $glm53[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.3350, (float) $glm53Flash[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.6699, (float) $glm53Flash[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.3350, (float) $glm53FlashVision[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.6699, (float) $glm53FlashVision[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(1.1165, (float) $chimera[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(3.3495, (float) $chimera[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.15, (float) $v4Flash[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.30, (float) $v4Flash[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.15, (float) $v4Flash0731[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.30, (float) $v4Flash0731[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(2.25, (float) $v4Pro[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(6.75, (float) $v4Pro[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.2791, (float) $qwenChat[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(1.6748, (float) $qwenChat[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.2791, (float) $qwenVision[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(1.6748, (float) $qwenVision[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.1675, (float) $gptOss[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.6699, (float) $gptOss[0]['priceOut'], 1e-9);

        // Cache-read pricing for EVERY row — a drift in any of them would
        // silently mischarge cached tokens.
        $this->assertEqualsWithDelta(0.3350, (float) ($glm53[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.0670, (float) ($glm53Flash[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.0670, (float) ($glm53FlashVision[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.2233, (float) ($chimera[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.0558, (float) ($qwenChat[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.0558, (float) ($qwenVision[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.0558, (float) ($gptOss[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.03, (float) ($v4Flash[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.03, (float) ($v4Flash0731[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        $this->assertEqualsWithDelta(0.45, (float) ($v4Pro[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);

        // The window sizes how much attachment text goes out and when a chat
        // run folds its transcript. A value above the provider's lets a
        // request grow past what the provider accepts.
        $this->assertSame('230000', $glm53[0]['json']['meta']['context_window'] ?? null);
        $this->assertSame('1048576', $glm53Flash[0]['json']['meta']['context_window'] ?? null);
        $this->assertSame('65536', $chimera[0]['json']['meta']['context_window'] ?? null);
        $this->assertSame('262144', $qwenChat[0]['json']['meta']['context_window'] ?? null);
        $this->assertSame('131072', $gptOss[0]['json']['meta']['context_window'] ?? null);

        $rows = [
            $glm[0], $glm53[0], $glm53Flash[0], $glm53FlashVision[0],
            $chimera[0], $v4Flash[0], $v4Flash0731[0], $v4Pro[0],
            $qwenChat[0], $qwenVision[0], $gptOss[0],
        ];
        foreach ($rows as $row) {
            $this->assertSame('TrustedTokens', $row['service']);
            $this->assertSame('DE', $row['json']['meta']['jurisdiction'] ?? null);
        }
    }

    /**
     * A2Agent — Chinese frontier models via the a2agent.me gateway (BIDs 361–366).
     * Model ids are case-sensitive; MiniMax is the mixed-case exception
     * (`MiniMax-M3`). Prices are the USD/1M public group rates of the
     * 2026-12-24 snapshot: the figure the page prints as "what your key
     * pays", not the vendor's own price it strikes through (#4078).
     * Jurisdiction is CN.
     */
    public function testA2AgentModelsAreAvailableWithExpectedApiIds(): void
    {
        $qwenMax = ModelCatalog::find('a2agent:qwen3.8-max:chat');
        $v4Pro = ModelCatalog::find('a2agent:deepseek-v4-pro:chat');
        $v4Flash = ModelCatalog::find('a2agent:deepseek-v4-flash:chat');
        $minimax = ModelCatalog::find('a2agent:minimax-m3:chat'); // catalog id is MiniMax-M3; lookup is case-insensitive
        $qwenFlash = ModelCatalog::find('a2agent:qwen3.8-flash:chat');
        $qwenVision = ModelCatalog::find('a2agent:qwen3.8-flash:pic2text');

        $this->assertCount(1, $qwenMax);
        $this->assertCount(1, $v4Pro);
        $this->assertCount(1, $v4Flash);
        $this->assertCount(1, $minimax);
        $this->assertCount(1, $qwenFlash);
        $this->assertCount(1, $qwenVision);

        $this->assertSame(361, $qwenMax[0]['id']);
        $this->assertSame(362, $v4Pro[0]['id']);
        $this->assertSame(363, $v4Flash[0]['id']);
        $this->assertSame(364, $minimax[0]['id']);
        $this->assertSame(365, $qwenFlash[0]['id']);
        $this->assertSame(366, $qwenVision[0]['id']);

        $this->assertSame('qwen3.8-max', $qwenMax[0]['providerId']);
        $this->assertSame('deepseek-v4-pro', $v4Pro[0]['providerId']);
        $this->assertSame('deepseek-v4-flash', $v4Flash[0]['providerId']);
        $this->assertSame('MiniMax-M3', $minimax[0]['providerId']);
        $this->assertSame('qwen3.8-flash', $qwenFlash[0]['providerId']);
        $this->assertSame('qwen3.8-flash', $qwenVision[0]['providerId']);

        $this->assertEqualsWithDelta(1.80, (float) $qwenMax[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(5.40, (float) $qwenMax[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.261, (float) $v4Pro[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.522, (float) $v4Pro[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.07, (float) $v4Flash[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.14, (float) $v4Flash[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.15, (float) $minimax[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.60, (float) $minimax[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.135, (float) $qwenFlash[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.423, (float) $qwenFlash[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.135, (float) $qwenVision[0]['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.423, (float) $qwenVision[0]['priceOut'], 1e-9);

        $rows = [$qwenMax[0], $v4Pro[0], $v4Flash[0], $minimax[0], $qwenFlash[0], $qwenVision[0]];
        foreach ($rows as $row) {
            $this->assertSame('A2Agent', $row['service']);
            $this->assertSame('CN', $row['json']['meta']['jurisdiction'] ?? null);
            $this->assertSame('a2agent.me', $row['json']['meta']['host'] ?? null);
        }
    }

    public function testClaudeOpus5ModelsAreAvailableWithExpectedApiIds(): void
    {
        $opus5 = ModelCatalog::find('anthropic:claude-opus-5');

        $this->assertCount(2, $opus5, 'Expected claude-opus-5 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($opus5, 'tag'));

        foreach ($opus5 as $variant) {
            $this->assertSame('Anthropic', $variant['service']);
            $this->assertSame('claude-opus-5', $variant['providerId']);
            $this->assertSame('claude-opus-5', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(5.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(25.0, (float) $variant['priceOut'], 1e-9);
        }
    }

    /**
     * xAI Grok 4.6 — flagship chat + vision rows added 2026-08-20. Both talk to
     * the same upstream model id, carry the official $2/$6 per-1M pricing with a
     * $0.50/1M cache-read rate, and share the >200k long-context 2x tier via
     * CONTEXT_PRICING (keyed by providerId, so one entry covers both rows).
     */
    public function testGrok46ModelsAreAvailableWithExpectedApiIds(): void
    {
        $grok46 = ModelCatalog::find('xai:grok-4.6');

        $this->assertCount(2, $grok46, 'Expected grok-4.6 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($grok46, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('xai:grok-4.6:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('xai:grok-4.6:pic2text'));

        foreach ($grok46 as $variant) {
            $this->assertSame('xAI', $variant['service']);
            $this->assertSame('grok-4.6', $variant['providerId']);
            $this->assertSame('grok-4.6', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(2.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(6.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.50, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
        }

        $tier = ModelCatalog::contextPricing('grok-4.6');
        $this->assertNotNull($tier);
        $this->assertSame(200000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(4.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(12.0, $tier['price_out_above'], 1e-9);
    }

    /**
     * xAI Grok 4.7 — chat + vision added 2026-09-23. Same $2/$6 headline as
     * 4.6, with a $0.50/1M cache-read rate and the >200k long-context 2x tier
     * (verified against https://docs.x.ai/docs/models on 2026-09-24). Reasoning
     * depth is configurable (default high).
     */
    public function testGrok47ModelsAreAvailableWithExpectedApiIds(): void
    {
        $grok47 = ModelCatalog::find('xai:grok-4.7');

        $this->assertCount(2, $grok47, 'Expected grok-4.7 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($grok47, 'tag'));
        $this->assertSame(367, ModelCatalog::findBidByKey('xai:grok-4.7:chat'));
        $this->assertSame(368, ModelCatalog::findBidByKey('xai:grok-4.7:pic2text'));

        foreach ($grok47 as $variant) {
            $this->assertSame('xAI', $variant['service']);
            $this->assertSame('grok-4.7', $variant['providerId']);
            $this->assertSame('grok-4.7', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(2.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(6.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.50, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
        }

        $chat = ModelCatalog::find('xai:grok-4.7:chat')[0];
        $this->assertSame('high', $chat['json']['reasoning_effort_default'] ?? null);
        $this->assertContains('tool_use', $chat['json']['features'] ?? []);

        $tier = ModelCatalog::contextPricing('grok-4.7');
        $this->assertNotNull($tier);
        $this->assertSame(200000, $tier['threshold_tokens']);
        $this->assertEqualsWithDelta(4.0, $tier['price_in_above'], 1e-9);
        $this->assertEqualsWithDelta(12.0, $tier['price_out_above'], 1e-9);
        $this->assertEqualsWithDelta(1.0, $tier['cache_price_in_above'], 1e-9);
    }

    /**
     * xAI Grok Voice 3.0 — speech-to-speech, same BID as the previous pin.
     * Price verified 2026-10-15: $0.08/min plus $0.004 per text item, identical
     * to Grok Voice 2.0. The versioned id is pinned; grok-voice-latest moves.
     */
    public function testGrokVoice3KeepsThePublishedPerMinutePrice(): void
    {
        $model = ModelCatalog::find('xai:grok-voice-3.0:voice2voice')[0] ?? null;

        $this->assertNotNull($model);
        $this->assertSame(394, $model['id']);
        $this->assertSame('Grok Voice 3', $model['name']);
        $this->assertSame('grok-voice-3.0', $model['providerId']);
        $this->assertSame('grok-voice-3.0', $model['json']['params']['model'] ?? null);
        $this->assertSame('per_second', $model['json']['pricing_mode'] ?? null);
        $this->assertEqualsWithDelta(0.08, (float) $model['priceIn'], 1e-9);
        $this->assertSame('permin', $model['inUnit']);
        $this->assertEqualsWithDelta(0.0, (float) $model['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.004, (float) ($model['json']['text_item_price'] ?? 0.0), 1e-9);
        $this->assertSame('eve', $model['json']['voices'][0] ?? null);
        $this->assertNull(ModelCatalog::findBidByKey('xai:grok-voice-think-fast-2.0:voice2voice'));
    }

    /**
     * Meta Muse Spark 1.3 — standard tier only (BIDs 369–370). The contributor
     * id is cheaper and is used to improve Meta's products, so it stays out.
     */
    public function testMuseSparkModelsAreAvailableWithExpectedApiIds(): void
    {
        $spark = ModelCatalog::find('meta:muse-spark-1.3');

        $this->assertCount(2, $spark, 'Expected muse-spark-1.3 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($spark, 'tag'));
        $this->assertSame(369, ModelCatalog::findBidByKey('meta:muse-spark-1.3:chat'));
        $this->assertSame(370, ModelCatalog::findBidByKey('meta:muse-spark-1.3:pic2text'));

        foreach ($spark as $variant) {
            $this->assertSame('Meta', $variant['service']);
            $this->assertSame('muse-spark-1.3', $variant['providerId']);
            $this->assertSame('muse-spark-1.3', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(1.25, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(4.25, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.15, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('US', $variant['json']['meta']['jurisdiction'] ?? null);
            $this->assertSame('api.meta.ai', $variant['json']['meta']['host'] ?? null);
        }

        $providerIds = array_column(ModelCatalog::all(), 'providerId');
        $this->assertNotContains('muse-spark-1.3-contributor', $providerIds);
    }

    /**
     * Meta Muse Wonder — standard pay-as-you-go id only (BIDs 396–397).
     * Contributor mode is not sold on Model API, and Muse Wonder Full is
     * Muse Code only.
     */
    public function testMuseWonderModelsAreAvailableWithExpectedApiIds(): void
    {
        $wonder = ModelCatalog::find('meta:muse-wonder-1.0');

        $this->assertCount(2, $wonder, 'Expected muse-wonder-1.0 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($wonder, 'tag'));
        $this->assertSame(396, ModelCatalog::findBidByKey('meta:muse-wonder-1.0:chat'));
        $this->assertSame(397, ModelCatalog::findBidByKey('meta:muse-wonder-1.0:pic2text'));

        foreach ($wonder as $variant) {
            $this->assertSame('Meta', $variant['service']);
            $this->assertSame('muse-wonder-1.0', $variant['providerId']);
            $this->assertSame('muse-wonder-1.0', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(4.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(20.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.20, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('US', $variant['json']['meta']['jurisdiction'] ?? null);
            $this->assertSame('api.meta.ai', $variant['json']['meta']['host'] ?? null);
        }

        $chat = ModelCatalog::find('meta:muse-wonder-1.0:chat')[0];
        $this->assertSame('high', $chat['json']['reasoning_effort_default'] ?? null);
        $this->assertSame('1048576', $chat['json']['meta']['context_window'] ?? null);
        $this->assertContains('tool_use', $chat['json']['features'] ?? []);
        $this->assertContains('reasoning', $chat['json']['features'] ?? []);

        $providerIds = array_column(ModelCatalog::all(), 'providerId');
        $this->assertNotContains('muse-wonder-1.0-contributor', $providerIds);
    }

    /**
     * Muse Image is one text-to-image row that also edits (BIDs 398).
     * Muse Voice Transcribe is the file speech-to-text row (BID 399).
     */
    public function testMuseImageAndTranscribeAreAvailableWithExpectedPrices(): void
    {
        $image = ModelCatalog::find('meta:muse-image-1.0:text2pic')[0];
        $this->assertSame(398, $image['id']);
        $this->assertSame('text2pic', $image['tag']);
        $this->assertSame('muse-image-1.0', $image['providerId']);
        $this->assertEqualsWithDelta(0.0, (float) $image['priceIn'], 1e-9);
        $this->assertEqualsWithDelta(0.01, (float) $image['priceOut'], 1e-9);
        $this->assertSame('per_image', $image['json']['pricing_mode'] ?? null);
        $this->assertContains('pic2pic', $image['json']['features'] ?? []);

        $speech = ModelCatalog::find('meta:muse-voice-transcribe-1.0:sound2text')[0];
        $this->assertSame(399, $speech['id']);
        $this->assertSame('sound2text', $speech['tag']);
        $this->assertSame('muse-voice-transcribe-1.0', $speech['providerId']);
        $this->assertEqualsWithDelta(0.18, (float) $speech['priceIn'], 1e-9);
        $this->assertSame('perhour', $speech['inUnit']);
        $this->assertSame('per_second', $speech['json']['pricing_mode'] ?? null);
        $this->assertSame(600, $speech['json']['meta']['max_audio_seconds'] ?? null);
    }

    /**
     * Cerebras Shared Inference — Qwen 3.8 27B (chat + vision) and GPT OSS
     * 120B (text only), BIDs 383–385. Cached input is billed at the full
     * input rate, so the authored cache price must equal priceIn; without it
     * billing would fall back to the 0.5x default and under-bill cache hits.
     */
    public function testCerebrasModelsAreAvailableWithExpectedApiIds(): void
    {
        $qwen = ModelCatalog::find('cerebras:qwen-3.8-27b');

        $this->assertCount(2, $qwen, 'Expected qwen-3.8-27b chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($qwen, 'tag'));
        $this->assertSame(383, ModelCatalog::findBidByKey('cerebras:qwen-3.8-27b:chat'));
        $this->assertSame(384, ModelCatalog::findBidByKey('cerebras:qwen-3.8-27b:pic2text'));
        $this->assertSame(385, ModelCatalog::findBidByKey('cerebras:gpt-oss-120b:chat'));

        foreach ($qwen as $variant) {
            $this->assertEqualsWithDelta(0.99, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(1.49, (float) $variant['priceOut'], 1e-9);
        }

        $gptOss = ModelCatalog::find('cerebras:gpt-oss-120b');
        $this->assertSame(['chat', 'mem'], array_column($gptOss, 'tag'), 'GPT OSS 120B is text-only on Cerebras');
        $this->assertSame(386, ModelCatalog::findBidByKey('cerebras:gpt-oss-120b:mem'));
        foreach ($gptOss as $variant) {
            $this->assertEqualsWithDelta(0.35, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(0.75, (float) $variant['priceOut'], 1e-9);
            $this->assertNotContains('vision', $variant['json']['features'] ?? []);
        }

        $mem = ModelCatalog::find('cerebras:gpt-oss-120b:mem')[0];
        $this->assertSame(0, $mem['selectable'], 'MEM rows stay out of the chat picker');
        $this->assertTrue($mem['json']['is_system'] ?? false);

        foreach ([...$qwen, ...$gptOss] as $variant) {
            $this->assertSame('Cerebras', $variant['service']);
            $this->assertSame($variant['providerId'], $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta((float) $variant['priceIn'], (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertSame('api.cerebras.ai', $variant['json']['meta']['host'] ?? null);
            $this->assertSame('US', $variant['json']['meta']['jurisdiction'] ?? null);
        }

        foreach (['cerebras:qwen-3.8-27b:chat', 'cerebras:gpt-oss-120b:chat'] as $key) {
            $chat = ModelCatalog::find($key)[0];
            $this->assertContains('tool_use', $chat['json']['features'] ?? []);
            $this->assertContains('reasoning', $chat['json']['features'] ?? []);
            $this->assertLessThanOrEqual(32768, $chat['json']['max_tokens'] ?? 0, 'Free-trial keys cap output at 32K');
        }
    }

    /**
     * Kimi K3 via the HF router — like every Kimi row, pinned to DeepInfra
     * (`:deepinfra` suffix) so the billed price is deterministic and matches
     * the catalog rate (DeepInfra snapshot 2026-08-20). K3 outputs text only,
     * so exactly chat + pic2text variants exist — no text2pic.
     */
    public function testKimiK3ModelsAreAvailableWithExpectedApiIds(): void
    {
        $k3 = ModelCatalog::find('huggingface:moonshotai/Kimi-K3-deepinfra');

        $this->assertCount(2, $k3, 'Expected Kimi K3 chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($k3, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('huggingface:moonshotai/Kimi-K3-deepinfra:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('huggingface:moonshotai/Kimi-K3-deepinfra:pic2text'));

        foreach ($k3 as $variant) {
            $this->assertSame('HuggingFace', $variant['service']);
            $this->assertSame('moonshotai/Kimi-K3:deepinfra', $variant['providerId']);
            $this->assertSame('moonshotai/Kimi-K3:deepinfra', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(2.85, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(14.25, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.285, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertTrue($variant['json']['meta']['forced_thinking'] ?? false, 'K3 always thinks — the provider relies on this flag');
        }
    }

    /**
     * Kimi K3.1 Pro via the HF router. Unlike earlier Kimi rows, DeepInfra was
     * not on the HF inference mapping on 2026-11-05 (only Together was live),
     * so the pin is `:together`, at the $1.00/$5.00 the router charges for it
     * since 2027-01-01 (#4439).
     */
    public function testKimiK31ProModelsAreAvailableWithExpectedApiIds(): void
    {
        $rows = ModelCatalog::find('huggingface:moonshotai/Kimi-K3.1-Pro-together');

        $this->assertCount(2, $rows, 'Expected Kimi K3.1 Pro chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($rows, 'tag'));
        $this->assertSame(402, ModelCatalog::findBidByKey('huggingface:moonshotai/Kimi-K3.1-Pro-together:chat'));
        $this->assertSame(403, ModelCatalog::findBidByKey('huggingface:moonshotai/Kimi-K3.1-Pro-together:pic2text'));

        foreach ($rows as $variant) {
            $this->assertSame('HuggingFace', $variant['service']);
            $this->assertSame('moonshotai/Kimi-K3.1-Pro:together', $variant['providerId']);
            $this->assertSame('moonshotai/Kimi-K3.1-Pro:together', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(1.0, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(5.0, (float) $variant['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.10, (float) ($variant['json']['cache_read_price_per_1M'] ?? 0.0), 1e-9);
            $this->assertTrue($variant['json']['meta']['forced_thinking'] ?? false, 'K3.1 Pro always thinks — sampling is forced for the Kimi-K3 fragment');
        }

        $chat = ModelCatalog::find('huggingface:moonshotai/Kimi-K3.1-Pro-together:chat')[0];
        $this->assertContains('tool_use', $chat['json']['features'] ?? []);
        $this->assertContains('reasoning', $chat['json']['features'] ?? []);
        $this->assertSame('1048576', $chat['json']['meta']['context_window'] ?? null);
    }

    /**
     * The pre-4.8 Claude generations were retired in favour of Opus 4.8 and the
     * 5-series (deactivated in existing installs by Version20260727120000). Their
     * BIDs must never come back: BMESSAGES rows still reference them, and the
     * migration's BPROVID guards assume the upstream model ids are gone from the
     * catalog.
     */
    public function testRetiredClaudeGenerationsAreAbsentFromCatalog(): void
    {
        $providerIds = array_column(ModelCatalog::all(), 'providerId');

        $retiredProviderIds = [
            'claude-opus-4-1-20250805',
            'claude-opus-4-5',
            'claude-opus-4-6',
            'claude-opus-4-7',
            'claude-sonnet-4-5-20250929',
            'claude-sonnet-4-6',
        ];
        foreach ($retiredProviderIds as $retired) {
            $this->assertNotContains($retired, $providerIds, sprintf('%s was retired and must not be re-added.', $retired));
        }

        $ids = array_column(ModelCatalog::all(), 'id');
        foreach ([69, 93, 109, 112, 121, 160, 161, 163, 164, 165, 166] as $retiredBid) {
            $this->assertNotContains($retiredBid, $ids, sprintf('BID %d belongs to a retired model and must not be reused.', $retiredBid));
        }
    }

    /**
     * OpenAI gpt-4.1 (BID 30) and Groq llama-4-maverick (BID 49) are superseded and
     * deactivated by Version20260727180000. Re-adding either — under its old BID or
     * its upstream model id — would resurrect a model we deliberately took out of
     * the picker.
     */
    public function testSupersededOpenAiAndGroqModelsAreAbsentFromCatalog(): void
    {
        $providerIds = array_column(ModelCatalog::all(), 'providerId');
        $this->assertNotContains('gpt-4.1', $providerIds);
        $this->assertNotContains('meta-llama/llama-4-maverick-17b-128e-instruct', $providerIds);

        $ids = array_column(ModelCatalog::all(), 'id');
        $this->assertNotContains(30, $ids);
        $this->assertNotContains(49, $ids);
    }

    /**
     * Groq shut down llama-3.3-70b-versatile, llama-3.1-8b-instant (08/16/26),
     * llama-4-scout and qwen3-32b (07/17/26); Version20260819080000 deactivates
     * them in existing installs. Re-adding one — under its old BID or its
     * upstream model id — would resurrect a model whose API requests now fail.
     */
    public function testShutDownGroqModelsAreAbsentFromCatalog(): void
    {
        $providerIds = array_column(ModelCatalog::all(), 'providerId');
        $ids = array_column(ModelCatalog::all(), 'id');

        $retired = [
            9 => 'llama-3.3-70b-versatile',
            17 => 'meta-llama/llama-4-scout-17b-16e-instruct',
            53 => 'qwen/qwen3-32b',
            236 => 'llama-3.1-8b-instant',
        ];
        foreach ($retired as $retiredBid => $retiredProviderId) {
            $this->assertNotContains($retiredProviderId, $providerIds, sprintf('%s was shut down by Groq and must not be re-added.', $retiredProviderId));
            $this->assertNotContains($retiredBid, $ids, sprintf('BID %d belongs to a retired model and must not be reused.', $retiredBid));
        }
    }

    /**
     * Groq Qwen 3.6 27B — the replacement for the retired Llama 3.3 70B /
     * Qwen3 32B (chat) and Llama 4 Scout (vision) rows. Both variants must talk
     * to the same upstream model id and carry the official Groq pricing.
     */
    public function testGroqQwen36ModelsAreAvailableWithExpectedApiIds(): void
    {
        $qwen = ModelCatalog::find('groq:qwen/qwen3.6-27b');

        $this->assertCount(2, $qwen, 'Expected Qwen 3.6 27B chat + vision variants');
        $this->assertSame(['chat', 'pic2text'], array_column($qwen, 'tag'));
        $this->assertNotNull(ModelCatalog::findBidByKey('groq:qwen/qwen3.6-27b:chat'));
        $this->assertNotNull(ModelCatalog::findBidByKey('groq:qwen/qwen3.6-27b:pic2text'));

        foreach ($qwen as $variant) {
            $this->assertSame('Groq', $variant['service']);
            $this->assertSame('qwen/qwen3.6-27b', $variant['providerId']);
            $this->assertSame('qwen/qwen3.6-27b', $variant['json']['params']['model'] ?? null);
            $this->assertEqualsWithDelta(0.60, (float) $variant['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(3.00, (float) $variant['priceOut'], 1e-9);
        }
    }

    /**
     * The remaining orphans found on the production catalog on 2026-07-28 and
     * deactivated by Version20260728120000. Same reasoning as the test above:
     * re-adding one under its old BID or upstream model id would resurrect a row
     * we deliberately took out of the picker.
     */
    public function testRetiredOpenAiAndHuggingFaceOrphansAreAbsentFromCatalog(): void
    {
        $providerIds = array_column(ModelCatalog::all(), 'providerId');
        $ids = array_column(ModelCatalog::all(), 'id');

        $retired = [
            70 => 'gpt-5',
            106 => 'gpt-5.2-2025-12-11',
            125 => 'deepseek-ai/DeepSeek-R1',
            126 => 'stabilityai/stable-diffusion-xl-base-1.0',
            128 => 'Qwen/Qwen2.5-Coder-32B-Instruct',
            129 => 'intfloat/multilingual-e5-large',
            150 => 'gpt-5-mini',
        ];
        foreach ($retired as $retiredBid => $retiredProviderId) {
            $this->assertNotContains($retiredProviderId, $providerIds, sprintf('%s was retired and must not be re-added.', $retiredProviderId));
            $this->assertNotContains($retiredBid, $ids, sprintf('BID %d belongs to a retired model and must not be reused.', $retiredBid));
        }
    }

    /**
     * A non-zero price authored under a unit that normalises to 0 is silently free:
     * `normaliseToPerUnit()` maps '-', '' and 'free' to 0.0, so the price is stored,
     * shown, and never billed. Two Ollama rows shipped exactly that combination and
     * gave away their output tokens until Version20260727190000 fixed the unit.
     *
     * Note `per_generation` and friends are fine — unknown units fall through as
     * per-1, which is what a flat per-clip fee needs.
     */
    public function testNoCatalogPriceIsAuthoredUnderAUnitThatNormalisesToZero(): void
    {
        foreach (ModelCatalog::all() as $model) {
            foreach ([['priceIn', 'inUnit'], ['priceOut', 'outUnit']] as [$priceField, $unitField]) {
                $price = (float) ($model[$priceField] ?? 0.0);
                if ($price <= 0.0) {
                    continue;
                }

                $unit = (string) ($model[$unitField] ?? '');
                $this->assertNotSame(
                    0.0,
                    CostCalculationService::normaliseToPerUnit($price, $unit),
                    sprintf(
                        'BID %s (%s) authors %s=%s under %s="%s", which normalises to 0 — the price would never be billed.',
                        (string) ($model['id'] ?? '?'),
                        (string) ($model['name'] ?? '?'),
                        $priceField,
                        (string) $price,
                        $unitField,
                        $unit,
                    ),
                );
            }
        }
    }

    public function testFingerprintIsDeterministic(): void
    {
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];

        $this->assertSame(ModelCatalog::fingerprint($model), ModelCatalog::fingerprint($model));
    }

    public function testFingerprintIgnoresOperatorOwnedFields(): void
    {
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];
        $expected = ModelCatalog::fingerprint($model);

        $toggled = array_merge($model, [
            'selectable' => 0,
            'active' => 0,
            'showWhenFree' => 1,
        ]);

        $this->assertSame($expected, ModelCatalog::fingerprint($toggled));
    }

    public function testFingerprintIgnoresEmbeddedFingerprintKey(): void
    {
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];
        $expected = ModelCatalog::fingerprint($model);

        $stamped = $model;
        $stamped['json'][ModelCatalog::FINGERPRINT_KEY] = 'previously-stored-hash';

        $this->assertSame($expected, ModelCatalog::fingerprint($stamped));
    }

    public function testFingerprintChangesWhenCatalogValueChanges(): void
    {
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];
        $original = ModelCatalog::fingerprint($model);

        $model['priceIn'] = 0.99;

        $this->assertNotSame($original, ModelCatalog::fingerprint($model));
    }

    /**
     * Regression test for issue #886a: image models that the upstream
     * provider bills as a flat per-image fee MUST set
     * `pricing_mode: per_image` so the media-cost path runs. Live prod
     * BMODELS confirms exactly one such row in the current catalog —
     * Google Imagen 4.0 (BID 115). OpenAI gpt-image-* and Google Nano
     * Banana stay on the implicit per-token default because the provider
     * bills them as tokens; TheHive entries stay on the implicit default
     * because they're routed through a flat-rate operator agreement.
     *
     * Pinning the explicit allow-list here (rather than "every text2pic")
     * stops a future contributor from blanket-flagging providers whose
     * upstream billing is actually token-based — which would re-introduce
     * the catastrophic-overbill class of bug Copilot flagged on PR #932.
     */
    public function testGptImage25RowsShareCalculatorPrices(): void
    {
        $expectedTiers = [
            'low' => ['1024x1024' => 0.00588, '1024x1536' => 0.00474, '1536x1024' => 0.00474],
            'medium' => ['1024x1024' => 0.01317, '1024x1536' => 0.01029, '1536x1024' => 0.01029],
            'high' => ['1024x1024' => 0.05268, '1024x1536' => 0.04116, '1536x1024' => 0.04116],
            'xhigh' => ['1024x1024' => 0.09366, '1024x1536' => 0.07377, '1536x1024' => 0.07377],
            'max' => ['1024x1024' => 0.21072, '1024x1536' => 0.16464, '1536x1024' => 0.16464],
        ];

        foreach (['gpt-image-2.5-flare' => 348, 'gpt-image-2.5-sunburst' => 349] as $providerId => $bid) {
            $rows = ModelCatalog::find('openai:'.$providerId.':text2pic');
            $this->assertCount(1, $rows, sprintf('Catalog must contain exactly one %s text2pic row.', $providerId));
            $this->assertSame($bid, $rows[0]['id']);
            $this->assertSame('per_image', $rows[0]['json']['pricing_mode'] ?? null);
            $this->assertSame('perImage', $rows[0]['outUnit'] ?? null);
            $this->assertEqualsWithDelta(0.01317, (float) ($rows[0]['priceOut'] ?? 0.0), 1e-9);
            $this->assertSame($expectedTiers, $rows[0]['json']['quality_prices'] ?? null);
            $this->assertContains('pic2pic', $rows[0]['json']['features'] ?? []);
        }
    }

    public function testImagenFourHasPerImagePricingMode(): void
    {
        $imagen = array_values(array_filter(
            ModelCatalog::all(),
            static fn (array $m): bool => 'imagen-4.0-generate-001' === ($m['providerId'] ?? null),
        ));

        $this->assertCount(1, $imagen, 'Catalog must contain exactly one Imagen 4.0 entry.');
        $this->assertSame('per_image', $imagen[0]['json']['pricing_mode'] ?? null);
        $this->assertSame('perImage', $imagen[0]['outUnit'] ?? null);
        $this->assertEqualsWithDelta(0.04, (float) ($imagen[0]['priceOut'] ?? 0.0), 1e-9);
    }

    /**
     * Google shut the Nano Banana preview ids down on 2026-06-25. The stable
     * ids are the ones new installs and the image default bind to.
     */
    public function testStableGoogleImageModelsAreActiveAndReplaceThePreviews(): void
    {
        $banana2 = ModelCatalog::find('google:gemini-3.1-flash-image:text2pic');
        $pro = ModelCatalog::find('google:gemini-3-pro-image:text2pic');

        $this->assertCount(1, $banana2);
        $this->assertCount(1, $pro);
        $this->assertSame(371, $banana2[0]['id']);
        $this->assertSame(372, $pro[0]['id']);
        $this->assertSame(1, $banana2[0]['active']);
        $this->assertSame(1, $banana2[0]['selectable']);
        $this->assertSame(1, $pro[0]['active']);
        $this->assertSame(1, $pro[0]['selectable']);
        $this->assertEqualsWithDelta(0.067, (float) $banana2[0]['priceOut'], 1e-9);
        $this->assertEqualsWithDelta(0.134, (float) $pro[0]['priceOut'], 1e-9);
        $this->assertSame('gemini-3.1-flash-image', $banana2[0]['json']['params']['model'] ?? null);
        $this->assertSame('gemini-3-pro-image', $pro[0]['json']['params']['model'] ?? null);

        $this->assertTrue(ModelCatalog::isRetired(190));
        $this->assertTrue(ModelCatalog::isRetired(228));
        $this->assertSame(371, ModelCatalog::successorBid(190));
        $this->assertSame(372, ModelCatalog::successorBid(228));
        $this->assertSame(371, ModelCatalog::successorBid(115));

        $preview = ModelCatalog::find('google:gemini-3.1-flash-image-preview:text2pic');
        $this->assertSame(0, $preview[0]['active']);
        $this->assertSame(0, $preview[0]['selectable']);
    }

    /**
     * OpenAI has no /v1/audio/speech model left once tts-1 and tts-1-hd shut
     * down on 2027-01-06. Both rows left the catalog; their retirements send a
     * stored binding to the shipped TEXT2SOUND default rather than to nothing.
     */
    public function testOpenAiTtsRowsAreRetiredToTheShippedTextToSpeechDefault(): void
    {
        $gemini = ModelCatalog::findBidByKey('google:gemini-3.8-flash-tts:text2sound');
        $this->assertNotNull($gemini);

        foreach ([41 => 'tts-1', 83 => 'tts-1-hd'] as $bid => $providerId) {
            $this->assertSame([], ModelCatalog::find('openai:'.$providerId), $providerId.' must have left the catalog');
            $this->assertSame($providerId, ModelCatalog::retirement($bid)['providerId'] ?? null);
            $this->assertSame($gemini, ModelCatalog::successorBid($bid));
        }
    }

    public function testFingerprintIsStableAcrossFloatRoundTrip(): void
    {
        // Doctrine DBAL hands floats back as native floats; the identity should
        // survive a string round-trip equivalent to what (float) $row['BPRICEIN']
        // produces after JSON encode/decode in the actual seed flow.
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];
        $original = ModelCatalog::fingerprint($model);

        $roundTripped = $model;
        $roundTripped['priceIn'] = (float) (string) $model['priceIn'];
        $roundTripped['priceOut'] = (float) (string) $model['priceOut'];
        $roundTripped['quality'] = (float) (string) $model['quality'];
        $roundTripped['rating'] = (float) (string) $model['rating'];

        $this->assertSame($original, ModelCatalog::fingerprint($roundTripped));
    }

    public function testUpsertEmbedsFingerprintInJsonPayload(): void
    {
        $connection = $this->createMock(Connection::class);
        $model = ModelCatalog::find('groq:qwen/qwen3.6-27b:chat')[0];
        $expectedFingerprint = ModelCatalog::fingerprint($model);

        // @phpstan-ignore-next-line
        $connection
            ->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->anything(),
                $this->callback(static function (array $params) use ($expectedFingerprint): bool {
                    $jsonPayload = end($params);
                    if (!is_string($jsonPayload)) {
                        return false;
                    }

                    $decoded = json_decode($jsonPayload, true);

                    return is_array($decoded)
                        && ($decoded[ModelCatalog::FINGERPRINT_KEY] ?? null) === $expectedFingerprint;
                }),
            );

        ModelCatalog::upsert($connection, $model);
    }

    /**
     * #1778: a per1K catalog price on the implicit per_token mode is read on
     * the token path as $price/1000 per token. Cohere's $2.00/1K searches
     * would then bill ~1000×. Any per1K/per1000 row must author pricing_mode.
     */
    public function testPer1kRowsAuthorAnExplicitPricingMode(): void
    {
        foreach (ModelCatalog::all() as $row) {
            $unit = strtolower((string) ($row['inUnit'] ?? ''));
            if (!\in_array($unit, ['per1k', 'per1000'], true)) {
                continue;
            }

            $this->assertArrayHasKey(
                'pricing_mode',
                $row['json'] ?? [],
                sprintf(
                    'BID %d (%s/%s) authors inUnit=%s and must set json.pricing_mode so it is not billed per token',
                    $row['id'] ?? 0,
                    $row['service'] ?? '',
                    $row['providerId'] ?? '',
                    $row['inUnit'] ?? '',
                ),
            );
        }

        $cohere = array_values(array_filter(
            ModelCatalog::all(),
            static fn (array $m): bool => 346 === ($m['id'] ?? null),
        ));
        $this->assertCount(1, $cohere);
        $this->assertSame('per_request', $cohere[0]['json']['pricing_mode'] ?? null);
        $this->assertSame('per1K', $cohere[0]['inUnit'] ?? null);
        $this->assertEqualsWithDelta(2.0, (float) ($cohere[0]['priceIn'] ?? 0.0), 1e-9);
    }

    /**
     * Live-probed Google lineup from 2026-09-11. Chat ids returned matching
     * modelVersion from generateContent; Omni only accepts Interactions API;
     * Transcribe and Nano Banana 2 Lite answered GET /models/{id}.
     */
    public function testGemini38FamilyOmniAndTranscribeAreCatalogued(): void
    {
        foreach (['gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.6-flash'] as $id) {
            $chat = ModelCatalog::find('google:'.$id.':chat');
            $vision = ModelCatalog::find('google:'.$id.':pic2text');
            $this->assertCount(1, $chat, $id.' chat');
            $this->assertCount(1, $vision, $id.' vision');
            $this->assertEqualsWithDelta(0.75, (float) $chat[0]['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(3.75, (float) $chat[0]['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.075, (float) ($chat[0]['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
            $this->assertContains('tool_use', $chat[0]['json']['features'] ?? []);
        }

        $lite = ModelCatalog::find('google:gemini-3.5-flash-lite:chat');
        $this->assertCount(1, $lite);
        $this->assertSame(356, $lite[0]['id']);
        $this->assertEqualsWithDelta(0.30, (float) $lite[0]['priceIn'], 1e-9);

        $bananaLite = ModelCatalog::find('google:gemini-3.1-flash-lite-image:text2pic');
        $this->assertCount(1, $bananaLite);
        $this->assertSame('per_image', $bananaLite[0]['json']['pricing_mode'] ?? null);
        $this->assertEqualsWithDelta(0.0336, (float) $bananaLite[0]['priceOut'], 1e-9);

        $omni = ModelCatalog::find('google:gemini-omni-1.2-flash:text2vid');
        $this->assertCount(1, $omni);
        $this->assertSame(359, $omni[0]['id']);
        $this->assertSame('per_second', $omni[0]['json']['pricing_mode'] ?? null);
        $this->assertEqualsWithDelta(0.07, (float) $omni[0]['priceOut'], 1e-9);
        $this->assertSame(['720p'], $omni[0]['json']['allowed_resolutions'] ?? null);

        $stt = ModelCatalog::find('google:gemini-3.5-transcribe:sound2text');
        $this->assertCount(1, $stt);
        $this->assertSame(360, $stt[0]['id']);
        $this->assertSame('per_second', $stt[0]['json']['pricing_mode'] ?? null);
        // Google bills the audio ($0.003/min) and the transcript ($0.002/min).
        // Both are billed on the audio duration, so both are per minute.
        $this->assertEqualsWithDelta(0.003, (float) $stt[0]['priceIn'], 1e-9);
        $this->assertSame('permin', $stt[0]['inUnit']);
        $this->assertEqualsWithDelta(0.002, (float) $stt[0]['priceOut'], 1e-9);
        $this->assertSame('permin', $stt[0]['outUnit']);
    }

    /**
     * Gemini 4 Argon is retired (Google routes it to Carbon from 2026-12-15).
     * Its rows stay in the catalog, switched off, at the standard price that
     * applies since 2026-12-01: $4 / $20 per 1M, cached input $0.20.
     */
    public function testGemini4ArgonIsRetiredAtTheStandardPrice(): void
    {
        $chat = ModelCatalog::find('google:gemini-4-argon:chat');
        $vision = ModelCatalog::find('google:gemini-4-argon:pic2text');
        $this->assertCount(1, $chat);
        $this->assertCount(1, $vision);
        $this->assertSame(400, $chat[0]['id']);
        $this->assertSame(401, $vision[0]['id']);
        $this->assertNull(ModelCatalog::contextPricing('gemini-4-argon'));

        foreach ([$chat[0], $vision[0]] as $row) {
            $this->assertSame('gemini-4-argon', $row['providerId']);
            $this->assertSame(0, $row['active']);
            $this->assertSame(0, $row['selectable']);
            $this->assertSame('per1M', $row['inUnit']);
            $this->assertSame('per1M', $row['outUnit']);
            $this->assertEqualsWithDelta(4.0, (float) $row['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(20.0, (float) $row['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.20, (float) ($row['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
        }
    }

    /**
     * Gemini 4 Carbon since 2026-12-01: $4 / $20 per 1M, cached input $0.20.
     * One rate for the whole 1M window. The public id is the only catalogued
     * variant.
     */
    public function testGemini4CarbonIsCataloguedAtTheStandardPrice(): void
    {
        $chat = ModelCatalog::find('google:gemini-4-carbon:chat');
        $vision = ModelCatalog::find('google:gemini-4-carbon:pic2text');
        $this->assertCount(1, $chat);
        $this->assertCount(1, $vision);
        $this->assertSame(433, $chat[0]['id']);
        $this->assertSame(434, $vision[0]['id']);
        $this->assertNull(ModelCatalog::contextPricing('gemini-4-carbon'));
        $this->assertSame([], ModelCatalog::find('google:gemini-4-carbon-cyber'));

        foreach ([$chat[0], $vision[0]] as $row) {
            $this->assertSame('gemini-4-carbon', $row['providerId']);
            $this->assertSame('per1M', $row['inUnit']);
            $this->assertSame('per1M', $row['outUnit']);
            $this->assertEqualsWithDelta(4.0, (float) $row['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(20.0, (float) $row['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.20, (float) ($row['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
            $this->assertSame(1, $row['selectable']);
            $this->assertSame(1, $row['active']);
        }

        $this->assertContains('tool_use', $chat[0]['json']['features'] ?? []);
        $this->assertNotContains('image', $chat[0]['json']['features'] ?? []);
        $this->assertSame('1048576', $chat[0]['json']['meta']['context_window'] ?? null);
        $this->assertSame('medium', $chat[0]['json']['meta']['reasoning_effort_default'] ?? null);
        $this->assertSame(65536, $chat[0]['json']['max_tokens'] ?? null);
    }

    /**
     * Gemini 4 Neon is a flat $3 / $15 per 1M for the whole 1M window on the
     * paid tier. Implicit cache hits are 95% off ($0.15). The public id is the
     * only catalogued variant, and the default thinking level is high.
     */
    public function testGemini4NeonIsCataloguedAtTheFlatPaidPrice(): void
    {
        $chat = ModelCatalog::find('google:gemini-4-neon:chat');
        $vision = ModelCatalog::find('google:gemini-4-neon:pic2text');
        $this->assertCount(1, $chat);
        $this->assertCount(1, $vision);
        $this->assertSame(446, $chat[0]['id']);
        $this->assertSame(447, $vision[0]['id']);
        $this->assertNull(ModelCatalog::contextPricing('gemini-4-neon'));
        $this->assertSame([], ModelCatalog::find('google:gemini-4-neon-preview'));

        foreach ([$chat[0], $vision[0]] as $row) {
            $this->assertSame('gemini-4-neon', $row['providerId']);
            $this->assertSame('per1M', $row['inUnit']);
            $this->assertSame('per1M', $row['outUnit']);
            $this->assertEqualsWithDelta(3.00, (float) $row['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(15.00, (float) $row['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.15, (float) ($row['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
            $this->assertStringContainsString('paid', (string) ($row['json']['description'] ?? ''));
        }

        $this->assertContains('tool_use', $chat[0]['json']['features'] ?? []);
        $this->assertContains('reasoning', $chat[0]['json']['features'] ?? []);
        $this->assertNotContains('image', $chat[0]['json']['features'] ?? []);
        $this->assertSame('1048576', $chat[0]['json']['meta']['context_window'] ?? null);
        $this->assertSame('high', $chat[0]['json']['meta']['reasoning_effort_default'] ?? null);
        $this->assertSame(65536, $chat[0]['json']['max_tokens'] ?? null);
    }

    /**
     * Gemini 4 Hydrogen is a flat $1.50 / $7.50 per 1M for the whole 1M window.
     * Implicit cache hits are 95% off ($0.075). The public id is the only
     * catalogued variant, and the default thinking level is high.
     */
    public function testGemini4HydrogenIsCataloguedAtTheFlatPrice(): void
    {
        $chat = ModelCatalog::find('google:gemini-4-hydrogen:chat');
        $vision = ModelCatalog::find('google:gemini-4-hydrogen:pic2text');
        $this->assertCount(1, $chat);
        $this->assertCount(1, $vision);
        $this->assertSame(435, $chat[0]['id']);
        $this->assertSame(436, $vision[0]['id']);
        $this->assertNull(ModelCatalog::contextPricing('gemini-4-hydrogen'));
        $this->assertSame([], ModelCatalog::find('google:gemini-4-hydrogen-cyber'));

        foreach ([$chat[0], $vision[0]] as $row) {
            $this->assertSame('gemini-4-hydrogen', $row['providerId']);
            $this->assertSame('per1M', $row['inUnit']);
            $this->assertSame('per1M', $row['outUnit']);
            $this->assertEqualsWithDelta(1.50, (float) $row['priceIn'], 1e-9);
            $this->assertEqualsWithDelta(7.50, (float) $row['priceOut'], 1e-9);
            $this->assertEqualsWithDelta(0.075, (float) ($row['json']['cache_read_price_per_1M'] ?? 0), 1e-9);
            $this->assertSame(1, $row['selectable']);
            $this->assertSame(1, $row['active']);
        }

        $this->assertContains('tool_use', $chat[0]['json']['features'] ?? []);
        $this->assertContains('reasoning', $chat[0]['json']['features'] ?? []);
        $this->assertNotContains('image', $chat[0]['json']['features'] ?? []);
        $this->assertSame('1048576', $chat[0]['json']['meta']['context_window'] ?? null);
        $this->assertSame('high', $chat[0]['json']['meta']['reasoning_effort_default'] ?? null);
        $this->assertSame(65536, $chat[0]['json']['max_tokens'] ?? null);
        $this->assertSame('US', $chat[0]['json']['meta']['jurisdiction'] ?? null);
    }
}
