<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Iap;

use App\Entity\User;
use App\Model\AccountLevel;
use App\Repository\UserRepository;
use App\Service\Iam\Partner\PartnerPaidPlan;
use App\Service\Iap\AppleReceiptVerifierInterface;
use App\Service\Iap\GooglePlayVerifierInterface;
use App\Service\Iap\IapEntitlement;
use App\Service\Iap\IapEntitlementState;
use App\Service\Iap\IapPlatform;
use App\Service\Iap\IapPricingService;
use App\Service\Iap\IapPurchaseHistory;
use App\Service\Iap\MobilePurchaseService;
use App\Tests\Support\MemoryLevelGrants;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Money rule M1 for the app stores: every store product maps to exactly one
 * level, on both ways a store purchase reaches the account.
 *
 * The two ways are the purchase the app sends in (redeem) and the
 * notification the store sends to the server (renewal, grace period,
 * refund). The store product "Pro" was created before the seats and is
 * still in both stores. It gives Legacy Pro on both ways and never the PRO
 * seat, which would be sold at the old store price otherwise. The seats
 * have no store product, and a product in no slot gives no level.
 *
 * No store is called: both verifiers are stubs.
 */
final class IapProductMapTest extends TestCase
{
    use MemoryLevelGrants;

    private const PRODUCT_PRO = 'app.test.pro.monthly';
    private const PRODUCT_TEAM = 'app.test.team.monthly';
    private const PRODUCT_BUSINESS = 'app.test.business.monthly';
    private const PURCHASE = 'purchase-test-1';

    public function testEveryProductMapsToOneLevelAndTheProProductToLegacyPro(): void
    {
        $products = $this->products();

        self::assertSame('LPRO', $products->mapProductIdToLevel(self::PRODUCT_PRO));
        self::assertSame('TEAM', $products->mapProductIdToLevel(self::PRODUCT_TEAM));
        self::assertSame('BUSINESS', $products->mapProductIdToLevel(self::PRODUCT_BUSINESS));
        self::assertSame('NEW', $products->mapProductIdToLevel('app.test.unknown'));
        self::assertSame(
            ['LPRO' => self::PRODUCT_PRO, 'TEAM' => self::PRODUCT_TEAM, 'BUSINESS' => self::PRODUCT_BUSINESS],
            $products->productCatalogue(),
        );
    }

    public function testNoLevelButLegacyProTeamAndBusinessHasAStoreProduct(): void
    {
        $products = $this->products();

        $withProduct = [];
        foreach (AccountLevel::CODES as $level) {
            if (null !== $products->productIdForTier($level)) {
                $withProduct[$level] = $products->productIdForTier($level);
            }
        }

        self::assertSame(
            ['LPRO' => self::PRODUCT_PRO, 'TEAM' => self::PRODUCT_TEAM, 'BUSINESS' => self::PRODUCT_BUSINESS],
            $withProduct,
            'A seat must not be reachable through a store product that was priced for another plan',
        );
    }

    public function testAProPurchaseSentInByTheAppGivesLegacyPro(): void
    {
        $user = $this->user('NEW');
        $apple = $this->createStub(AppleReceiptVerifierInterface::class);
        $apple->method('verifySignedTransaction')->willReturn($this->entitlement(IapPlatform::APPLE, self::PRODUCT_PRO));

        $result = $this->purchases(apple: $apple)->redeem($user, IapPlatform::APPLE, 'signed-test-transaction');

        self::assertTrue($result->granted);
        self::assertSame('LPRO', $result->tier);
        self::assertSame('LPRO', $user->getUserLevel());
        self::assertSame('LPRO', $user->getPaymentDetails()['subscription']['plan']);
    }

    public function testAProPurchaseFromGooglePlayGivesLegacyPro(): void
    {
        $user = $this->user('NEW');
        $google = $this->createStub(GooglePlayVerifierInterface::class);
        $google->method('verifyPurchaseToken')->willReturn($this->entitlement(IapPlatform::GOOGLE, self::PRODUCT_PRO));

        $result = $this->purchases(google: $google)->redeem($user, IapPlatform::GOOGLE, 'purchase-test-token', self::PRODUCT_PRO);

        self::assertSame('LPRO', $result->tier);
        self::assertSame('LPRO', $user->getUserLevel());
    }

    /**
     * A renewal reaches the server as a store notification. A subscriber
     * from before the seats is on LPRO after the migration and stays there.
     */
    public function testARenewalNotificationOfTheProProductKeepsLegacyPro(): void
    {
        $user = $this->user('LPRO', [
            'subscription' => ['source' => 'apple', 'status' => 'active', 'plan' => 'LPRO', 'original_transaction_id' => self::PURCHASE],
        ]);

        $handled = $this->purchases(owner: $user)->applyNotification($this->entitlement(IapPlatform::APPLE, self::PRODUCT_PRO));

        self::assertTrue($handled);
        self::assertSame('LPRO', $user->getUserLevel());
        self::assertSame('LPRO', $user->getPaymentDetails()['subscription']['plan']);
        self::assertSame('active', $user->getPaymentDetails()['subscription']['status']);
    }

    public function testANotificationOfAProductInNoSlotChangesNothing(): void
    {
        $user = $this->user('LPRO', [
            'subscription' => ['source' => 'apple', 'status' => 'active', 'plan' => 'LPRO', 'original_transaction_id' => self::PURCHASE],
        ]);

        $handled = $this->purchases(owner: $user)->applyNotification($this->entitlement(IapPlatform::APPLE, 'app.test.unknown'));

        self::assertFalse($handled);
        self::assertSame('LPRO', $user->getUserLevel());
    }

    private function products(): IapPricingService
    {
        return new IapPricingService(self::PRODUCT_PRO, self::PRODUCT_TEAM, self::PRODUCT_BUSINESS);
    }

    private function purchases(
        ?AppleReceiptVerifierInterface $apple = null,
        ?GooglePlayVerifierInterface $google = null,
        ?User $owner = null,
    ): MobilePurchaseService {
        $users = $this->createStub(UserRepository::class);
        $users->method('findByIapPurchaseId')->willReturn($owner);

        return new MobilePurchaseService(
            $this->createStub(EntityManagerInterface::class),
            $users,
            $this->products(),
            $apple ?? $this->createStub(AppleReceiptVerifierInterface::class),
            $google ?? $this->createStub(GooglePlayVerifierInterface::class),
            new NullLogger(),
            $this->levelGrants(),
            new LockFactory(new InMemoryStore()),
            new IapPurchaseHistory(),
            new PartnerPaidPlan(OidcProvidersFixture::none(), $this->levelGrants(), $this->createStub(EntityManagerInterface::class)),
        );
    }

    private function entitlement(IapPlatform $platform, string $productId): IapEntitlement
    {
        return new IapEntitlement(
            platform: $platform,
            productId: $productId,
            purchaseId: self::PURCHASE,
            state: IapEntitlementState::ACTIVE,
            expiresAt: time() + 86400,
            autoRenew: true,
            environment: 'sandbox',
            signedAt: null,
        );
    }

    /**
     * @param array<string, mixed> $paymentDetails
     */
    private function user(string $level, array $paymentDetails = []): User
    {
        $user = new User();
        $user->setUserLevel($level);
        $user->setPaymentDetails($paymentDetails);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 7);

        return $user;
    }
}
