<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The cost budget gate is a stored switch (`SYSTEM_FLAGS.COST_BUDGET_GATE_ENABLED`)
 * that replaces the older `COST_BUDGET_GATE_ENABLED` variable once a value is
 * saved, and the seeder saves one. An install that is configured from env
 * files only must still be able to decide it: the pin
 * `CONFIG_SYSTEM_FLAGS_COST_BUDGET_GATE_ENABLED` wins over the stored value,
 * like the pin of every other setting.
 */
final class CostBudgetGateFromEnvTest extends TestCase
{
    private const PIN = 'CONFIG_SYSTEM_FLAGS_COST_BUDGET_GATE_ENABLED';

    public function testThePinIsTheVariableTheStoredSwitchNames(): void
    {
        self::assertSame(
            self::PIN,
            ConfigEnvOverride::envVarFor(PremiumFeatureGate::CONFIG_GROUP, PremiumFeatureGate::CONFIG_KEY),
        );
        self::assertTrue(ConfigEnvOverride::isOverridable(PremiumFeatureGate::CONFIG_GROUP, PremiumFeatureGate::CONFIG_KEY));
    }

    public function testThePinTurnsTheGateOffWhateverIsStoredAndWhateverTheOlderVariableSays(): void
    {
        $gate = $this->gate(olderVariable: true, env: [self::PIN => 'false']);

        self::assertFalse($gate->isCostBudgetEnforced());
    }

    public function testThePinTurnsTheGateOnWhateverIsStoredAndWhateverTheOlderVariableSays(): void
    {
        $gate = $this->gate(olderVariable: false, env: [self::PIN => 'true']);

        self::assertTrue($gate->isCostBudgetEnforced());
    }

    public function testThePinDoesNotTurnTheGateOnWithoutBilling(): void
    {
        $gate = new PremiumFeatureGate(new BillingService('', new StripePriceMap([])), false, null, $this->pinnedRepository([self::PIN => 'true']));

        self::assertFalse($gate->isCostBudgetEnforced());
    }

    /**
     * @param array<string, string> $env
     */
    private function gate(bool $olderVariable, array $env): PremiumFeatureGate
    {
        return new PremiumFeatureGate(
            new BillingService('sk_live_test', new StripePriceMap(['PRO' => 'price_1RealPro'])),
            $olderVariable,
            null,
            $this->pinnedRepository($env),
        );
    }

    /**
     * The real repository over a fixed environment. Its entity manager is a
     * mock that may be asked for the unit of work once, at construction: a
     * pinned setting is answered from the environment and must not reach the
     * database, so no stored row can win over it.
     *
     * @param array<string, string> $env
     */
    private function pinnedRepository(array $env): ConfigRepository
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::atMost(1))->method('getUnitOfWork');
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata(Config::class));

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new ConfigRepository($registry, new ConfigEnvOverride($env));
    }
}
