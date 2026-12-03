<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Entity\Config;
use App\Model\ConfigEnvOverride;
use App\Repository\ConfigRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

final class ConfigRepositoryEnvOverrideTest extends TestCase
{
    public function testPinnedSettingIsReturnedWithoutTouchingTheDatabase(): void
    {
        $repository = $this->repository(new ConfigEnvOverride(['CONFIG_IAM_EVERYONE_SHARES' => 'disabled']));

        self::assertSame('disabled', $repository->getValue(0, 'IAM', 'EVERYONE_SHARES'));
    }

    public function testPinWinsOverPerUserRowsToo(): void
    {
        $repository = $this->repository(new ConfigEnvOverride(['CONFIG_MCP_CLIENT_ENABLED' => 'false']));

        self::assertSame('false', $repository->getValue(42, 'MCP', 'CLIENT_ENABLED'));
    }

    private function repository(ConfigEnvOverride $override): ConfigRepository
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        // The repository is constructed through Doctrine, which may ask for the
        // unit of work once. Reading a pinned setting must not ask again.
        $manager->expects(self::atMost(1))->method('getUnitOfWork');
        $manager->method('getClassMetadata')->willReturn(new ClassMetadata(Config::class));

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return new ConfigRepository($registry, $override);
    }
}
