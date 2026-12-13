<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\PayFirst;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use App\Service\Auth\RegistrationConfig;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\PayFirst\PayFirstConfig;
use App\Service\Email\MailerConfig;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Two variables can switch pay-first: `BILLING_PAY_FIRST`, the documented
 * one, and `CONFIG_BILLING_PAY_FIRST`, the pin every billing setting has.
 * The documented one wins. The pin wins over the stored row; the stored row
 * itself is covered by {@see PayFirstConfigTest}.
 */
final class PayFirstEnvOrderTest extends TestCase
{
    private ?string $previousEnv = null;

    protected function setUp(): void
    {
        $this->previousEnv = $_ENV[PayFirstConfig::ENV_VAR] ?? null;
        unset($_ENV[PayFirstConfig::ENV_VAR]);
    }

    protected function tearDown(): void
    {
        if (null === $this->previousEnv) {
            unset($_ENV[PayFirstConfig::ENV_VAR]);
        } else {
            $_ENV[PayFirstConfig::ENV_VAR] = $this->previousEnv;
        }
    }

    public function testTheDocumentedVariableWinsOverThePin(): void
    {
        $_ENV[PayFirstConfig::ENV_VAR] = 'false';
        self::assertFalse($this->config([BillingSetting::PAY_FIRST->envVar() => 'true'])->isSwitchedOn());

        $_ENV[PayFirstConfig::ENV_VAR] = 'true';
        self::assertTrue($this->config([BillingSetting::PAY_FIRST->envVar() => 'false'])->isSwitchedOn());
    }

    public function testThePinSwitchesItWithoutReadingTheStoredRow(): void
    {
        self::assertTrue($this->config([BillingSetting::PAY_FIRST->envVar() => 'true'])->isSwitchedOn());
        self::assertFalse($this->config([BillingSetting::PAY_FIRST->envVar() => 'false'])->isSwitchedOn());
    }

    public function testTheListAndTheReaderNameTheSameRow(): void
    {
        self::assertSame(PayFirstConfig::CONFIG_GROUP, BillingSetting::GROUP);
        self::assertSame(PayFirstConfig::KEY, BillingSetting::PAY_FIRST->value);
    }

    /**
     * Pay-first over the real config repository and a fixed set of pins. The
     * entity manager is a mock that may be asked for the unit of work once,
     * at construction: a pinned switch must not reach the database.
     *
     * @param array<string, string> $pins
     */
    private function config(array $pins): PayFirstConfig
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::atMost(1))->method('getUnitOfWork');
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata(Config::class));

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new PayFirstConfig(
            new ConfigRepository($registry, new ConfigEnvOverride($pins)),
            $this->createStub(BillingService::class),
            $this->createStub(RegistrationConfig::class),
            $this->createStub(MailerConfig::class),
        );
    }
}
