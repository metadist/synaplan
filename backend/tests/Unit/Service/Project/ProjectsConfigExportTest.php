<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectsAudience;
use App\Service\Project\ProjectsConfig;
use PHPUnit\Framework\TestCase;

/** The switch of the project export and the limit an operator may set. */
final class ProjectsConfigExportTest extends TestCase
{
    public function testTheExportShipsOffAndNeedsProjects(): void
    {
        self::assertFalse($this->config(['ENABLED' => '1'])->isExportEnabled());
        self::assertFalse($this->config(['ENABLED' => '0', 'EXPORT_ENABLED' => '1'])->isExportEnabled());
        self::assertTrue($this->config(['ENABLED' => '1', 'EXPORT_ENABLED' => '1'])->isExportEnabled());
    }

    public function testTheEnvironmentWinsOverTheStoredSwitch(): void
    {
        self::assertTrue($this->config(['ENABLED' => '1'], '1')->isExportEnabled());
        self::assertFalse($this->config(['ENABLED' => '1', 'EXPORT_ENABLED' => '1'], '0')->isExportEnabled());
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => '1', 'EXPORT_ENABLED' => '1'], 'admins')->exportAudience());
    }

    public function testTheExportNeverReachesFurtherThanProjects(): void
    {
        self::assertSame(ProjectsAudience::Admins, $this->config(['ENABLED' => 'admins', 'EXPORT_ENABLED' => '1'])->exportAudience());
        self::assertSame(ProjectsAudience::Paid, $this->config(['ENABLED' => 'paid', 'EXPORT_ENABLED' => '1'])->exportAudience());
    }

    public function testItNeedsNoBoard(): void
    {
        $config = $this->config(['ENABLED' => '1', 'BOARD_ENABLED' => '0', 'EXPORT_ENABLED' => '1']);

        self::assertFalse($config->isBoardEnabled());
        self::assertTrue($config->isExportEnabled());
    }

    public function testWhoMayExport(): void
    {
        $access = $this->access(['ENABLED' => '1', 'EXPORT_ENABLED' => 'admins']);

        self::assertTrue($access->exportExists());
        self::assertTrue($access->allowsExport((new User())->setUserLevel('ADMIN')));
        self::assertFalse($access->allowsExport((new User())->setUserLevel('PRO')));
        self::assertFalse($access->allowsExport(null));
        self::assertFalse($this->access(['ENABLED' => '1'])->exportExists());
    }

    public function testThereIsNoLimitUnlessTheOperatorSetsOne(): void
    {
        self::assertNull($this->config([])->exportMaxBytes());
        self::assertNull($this->config(['EXPORT_MAX_MB' => '0'])->exportMaxBytes());
        self::assertNull($this->config(['EXPORT_MAX_MB' => 'much'])->exportMaxBytes());
        self::assertSame(2048 * 1024 * 1024, $this->config(['EXPORT_MAX_MB' => '2048'])->exportMaxBytes());
    }

    /**
     * @param array<string, string> $stored
     */
    private function access(array $stored): ProjectsAccess
    {
        return new ProjectsAccess(
            $this->config($stored),
            $this->createStub(UserRepository::class),
            new PremiumFeatureGate(new BillingService('sk_live_test', new StripePriceMap(['PRO' => 'price_1RealPro']))),
        );
    }

    /**
     * @param array<string, string> $stored
     */
    private function config(array $stored, string $exportEnv = ''): ProjectsConfig
    {
        $repository = $this->createStub(ConfigRepository::class);
        $repository->method('getValue')->willReturnCallback(static fn (int $owner, string $group, string $setting): ?string => $stored[$setting] ?? null);

        return new ProjectsConfig($repository, '', '', exportEnvValue: $exportEnv);
    }
}
