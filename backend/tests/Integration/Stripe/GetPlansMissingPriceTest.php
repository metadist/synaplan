<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stripe;

use App\Service\Billing\StripePriceMap;
use App\Service\Iap\IapPricingService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The plan list on an install that has not set every price slot.
 *
 * An operator moves to the seats one slot at a time, and a self-hosted
 * install may sell one seat only. The plan list used to read the price of
 * each plan without asking whether the slot was filled, which is a PHP
 * warning and, where warnings are errors, a 500 on the page every visitor
 * of the plan page loads. A level without a price is left out, and the
 * rest of the list is served.
 *
 * The price map and the store products of the booted kernel are replaced
 * before the first request, so the real route, controller and catalogue
 * answer for exactly the slots a test names.
 */
final class GetPlansMissingPriceTest extends WebTestCase
{
    public function testASeatWithoutAPriceIsLeftOutAndTheListIsServed(): void
    {
        $plans = $this->plansWith(['EDU' => 'price_test_edu', 'PRO' => 'price_test_pro']);

        self::assertSame(['EDU', 'PRO'], array_column($plans['plans'], 'id'), 'CORE, TEAM and BUSINESS have no price and no store product');
        self::assertSame(['price_test_edu', 'price_test_pro'], array_column($plans['plans'], 'stripePriceId'));
        self::assertTrue($plans['stripeConfigured']);
    }

    public function testWithNoPriceAtAllTheListIsEmptyAndBillingIsOff(): void
    {
        $plans = $this->plansWith([]);

        self::assertSame([], $plans['plans']);
        self::assertFalse($plans['stripeConfigured']);
    }

    public function testOnlyTheLegacyPriceListsNothingAndKeepsBillingOn(): void
    {
        $plans = $this->plansWith(['LPRO' => 'price_test_lpro']);

        self::assertSame([], $plans['plans'], 'Legacy Pro is never offered');
        self::assertTrue($plans['stripeConfigured'], 'The people who still pay for it keep their limits');
    }

    public function testAPriceIdInTwoSlotsListsNothing(): void
    {
        $plans = $this->plansWith(['EDU' => 'price_test_edu', 'PRO' => 'price_test_shared', 'LPRO' => 'price_test_shared']);

        self::assertSame([], $plans['plans']);
    }

    public function testEverySlotFilledListsEveryPlanThatIsSoldAndNeverLegacyPro(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();

        $plans = $this->get($client);

        self::assertSame(['EDU', 'CORE', 'PRO', 'TEAM', 'BUSINESS'], array_column($plans['plans'], 'id'));
        self::assertNotContains('price_test_lpro', array_column($plans['plans'], 'stripePriceId'));
    }

    /**
     * The body of the plan list on an install whose price slots hold the given ids.
     *
     * @param array<string, string> $slots level to Stripe price id
     *
     * @return array{plans: list<array<string, mixed>>, stripeConfigured: bool, iapConfigured: bool}
     */
    private function plansWith(array $slots): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        // Nothing has asked for the map yet, so every service that needs it gets this one.
        $client->getContainer()->set(StripePriceMap::class, new StripePriceMap($slots));
        // No store product either: a plan the app could sell would stay in the list.
        $client->getContainer()->set(IapPricingService::class, new IapPricingService());

        return $this->get($client);
    }

    /**
     * @return array{plans: list<array<string, mixed>>, stripeConfigured: bool, iapConfigured: bool}
     */
    private function get(KernelBrowser $client): array
    {
        $client->request('GET', '/api/v1/subscription/plans');

        self::assertResponseIsSuccessful();
        /** @var array{plans: list<array<string, mixed>>, stripeConfigured: bool, iapConfigured: bool} $body */
        $body = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $body;
    }
}
