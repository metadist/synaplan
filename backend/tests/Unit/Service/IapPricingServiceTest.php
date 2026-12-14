<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\Iap\IapPricingService;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the IAP product ↔ tier mapping (Epic 5.5).
 */
final class IapPricingServiceTest extends TestCase
{
    private function configured(): IapPricingService
    {
        return new IapPricingService('app.pro', 'app.team', 'app.business');
    }

    public function testMapsConfiguredProductIdsToTiers(): void
    {
        $svc = $this->configured();

        $this->assertSame('LPRO', $svc->mapProductIdToLevel('app.pro'), 'The store product "Pro" is the plan of before the seats');
        $this->assertSame('TEAM', $svc->mapProductIdToLevel('app.team'));
        $this->assertSame('BUSINESS', $svc->mapProductIdToLevel('app.business'));
    }

    public function testUnknownOrEmptyProductGrantsNoTier(): void
    {
        $svc = $this->configured();

        $this->assertSame('NEW', $svc->mapProductIdToLevel('app.unknown'));
        $this->assertSame('NEW', $svc->mapProductIdToLevel(''));
        $this->assertSame('NEW', $svc->mapProductIdToLevel(null));
    }

    public function testProductIdForTier(): void
    {
        $svc = $this->configured();

        $this->assertSame('app.pro', $svc->productIdForTier('LPRO'));
        $this->assertNull($svc->productIdForTier('PRO'), 'The PRO seat has no store product');
        $this->assertSame('app.business', $svc->productIdForTier('BUSINESS'));
        $this->assertNull($svc->productIdForTier('NEW'));
        $this->assertNull($svc->productIdForTier('ADMIN'));
    }

    public function testProductCatalogueIsTierOrdered(): void
    {
        $svc = $this->configured();

        $this->assertSame(['LPRO', 'TEAM', 'BUSINESS'], array_keys($svc->productCatalogue()));
    }

    public function testIsConfiguredFalseWithoutAnyProductId(): void
    {
        // No product IDs configured → IAP off, which is the web-only default.
        $svc = new IapPricingService();

        $this->assertFalse($svc->isConfigured());
        $this->assertSame([], $svc->productCatalogue());
        $this->assertNull($svc->productIdForTier('LPRO'));
    }

    public function testIsConfiguredTrueWhenAnyProductSet(): void
    {
        $svc = new IapPricingService('com.synaplan.app.pro.monthly');

        $this->assertTrue($svc->isConfigured());
        // A tier without its own product stays unpurchasable, and the catalogue
        // omits it so the app never registers an empty product with the store.
        $this->assertSame(['LPRO' => 'com.synaplan.app.pro.monthly'], $svc->productCatalogue());
        $this->assertNull($svc->productIdForTier('TEAM'));
        $this->assertSame('NEW', $svc->mapProductIdToLevel('com.synaplan.app.team.monthly'));
    }

    public function testAppPriceAddsDefaultStoreMarkupAndSnapsToPricePoint(): void
    {
        // Markup snap (used when a tier has no fixed store price). Default
        // constructor still ships ASC catalogue prices for appPriceForTier().
        $svc = new IapPricingService(
            storePricePro: 0.0,
            storePriceTeam: 0.0,
            storePriceBusiness: 0.0,
        );

        $this->assertSame(25.99, $svc->appPrice(19.95)); // 25.935 → 25.99
        $this->assertSame(64.99, $svc->appPrice(49.95)); // 64.935 → 64.99
        $this->assertSame(129.99, $svc->appPrice(99.95)); // 129.935 → 129.99
        $this->assertSame(30.0, $svc->storeMarkupPercent());
    }

    public function testAppPriceForTierUsesAscCatalogueDefaults(): void
    {
        // German-launch ASC price points: the store product "Pro" at €24.99
        // (decided 2026-07-20). It is Legacy Pro today.
        $svc = new IapPricingService();

        $this->assertSame(24.99, $svc->appPriceForTier('LPRO', 19.95));
        $this->assertSame(64.99, $svc->appPriceForTier('TEAM', 49.95));
        $this->assertSame(129.99, $svc->appPriceForTier('BUSINESS', 99.95));
    }

    public function testAppPriceForTierNeverUndercutsWebPrice(): void
    {
        $svc = new IapPricingService(storePricePro: 10.0);

        $this->assertSame(19.95, $svc->appPriceForTier('LPRO', 19.95));
    }

    public function testASeatWithoutAStorePriceGetsTheMarkupSnap(): void
    {
        $svc = new IapPricingService();

        $this->assertSame(12.99, $svc->appPriceForTier('EDU', 10.0));
        $this->assertSame(38.99, $svc->appPriceForTier('CORE', 30.0));
        $this->assertSame(64.99, $svc->appPriceForTier('PRO', 50.0), 'The fixed store price of the old Pro product is not used for the PRO seat');
    }

    public function testAppPriceHonoursConfiguredMarkup(): void
    {
        $svc = new IapPricingService(storeMarkupPercent: 15.0);

        $this->assertSame(22.99, $svc->appPrice(19.95)); // 22.9425 → 22.99
        $this->assertSame(15.0, $svc->storeMarkupPercent());
    }

    public function testAppPriceSnapsDownToTheNearestPricePoint(): void
    {
        // "Nearest" can also round DOWN — as long as it stays >= the web price.
        $svc = new IapPricingService(storeMarkupPercent: 32.0);

        // 20.00 * 1.32 = 26.40 → nearest price point is 25.99 (not 26.99).
        $this->assertSame(25.99, $svc->appPrice(20.00));
    }

    public function testAppPriceNeverDiscountsOnNegativeMarkup(): void
    {
        // A misconfigured negative markup must never UNDERCUT the web price.
        $svc = new IapPricingService(storeMarkupPercent: -10.0);

        $this->assertSame(19.99, $svc->appPrice(19.95));
        $this->assertSame(0.0, $svc->storeMarkupPercent());
    }
}
