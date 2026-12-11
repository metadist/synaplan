<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\CostBudgetCalculator;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Billing\StripePriceMap;
use App\Service\RateLimitService;
use App\Service\Usage\CostCalculationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Guards the runtime contract of {@see RateLimitService::getMaxOutputTokens()}
 * that {@see \App\Service\Message\Handler\ChatHandler} relies on to clamp the
 * provider max_tokens.
 *
 * By design only ANONYMOUS keeps a hard output cap; authenticated tiers
 * (NEW/PRO/TEAM/BUSINESS) must return null so the model's full max_tokens is
 * used. This complements RateLimitConfigSeederTest (which guards the seed data)
 * by locking the behaviour of the method itself — a refactor that re-clamps
 * authenticated tiers would silently truncate AI answers again.
 */
final class RateLimitServiceMaxOutputTokensTest extends TestCase
{
    private function makeUser(string $level): User
    {
        $user = $this->createMock(User::class);
        $user->method('getRateLimitLevel')->willReturn($level);

        return $user;
    }

    /**
     * @param array<string, string|null> $configByGroup MAX_OUTPUT_TOKENS value per RATELIMITS_* group
     */
    private function makeService(bool $billingEnabled, array $configByGroup): RateLimitService
    {
        $config = $this->createMock(ConfigRepository::class);
        $config->method('getValue')->willReturnCallback(
            static function (int $owner, string $group, string $setting) use ($configByGroup): ?string {
                if ('MAX_OUTPUT_TOKENS' !== $setting) {
                    return null;
                }

                return $configByGroup[$group] ?? null;
            }
        );

        $billing = $billingEnabled
            ? new BillingService('sk_test_valid_key', new StripePriceMap(['PRO' => 'price_1RealProId']))
            : new BillingService('', new StripePriceMap([]));

        return new RateLimitService(
            $config,
            $this->createMock(EntityManagerInterface::class),
            new NullLogger(),
            new PlanLimitEnforcement($billing, $this->createStub(ConfigRepository::class)),
            $this->createMock(CostCalculationService::class),
            $this->createStub(CostBudgetCalculator::class),
        );
    }

    public function testAnonymousKeepsHardCap(): void
    {
        $service = $this->makeService(true, ['RATELIMITS_ANONYMOUS' => '2048']);

        $this->assertSame(2048, $service->getMaxOutputTokens($this->makeUser('ANONYMOUS')));
    }

    /**
     * Issue #1879: browser guest chat uses a real ANONYMOUS user (not ADMIN),
     * so the seeded output cap must apply when billing is on.
     */
    public function testGuestProcessorIdentityKeepsAnonymousCap(): void
    {
        $user = new User();
        $user->setMail('guest-processor@synaplan.internal');
        $user->setUserLevel('ANONYMOUS');

        $service = $this->makeService(true, ['RATELIMITS_ANONYMOUS' => '2048']);

        $this->assertSame('ANONYMOUS', $user->getRateLimitLevel());
        $this->assertSame(2048, $service->getMaxOutputTokens($user));
    }

    /**
     * @return list<array{0: string}>
     */
    public static function authenticatedTierProvider(): array
    {
        return [['NEW'], ['PRO'], ['TEAM'], ['BUSINESS']];
    }

    #[DataProvider('authenticatedTierProvider')]
    public function testAuthenticatedTiersAreUncapped(string $level): void
    {
        // No MAX_OUTPUT_TOKENS row configured for authenticated tiers.
        $service = $this->makeService(true, ['RATELIMITS_ANONYMOUS' => '2048']);

        $this->assertNull(
            $service->getMaxOutputTokens($this->makeUser($level)),
            "Authenticated tier {$level} must be uncapped (full model max_tokens).",
        );
    }

    public function testAdminIsUncapped(): void
    {
        $service = $this->makeService(true, ['RATELIMITS_ADMIN' => '4096']);

        $this->assertNull($service->getMaxOutputTokens($this->makeUser('ADMIN')));
    }

    public function testBillingDisabledIsUncappedEvenForAnonymous(): void
    {
        $service = $this->makeService(false, ['RATELIMITS_ANONYMOUS' => '2048']);

        $this->assertNull($service->getMaxOutputTokens($this->makeUser('ANONYMOUS')));
    }

    public function testNonPositiveCapIsTreatedAsUncapped(): void
    {
        $service = $this->makeService(true, ['RATELIMITS_ANONYMOUS' => '0']);

        $this->assertNull($service->getMaxOutputTokens($this->makeUser('ANONYMOUS')));
    }
}
