<?php

declare(strict_types=1);

namespace App\Tests\Unit\Seed;

use App\Model\ModelCatalog;
use App\Seed\DefaultModelConfigSeeder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Ensures the production DEFAULTMODEL bindings resolve to real catalog entries.
 *
 * Without this guard, a typo in PROD_MODEL_DEFAULTS only surfaces at container
 * boot when DefaultModelConfigSeeder::seed() throws — well after a deploy is
 * already in flight.
 */
final class DefaultModelConfigSeederTest extends TestCase
{
    public function testEveryProdModelKeyResolvesToExactlyOneCatalogEntry(): void
    {
        $reflection = new \ReflectionClass(DefaultModelConfigSeeder::class);
        $defaults = $reflection->getReflectionConstant('PROD_MODEL_DEFAULTS');
        $this->assertNotFalse($defaults, 'PROD_MODEL_DEFAULTS constant missing');

        /** @var list<array{group: string, setting: string, modelKey: string}> $rows */
        $rows = $defaults->getValue();
        $this->assertNotEmpty($rows, 'Expected at least one PROD_MODEL_DEFAULTS row');

        foreach ($rows as $row) {
            $bid = ModelCatalog::findBidByKey($row['modelKey']);
            $this->assertNotNull(
                $bid,
                sprintf(
                    "DEFAULTMODEL.%s references modelKey '%s', but ModelCatalog::findBidByKey() did not return a unique match. Add or rename the catalog entry, or adjust the modelKey to include the tag suffix.",
                    $row['setting'],
                    $row['modelKey'],
                ),
            );
        }
    }

    /**
     * A shipped default is a model the provider still serves. A key that
     * resolves is not enough: a retired row keeps its key, and a fresh install
     * would then start on its successor by a detour, or on nothing (#4030:
     * PIC2TEXT named a Groq row its provider had deprecated).
     */
    public function testNoProdModelKeyNamesARetiredOrInactiveModel(): void
    {
        foreach (DefaultModelConfigSeeder::recommendedDefaultKeys() as $setting => $modelKey) {
            $bid = ModelCatalog::findBidByKey($modelKey);
            $this->assertNotNull($bid, $modelKey);
            $this->assertFalse(ModelCatalog::isRetired($bid), sprintf('DEFAULTMODEL.%s names the retired model %s.', $setting, $modelKey));
            $this->assertSame(1, ModelCatalog::entry($bid)['active'] ?? null, sprintf('DEFAULTMODEL.%s names the inactive model %s.', $setting, $modelKey));
        }
    }

    /**
     * The sorter binding is a tuned pair with the tools:sort prompt, not a
     * preference: gpt-oss-120b holds the strict JSON contract, heavier chat
     * models reason past it and routing degrades install-wide. Moving it is a
     * deliberate act that also needs the prompts re-validated and a migration
     * for existing installs, so it must not drift in silently.
     */
    public function testTheSorterIsBoundToGptOss120b(): void
    {
        $reflection = new \ReflectionClass(DefaultModelConfigSeeder::class);
        $defaults = $reflection->getReflectionConstant('PROD_MODEL_DEFAULTS');
        $this->assertNotFalse($defaults, 'PROD_MODEL_DEFAULTS constant missing');

        /** @var list<array{group: string, setting: string, modelKey: string}> $rows */
        $rows = $defaults->getValue();

        $sortKeys = array_values(array_map(
            static fn (array $row): string => $row['modelKey'],
            array_filter($rows, static fn (array $row): bool => 'SORT' === $row['setting']),
        ));

        $this->assertSame(['groq:openai/gpt-oss-120b:chat'], $sortKeys);
    }

    public function testRerankHasNoSeededDefaultBinding(): void
    {
        $reflection = new \ReflectionClass(DefaultModelConfigSeeder::class);
        $defaults = $reflection->getReflectionConstant('PROD_MODEL_DEFAULTS');
        $this->assertNotFalse($defaults);
        /** @var list<array{group: string, setting: string, modelKey: string}> $rows */
        $rows = $defaults->getValue();
        $settings = array_column($rows, 'setting');
        $this->assertNotContains('RERANK', $settings);
    }

    public function testResolveProdDefaultsIsAPrivateHelperOfTheSeeder(): void
    {
        // Documents the contract on resolveProdDefaults(): a private helper
        // called from seed(). It reads the database, because a key resolves to
        // the id the model has on this install, so it is not static. If this
        // test breaks, the seeder API changed and the throwing-on-missing-key
        // behaviour needs to be re-verified.
        $reflection = new \ReflectionClass(DefaultModelConfigSeeder::class);
        $resolver = $reflection->getMethod('resolveProdDefaults');

        $this->assertTrue($resolver->isPrivate());
        $this->assertFalse($resolver->isStatic());
    }

    public function testTestEnvSeedDoesNotTouchModelCatalogResolution(): void
    {
        // In the test environment the seeder must NOT call ModelCatalog at all —
        // it uses literal negative IDs from ModelSeeder::TEST_MODELS. We assert this
        // indirectly by ensuring the seeder runs without exceptions when only the
        // (mocked) Connection is provided.
        $connection = $this->createMock(Connection::class);
        // @phpstan-ignore-next-line
        $connection->method('executeStatement')->willReturn(0);

        $seeder = new DefaultModelConfigSeeder($connection, 'test');
        $result = $seeder->seed();

        $this->assertSame('default_model_config', $result->label);
    }
}
