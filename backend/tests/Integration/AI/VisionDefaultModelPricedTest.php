<?php

declare(strict_types=1);

namespace App\Tests\Integration\AI;

use App\AI\Service\ProviderRegistry;
use App\Model\ModelCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A vision fallback strips the configured model of the provider that failed,
 * so the next provider answers with its own default. The usage row names
 * `getDefaultModels()['vision']` and prices it from the pic2text row with
 * that service and model id. Without such a row the call is billed at zero.
 */
final class VisionDefaultModelPricedTest extends KernelTestCase
{
    /** Vision providers that never fall back to a default model, and why. */
    private const NO_DEFAULT = [
        'openaicompatible' => 'The operator names the model of their own endpoint; a call without one fails.',
        'test' => 'Answers from fixtures; no model call, nothing billed.',
    ];

    public function testEveryVisionProviderDefaultsToAnActiveCatalogRow(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get(ProviderRegistry::class);
        \assert($registry instanceof ProviderRegistry);

        $providers = $registry->getProvidersForCapability('vision');
        self::assertNotEmpty($providers);

        foreach ($providers as $name => $provider) {
            if (\array_key_exists($name, self::NO_DEFAULT)) {
                continue;
            }

            $model = $provider->getDefaultModels()['vision'] ?? null;
            self::assertIsString($model, $name.' has no vision default model, so a fallback call to it reports none and is billed at zero');
            self::assertTrue(self::hasPricedPic2TextRow($name, $model), $name.' defaults to vision model '.$model.', which no active, priced pic2text catalog row covers');
        }
    }

    public function testEveryExemptProviderIsStillAVisionProvider(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get(ProviderRegistry::class);
        \assert($registry instanceof ProviderRegistry);

        $names = $registry->getRegisteredProviderNames('vision');
        foreach (array_keys(self::NO_DEFAULT) as $name) {
            self::assertContains($name, $names, $name.' is exempt but no longer a vision provider; drop it from NO_DEFAULT');
        }
    }

    /**
     * Mirrors the lookup that prices the usage row
     * (`ModelRepository::findIdByServiceProviderIdAndTag`), on the catalog
     * with its retirements applied. The row must also carry a price; a
     * zero-priced row bills nothing either.
     */
    private static function hasPricedPic2TextRow(string $provider, string $model): bool
    {
        foreach (ModelCatalog::all() as $row) {
            if ('pic2text' === $row['tag']
                && mb_strtolower($row['service']) === mb_strtolower($provider)
                && mb_strtolower($row['providerId']) === mb_strtolower($model)
                && 1 === (int) $row['active']
                && (float) $row['priceIn'] + (float) $row['priceOut'] > 0.0) {
                return true;
            }
        }

        return false;
    }
}
