<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stripe;

use App\Entity\User;
use App\Service\Billing\StripePriceMap;
use App\Service\Iam\LevelGrantService;
use App\Service\Iam\LevelGrantSource;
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
    /** The account a test stored, removed again in tearDown(). */
    private ?int $subscriberId = null;

    protected function tearDown(): void
    {
        if (null !== $this->subscriberId) {
            self::ensureKernelShutdown();
            $connection = static::createClient()->getContainer()->get('doctrine')->getManager()->getConnection();
            $connection->executeStatement('DELETE FROM BUSER_LEVEL_GRANTS WHERE BUSERID = ?', [$this->subscriberId]);
            $connection->executeStatement('DELETE FROM BUSER WHERE BID = ?', [$this->subscriberId]);
            $this->subscriberId = null;
        }

        self::ensureKernelShutdown();
        parent::tearDown();
    }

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

    /**
     * An install that updated and left its variables as they were: the
     * price of the Pro plan of before is still in the PRO slot, the LPRO
     * slot is empty, and an account still pays for Legacy Pro. The price
     * in the PRO slot may be the old one, so PRO is left out. The list is
     * served, and the other plans are in it.
     */
    public function testWhileTheOldProPriceHasNoSlotOfItsOwnTheListIsServedWithoutPro(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->getContainer()->set(StripePriceMap::class, new StripePriceMap(['EDU' => 'price_test_edu', 'PRO' => 'price_test_old_pro', 'TEAM' => 'price_test_team']));
        $client->getContainer()->set(IapPricingService::class, new IapPricingService());
        $this->givenAnAccountThatPaysForLegacyPro($client);

        $plans = $this->get($client);

        self::assertSame(['EDU', 'TEAM'], array_column($plans['plans'], 'id'));
        self::assertTrue($plans['stripeConfigured'], 'Billing stays on: limits and budgets keep applying');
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

    /** Stores an account whose Stripe subscription pays for the Pro plan of before the seats. */
    private function givenAnAccountThatPaysForLegacyPro(KernelBrowser $client): void
    {
        $em = $client->getContainer()->get('doctrine')->getManager();
        $user = new User();
        $user->setMail('plans-legacy-'.bin2hex(random_bytes(6)).'@test.synaplan.com');
        $user->setPw(password_hash('Test1234!', PASSWORD_BCRYPT));
        $user->setUserLevel('NEW');
        $user->setProviderId('local');
        $user->setCreated(date('YmdHis'));
        $em->persist($user);
        $em->flush();
        $this->subscriberId = (int) $user->getId();

        $client->getContainer()->get(LevelGrantService::class)->replace($user, LevelGrantSource::STRIPE, 'LPRO', 'sub_test_legacy_plans', null);
        $em->flush();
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
